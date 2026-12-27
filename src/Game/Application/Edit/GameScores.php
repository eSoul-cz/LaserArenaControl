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
use Psr\Log\LoggerInterface;
use SplObjectStorage;

/**
 * Scores, teams and places of a stored LaserMaxx game whose mode changes.
 *
 * The scores are the console's. Only two things of a mode change them: whether the game is played in teams (what a hit
 * and a death are worth then), and the survival bonus. Everything else a score is made of (shots, mines, power-ups,
 * penalties and the other parts of the console) stays as the console counted it.
 *
 * A team scores the sum of its players, and bonus points of a tournament come on top of that. A stored team score that is
 * not that sum is the console's: a row of a player may be missing, or left from an earlier import. A change keeps the
 * difference on top of the new sum. The one difference explained is the survival bonus older versions gave the players
 * and not their team; such a team gets it.
 *
 * The first change of the mode remembers the game as it was (`meta.legacy.staff`, {@see OriginalState}). Every later
 * change is counted from that, so changes there and back give the same game, and the mode the game had gives it back
 * exactly. Where the game does not hold what a score needs, the change is refused ({@see EditRefused}).
 */
final readonly class GameScores
{
    public const int SURVIVAL_BONUS = 1000;

    public function __construct(private LoggerInterface $logger) {
    }

    /**
     * Give the game the mode `$to` in place of `$from`.
     *
     * @param HandMode|null $from The mode the game has, null when it has none with a number
     * @param array<int,int|null>|null $colors The team colour of each player by vest, when the kind of game changes;
     *                                         null takes the teams the game had, or puts everybody into the first team
     *                                         of a game that becomes solo
     *
     * @return Game The changed game: the given one, or a copy of it when players moved between teams
     * @throws EditRefused
     */
    public function change(Game $game, ?HandMode $from, HandMode $to, ?array $colors = null): Game {
        if ($from !== null && $from->number === $to->number && $to->type === $game->type && $from->bonusNeedsAmmo === $to->bonusNeedsAmmo) {
            return $game;
        }
        $original = OriginalState::of($game);
        if ($original === null) {
            $original = OriginalState::remember($game, $from);
        } else {
            $game = $this->restore($game, $original);
        }

        // Bonus points given by hand since then count for the places
        $bonusChanged = static fn (Game $changed): bool => array_any($changed->teams(), static fn (Team $team): bool => $team->bonus !== $original->bonusOf($team));
        // The mode it had gives the game as it was, whatever changes there were between
        if ($original->mode !== null && $to->number === $original->mode) {
            $original->forget($game);
            if ($bonusChanged($game)) {
                $this->rankTeams($game);
            }

            return $game;
        }

        if ($original->takesBonus) {
            $this->takeBonus($game);
        }
        $turned = $to->type !== $game->type;
        // A game that changes its kind has other teams
        $kept = $turned ? null : $this->keptDifferences($game);
        if ($turned) {
            $game = $to->type->isSolo() ? $this->toSolo($game, $colors) : $this->toTeam($game, $colors);
        }
        if ($to->bonusNeedsAmmo !== null) {
            $this->awardBonus($game, $to->bonusNeedsAmmo);
        }
        $this->sumTeams($game, $kept);
        $game->modeCode = HandModes::catalogueCode($game, $to);
        // The places the game had stay where nothing they are made of changed
        if ($turned || $original->differs($game)) {
            $this->rank($game);
        } elseif ($bonusChanged($game)) {
            $this->rankTeams($game);
        }
        $original->keep($game);

        return $game;
    }

    /**
     * Give a game that was just imported the survival bonus of its mode, where the console's import does not know the
     * mode awards one: the arena's own survival modes. The same rule as a change of mode by hand.
     *
     * @throws EditRefused
     */
    public function award(Game $game, bool $needsAmmo): void {
        $kept = $this->keptDifferences($game);
        $this->awardBonus($game, $needsAmmo);
        $this->sumTeams($game, $kept);
        $this->rank($game);
    }

    /**
     * Count the scores again from what the game holds. Its mode is the one its scores are of, so the players' scores
     * stay; a team that lacks their survival bonus gets it, and places that do not follow the scores are set anew.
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
        foreach ($game->teams() as $team) {
            $this->repairTeam($team);
        }
        OriginalState::of($game)?->repairTeams($game);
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

    /**
     * Give a team the survival bonus of its players where its score lacks just that.
     */
    public function repairTeam(Team $team): void {
        $bonus = 0;
        foreach ($team->players() as $player) {
            $stats = $player->stats;
            if ($stats instanceof LaserMaxxPlayerStats && $stats->scoreBonus === self::SURVIVAL_BONUS) {
                $bonus += self::SURVIVAL_BONUS;
            }
        }
        if ($bonus > 0 && $team->score === self::total($team) - $bonus) {
            $team->score += $bonus;
        }
    }

    /**
     * What a change says about the teams of a game whose score stays other than the sum of their players; empty when
     * there is none.
     */
    public static function keptNote(Game $game): string {
        $differences = [];
        foreach ($game->type->isSolo() ? [] : $game->teams() as $team) {
            $difference = $team->score - self::total($team);
            if ($team->playerCount() > 0 && $difference !== 0) {
                $differences[] = sprintf('%+d', $difference);
            }
        }

        return $differences === [] ? '' : sprintf(
            '. %d team score(s) keep their difference to the sum of the players: %s',
            count($differences),
            implode(', ', $differences),
        );
    }

    /**
     * What each team has besides the sum of its players and keeps, after {@see repairTeam()}.
     *
     * @return SplObjectStorage<Team,int>
     */
    private function keptDifferences(Game $game): SplObjectStorage {
        /** @var SplObjectStorage<Team,int> $kept */
        $kept = new SplObjectStorage();
        foreach ($game->teams() as $team) {
            $this->repairTeam($team);
            $kept[$team] = $team->score - self::total($team);
        }

        return $kept;
    }

    /**
     * The scores of the teams from the sums of their players and what they keep besides. A team without players keeps its
     * score, but for a game that changed its kind: there it scores what its players do.
     *
     * @param SplObjectStorage<Team,int>|null $kept Null for a game that changed its kind
     */
    private function sumTeams(Game $game, ?SplObjectStorage $kept): void {
        foreach ($game->teams() as $team) {
            if ($kept === null) {
                $team->score = self::total($team);
            } elseif ($team->playerCount() > 0) {
                $team->score = self::total($team) + $kept[$team];
            }
        }
    }

    private static function total(Team $team): int {
        return array_sum(array_map(static fn (Player $player): int => $player->score, $team->players()));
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
        $first = $game->teams()[0] ?? null;
        $teams = [];
        foreach ($game->players() as $player) {
            $teams[$player->vest] = $colors === null ? $first : self::teamOfColor($game, $colors[$player->vest] ?? null, $player->team);
        }

        return $this->turn($game, GameType::Solo, $teams);
    }

    /**
     * @param array<int,int|null>|null $colors
     *
     * @throws EditRefused
     */
    private function toTeam(Game $game, ?array $colors): Game {
        $teams = [];
        $used = [];
        foreach ($game->players() as $player) {
            $team = $colors === null ? $player->team : self::teamOfColor($game, $colors[$player->vest] ?? null, $player->team);
            $teams[$player->vest] = $team;
            if ($team !== null) {
                $used[spl_object_id($team)] = true;
            }
        }
        if (count($used) < 2) {
            throw new EditRefused('The game was played without teams, it cannot be changed to a team mode.');
        }

        return $this->turn($game, GameType::Team, $teams);
    }

    private static function teamOfColor(Game $game, ?int $color, ?Team $otherwise): ?Team {
        return $color === null ? $otherwise : $game->team($color) ?? $otherwise;
    }

    /**
     * Change the kind of a game. What the players did is worth something else then; the difference is added to their
     * scores, so that whatever a score holds that the game's data do not explain stays in it.
     *
     * @param array<int,Team|null> $teams The team of each player by vest
     *
     * @throws EditRefused
     */
    private function turn(Game $game, GameType $type, array $teams): Game {
        $game = $this->regroup($game, $teams);
        $unverified = 0;
        foreach ($game->players() as $player) {
            $counted = $this->score($game, $player, $type);
            try {
                $player->score += $counted - $this->score($game, $player, $game->type);
            } catch (EditRefused) {
                // A game that does not say what the kind it has was counted with: its scores are counted from its data
                $player->score = $counted;
                ++$unverified;
            }
        }
        if ($unverified > 0) {
            $this->logger->info('Scores of a game that changed its kind were counted from its data.', ['code' => $game->code, 'players' => $unverified]);
        }
        $game->type = $type;
        // LaserLiga is told the legacy type of a migrated game instead of the type of the game
        $legacy = OriginalState::legacy($game);
        unset($legacy['gameType']);
        OriginalState::setLegacy($game, $legacy);

        return $game;
    }

    /** The game as it was before its first change */
    private function restore(Game $game, OriginalState $original): Game {
        $teams = [];
        foreach ($game->players() as $player) {
            if (array_key_exists($player->vest, $original->players)) {
                $teams[$player->vest] = $original->teamOf($game, $player->vest);
            }
        }
        $game = $this->regroup($game, $teams);
        $original->apply($game);

        return $game;
    }

    /**
     * The game with its players in the given teams. A player never leaves a team of the domain, so a move makes a copy of
     * the game, with the same ids.
     *
     * @param array<int,Team|null> $assigned Team of the game by vest; a player without an entry keeps the team
     */
    private function regroup(Game $game, array $assigned): Game {
        if (array_all($game->players(), static fn (Player $player): bool => ! array_key_exists($player->vest, $assigned) || $assigned[$player->vest] === $player->team)) {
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
            $source = array_key_exists($old->vest, $assigned) ? $assigned[$old->vest] : $old->team;
            $team = $source === null ? null : $teams[$source];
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
