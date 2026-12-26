<?php

declare(strict_types=1);

namespace App\Game\Application\Edit;

use Lsr\LgDomain\Game\Game;
use Lsr\LgDomain\Game\GameType;
use Lsr\LgDomain\Game\Player;
use Lsr\LgDomain\Game\Settings\Evo5Settings;
use Lsr\LgDomain\Game\Settings\Evo6Settings;
use Lsr\LgDomain\Game\Stats\Evo5PlayerStats;
use Lsr\LgDomain\Game\Stats\Evo6PlayerStats;
use Lsr\LgDomain\Game\Stats\LaserMaxxPlayerStats;
use Lsr\LgDomain\Game\Team;
use SplObjectStorage;

/**
 * Scores, teams and places of a stored LaserMaxx game whose mode changes.
 *
 * The scores are the console's. Only two things of a mode change them: whether the game is played in teams (what a hit
 * and a death are worth then), and the survival bonus. Everything else a score is made of (shots, mines, power-ups,
 * penalties and the other parts of the console) stays as the console counted it.
 *
 * A game whose kind changed remembers its teams and scores in `meta.legacy.staff`, so that changing it back restores
 * them exactly. Where the game does not hold what a score needs, the change is refused ({@see EditRefused}).
 */
final class GameScores
{
    private const int SURVIVAL_BONUS = 1000;

    private const string MEMORY = 'staff';

    /**
     * Give the game the mode `$to` in place of `$from`.
     *
     * @param array<int,int|null>|null $colors The team colour of each player by vest, when the kind of game changes;
     *                                         null takes the teams the game had before, or puts everybody into the
     *                                         first team of a game that becomes solo
     *
     * @return Game The changed game: the given one, or a copy of it when players moved between teams
     * @throws EditRefused
     */
    public function change(Game $game, ?HandMode $from, HandMode $to, ?array $colors = null): Game {
        $kind = $to->type !== $game->type;
        if ( ! $kind && $from !== null && $from->number === $to->number) {
            return $game;
        }
        $before = self::scores($game);

        if ($from?->bonusNeedsAmmo !== null) {
            $this->takeBonus($game);
        }
        if ($kind) {
            $game = $to->type->isSolo() ? $this->toSolo($game, $colors) : $this->toTeam($game, $colors);
        }
        if ($to->bonusNeedsAmmo !== null) {
            $this->awardBonus($game, $to->bonusNeedsAmmo);
        }

        $changed = $kind;
        foreach ($game->players() as $player) {
            if ($player->score !== $before[$player->vest]) {
                $changed = true;
                if ( ! $kind && $player->team !== null) {
                    $player->team->score += $player->score - $before[$player->vest];
                }
            }
        }
        if ($kind) {
            foreach ($game->teams() as $team) {
                $team->score = array_sum(array_map(static fn (Player $player): int => $player->score, $team->players()));
            }
        }
        if ($changed) {
            $this->rank($game);
        }

        return $game;
    }

    /**
     * Count the scores again from what the game holds. Its mode is the one its scores are of, so they stay; only places
     * that do not follow them are set anew.
     *
     * @throws EditRefused When the game does not hold what its scores are made of
     */
    public function recalculate(Game $game): void {
        $different = 0;
        foreach ($game->players() as $player) {
            if ($this->score($game, $player, $game->type) !== $player->score) {
                ++$different;
            }
        }
        if ($different > 0) {
            throw new EditRefused(
                sprintf('The scores cannot be recalculated: the data of the game give other scores than it has for %d players.', $different),
            );
        }
        if ( ! self::playersFollowScores($game)) {
            $this->rankPlayers($game);
        }
        if ( ! self::teamsFollowScores($game)) {
            $this->rankTeams($game);
        }
    }

    /**
     * Places by the scores. Players and teams with the same score keep their order; a team nobody is in is last.
     */
    public function rank(Game $game): void {
        $this->rankPlayers($game);
        $this->rankTeams($game);
    }

    /**
     * Places of the teams by their score with the bonus.
     */
    public function rankTeams(Game $game): void {
        $teams = $game->teams();
        usort($teams, static fn (Team $a, Team $b): int => [$a->playerCount() === 0, $b->totalScore(), $a->position ?: PHP_INT_MAX, $a->color] <=> [$b->playerCount() === 0, $a->totalScore(), $b->position ?: PHP_INT_MAX, $b->color]);
        foreach ($teams as $index => $team) {
            $team->position = $index + 1;
        }
    }

    private function rankPlayers(Game $game): void {
        $players = $game->players();
        usort($players, static fn (Player $a, Player $b): int => [$b->score, $a->position ?: PHP_INT_MAX, $a->vest] <=> [$a->score, $b->position ?: PHP_INT_MAX, $b->vest]);
        foreach ($players as $index => $player) {
            $player->position = $index + 1;
        }

    }

    /** @return array<int,int> Score by vest */
    private static function scores(Game $game): array {
        $scores = [];
        foreach ($game->players() as $player) {
            $scores[$player->vest] = $player->score;
        }

        return $scores;
    }

    /** Whether no player with a place is behind one with a lower score; a player without a place is not ranked */
    private static function playersFollowScores(Game $game): bool {
        $players = array_filter($game->players(), static fn (Player $player): bool => $player->position > 0);
        usort($players, static fn (Player $a, Player $b): int => $a->position <=> $b->position);
        $previous = null;
        foreach ($players as $player) {
            if ($previous !== null && $player->score > $previous) {
                return false;
            }
            $previous = $player->score;
        }

        return true;
    }

    /** The same for the teams, with a team nobody is in behind every other one */
    private static function teamsFollowScores(Game $game): bool {
        $teams = array_filter($game->teams(), static fn (Team $team): bool => $team->position > 0);
        usort($teams, static fn (Team $a, Team $b): int => $a->position <=> $b->position);
        $previous = null;
        foreach ($teams as $team) {
            $order = [$team->playerCount() > 0, $team->totalScore()];
            if ($previous !== null && $order > $previous) {
                return false;
            }
            $previous = $order;
        }

        return true;
    }

    /**
     * What the console counts for a player of a game of the kind.
     *
     * @throws EditRefused When the game does not say what something the player did is worth
     */
    private function score(Game $game, Player $player, GameType $type): int {
        $settings = $game->settings;
        $stats = $player->stats;
        if (( ! $settings instanceof Evo5Settings && ! $settings instanceof Evo6Settings) || ( ! $stats instanceof Evo5PlayerStats && ! $stats instanceof Evo6PlayerStats)) {
            throw new EditRefused('The scores cannot be counted: the game does not hold its scoring.');
        }
        $scoring = $settings->scoring;
        $counted = $type->isSolo()
            ? [
                [$player->hits, $scoring->hitOther, 'a hit'],
                [$player->deaths, $scoring->deathOther, 'a death'],
            ]
            : [
                [$player->hitsOther, $scoring->hitOther, 'a hit'],
                [$player->hitsOwn, $scoring->hitOwn, 'a hit on a team mate'],
                [$player->deathsOther, $scoring->deathOther, 'a death'],
                [$player->deathsOwn, $scoring->deathOwn, 'a death by a team mate'],
            ];
        $counted[] = [$player->shots, $scoring->shot, 'a shot'];

        $score = 0;
        foreach ($counted as [$count, $points, $what]) {
            if ($count === 0) {
                continue;
            }
            if ($points === null) {
                throw new EditRefused('The scores cannot be counted: the game does not record the points of ' . $what . '.');
            }
            $score += $count * $points;
        }

        $score += $stats->scoreMines + $stats->scorePowers + $stats->scoreBonus + $stats->scoreVip;
        if ($stats instanceof Evo6PlayerStats) {
            $score += $stats->scoreAccuracy + $stats->scoreActivity + $stats->scoreEncouragement + $stats->scoreKnockout
                + $stats->scorePenalty + $stats->scoreReality;
        }

        return $score;
    }

    private function takeBonus(Game $game): void {
        foreach ($game->players() as $player) {
            $stats = $player->stats;
            if ($stats instanceof LaserMaxxPlayerStats && $stats->scoreBonus === self::SURVIVAL_BONUS) {
                $stats->scoreBonus = 0;
                $player->score -= self::SURVIVAL_BONUS;
            }
        }
    }

    /**
     * The survival bonus of the players with lives, and ammo where the mode asks for it, left; never a second one.
     *
     * @throws EditRefused
     */
    private function awardBonus(Game $game, bool $needsAmmo): void {
        if ($game->lives === null) {
            throw new EditRefused('The survival bonus cannot be counted: the game does not record the lives it was played with.');
        }
        foreach ($game->players() as $player) {
            $stats = $player->stats;
            if ( ! $stats instanceof LaserMaxxPlayerStats || $stats->scoreBonus !== 0 || $player->remainingLives() <= 0) {
                continue;
            }
            if ($needsAmmo) {
                // EVO-6: the ammo the console reports. EVO-5: the ammo the game was given less the shots.
                if ($stats instanceof Evo5PlayerStats && $game->ammo === null) {
                    throw new EditRefused('The survival bonus cannot be counted: the game does not record the ammo it was played with.');
                }
                if ($stats instanceof Evo5PlayerStats ? $game->ammo <= $player->shots : $stats->ammoRest <= 0) {
                    continue;
                }
            }
            $stats->scoreBonus = self::SURVIVAL_BONUS;
            $player->score += self::SURVIVAL_BONUS;
        }
    }

    /**
     * @param array<int,int|null>|null $colors
     *
     * @throws EditRefused
     */
    private function toSolo(Game $game, ?array $colors): Game {
        $memory = $this->memory($game);
        if ($memory !== null && $memory['type'] === GameType::Solo->value) {
            return $this->restore($game, $memory, GameType::Solo);
        }
        if ($colors === null) {
            $first = $game->teams()[0] ?? null;
            $colors = array_fill_keys(array_keys(self::scores($game)), $first?->color);
        }

        return $this->turn($game, GameType::Solo, $colors);
    }

    /**
     * @param array<int,int|null>|null $colors
     *
     * @throws EditRefused
     */
    private function toTeam(Game $game, ?array $colors): Game {
        $memory = $this->memory($game);
        if ($memory !== null && $memory['type'] === GameType::Team->value) {
            return $this->restore($game, $memory, GameType::Team);
        }
        if ($colors === null) {
            $colors = [];
            foreach ($game->players() as $player) {
                $colors[$player->vest] = $player->team?->color;
            }
        }
        if (count(array_unique(array_filter($colors, static fn (?int $color): bool => $color !== null))) < 2) {
            throw new EditRefused('The game was played without teams, it cannot be changed to a team mode.');
        }

        return $this->turn($game, GameType::Team, $colors);
    }

    /**
     * Change the kind of a game and count its scores for it, remembering what it had.
     *
     * @param array<int,int|null> $colors
     *
     * @throws EditRefused
     */
    private function turn(Game $game, GameType $type, array $colors): Game {
        $memory = ['type' => $game->type->value, 'teams' => [], 'scores' => self::scores($game)];
        foreach ($game->players() as $player) {
            $memory['teams'][$player->vest] = $player->team?->color;
        }

        $game = $this->regroup($game, $colors);
        $game->type = $type;
        foreach ($game->players() as $player) {
            $player->score = $this->score($game, $player, $type);
        }

        $legacy = self::legacy($game);
        // LaserLiga is told the legacy type of a migrated game instead of the type of the game
        if (isset($legacy['gameType'])) {
            $memory['gameType'] = $legacy['gameType'];
            unset($legacy['gameType']);
        }
        $legacy[self::MEMORY] = $memory;
        $game->meta['legacy'] = $legacy;

        return $game;
    }

    /**
     * The teams and scores the game had before its kind was changed.
     *
     * @param array{type:string,teams:array<int,int|null>,scores:array<int,int>,gameType?:mixed} $memory
     */
    private function restore(Game $game, array $memory, GameType $type): Game {
        $game = $this->regroup($game, $memory['teams']);
        $game->type = $type;
        foreach ($game->players() as $player) {
            $player->score = $memory['scores'][$player->vest] ?? $this->score($game, $player, $type);
        }

        $legacy = self::legacy($game);
        unset($legacy[self::MEMORY]);
        if (isset($memory['gameType'])) {
            $legacy['gameType'] = $memory['gameType'];
        }
        if ($legacy === []) {
            unset($game->meta['legacy']);
        } else {
            $game->meta['legacy'] = $legacy;
        }

        return $game;
    }

    /** @return array{type:string,teams:array<int,int|null>,scores:array<int,int>,gameType?:mixed}|null */
    private function memory(Game $game): ?array {
        $memory = self::legacy($game)[self::MEMORY] ?? null;
        if ( ! is_array($memory) || ! is_string($memory['type'] ?? null) || ! is_array($memory['teams'] ?? null) || ! is_array($memory['scores'] ?? null)) {
            return null;
        }

        /** @var array{type:string,teams:array<int,int|null>,scores:array<int,int>,gameType?:mixed} $memory */
        return $memory;
    }

    /** @return array<array-key,mixed> */
    private static function legacy(Game $game): array {
        $legacy = $game->meta['legacy'] ?? null;

        return is_array($legacy) ? $legacy : [];
    }

    /**
     * The game with its players in the teams of the colours. A player never leaves a team of the domain, so a move
     * makes a copy of the game, with the same ids.
     *
     * @param array<int,int|null> $colors Team colour by vest; a player without one keeps the team
     */
    private function regroup(Game $game, array $colors): Game {
        if (array_all($game->players(), static fn (Player $player): bool => ! array_key_exists($player->vest, $colors) || $colors[$player->vest] === $player->team?->color)) {
            return $game;
        }
        $copy = new Game(
            $game->system,
            $game->code,
            $game->start,
            $game->type,
            $game->modeName,
            $game->modeCode,
            $game->end,
            $game->fileTime,
            $game->importTime,
            $game->syncedAt,
            $game->resultsFile,
            $game->fileNumber,
            $game->timing,
            $game->lives,
            $game->ammo,
            $game->respawn,
            $game->allowFriendlyFire,
            $game->arenaId,
            $game->musicId,
            $game->groupId,
            $game->visited,
            $game->photosSecret,
            $game->photosPublic,
            $game->meta,
            $game->settings,
        );
        if ($game->id !== null) {
            $copy->assignId($game->id);
        }

        /** @var SplObjectStorage<Team,Team> $teams */
        $teams = new SplObjectStorage();
        foreach ($game->teams() as $old) {
            $team = new Team($old->color, $old->name, $old->score, $old->bonus, $old->position, $old->tournamentTeamId);
            if ($old->id !== null) {
                $team->assignId($old->id);
            }
            $copy->addTeam($team);
            $teams[$old] = $team;
        }
        foreach ($game->players() as $old) {
            $player = new Player(
                $old->system,
                $old->vest,
                $old->name,
                $old->score,
                $old->skill,
                $old->shots,
                $old->accuracy,
                $old->hits,
                $old->deaths,
                $old->position,
                $old->hitsOther,
                $old->hitsOwn,
                $old->deathsOther,
                $old->deathsOwn,
                $old->userId,
                $old->tournamentPlayerId,
                $old->stats,
                $old->rosterMemberId,
            );
            $team = array_key_exists($old->vest, $colors)
                ? ($colors[$old->vest] === null ? null : $copy->team($colors[$old->vest]))
                : ($old->team === null ? null : $teams[$old->team]);
            $copy->addPlayer($player, $team);
            if ($old->id !== null) {
                $player->assignId($old->id);
            }
        }
        foreach ($game->players() as $old) {
            foreach ($old->hitsOnPlayers() as $hit) {
                $copy->player($old->vest)?->addHits($copy->player($hit->target->vest) ?? $hit->target, $hit->count);
            }
        }

        return $copy;
    }
}
