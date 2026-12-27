<?php

declare(strict_types=1);

namespace App\Game\Application\Edit;

use App\Game\Domain\Scoring\Scoresheet;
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
 * penalties and the other parts of the console) stays as the console counted it. What teams score and where they place
 * follows from that in {@see Scoresheet}.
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
     * @param bool $keepKind The kind of `$to` is demanded, as a file written again keeps the kind the game has: the mode
     *                       the game had gives it back only with that kind
     *
     * @return Game The changed game: the given one, or a copy of it when players moved between teams
     * @throws EditRefused
     */
    public function change(Game $game, ?HandMode $from, HandMode $to, ?array $colors = null, bool $keepKind = false): Game {
        if ($from !== null && $from->number === $to->number && $to->type === $game->type && $from->bonusNeedsAmmo === $to->bonusNeedsAmmo) {
            return $game;
        }
        $original = OriginalState::of($game) ?? OriginalState::remember($game, $from);
        // Every change counts from the game as it was, with the bonus points and typed places it has now
        $game = $this->regroup($game, $original->teams($game));
        $sheet = Scoresheets::of($game)->restored($original->sheet($game));
        Scoresheets::write($sheet, $game);
        $original->apply($game);
        // The mode it had gives the game as it was, whatever changes there were between
        if ($original->mode !== null && $to->number === $original->mode && ( ! $keepKind || $to->type === $original->type)) {
            $original->forget($game);

            return $game;
        }

        // A mode that awards the bonus too leaves it to the players who have it
        if ($original->takesBonus && $to->bonusNeedsAmmo === null) {
            $this->takeBonus($game);
        }
        $turned = $to->type !== $game->type;
        if ($turned) {
            $game = $to->type->isSolo() ? $this->toSolo($game, $colors) : $this->toTeam($game, $colors);
        }
        if ($to->bonusNeedsAmmo !== null) {
            $this->awardBonus($game, $to->bonusNeedsAmmo);
        }
        Scoresheets::write($sheet->withPlayers(Scoresheets::of($game)->players, $turned), $game);
        $game->modeCode = HandModes::catalogueCode($game, $to);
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
        $sheet = Scoresheets::of($game);
        $this->awardBonus($game, $needsAmmo);
        Scoresheets::write($sheet->withPlayers(Scoresheets::of($game)->players, false), $game);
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
            throw new EditRefused(EditRefusal::ScoresDiffer, [$different]);
        }
        Scoresheets::write(Scoresheets::of($game)->recalculated(), $game);
        OriginalState::of($game)?->recalculate($game);
    }

    /**
     * What a change says about the teams of a game whose score stays other than the sum of their players; empty when
     * there is none.
     */
    public static function keptNote(Game $game): string {
        $differences = $game->type->isSolo() ? [] : Scoresheets::of($game)->differences();

        return $differences === [] ? '' : sprintf(
            lang('Skóre týmů se o %s liší od součtu jejich hráčů a zůstává tak', domain: 'results'),
            implode(', ', array_map(static fn (int $difference): string => sprintf('%+d', $difference), $differences)),
        );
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
            throw new EditRefused(EditRefusal::NoScoring);
        }
        $scoring = $settings->scoring;
        $counted = $type->isSolo()
            ? [
                [$player->hits, $scoring->hitOther, EditRefusal::NoHitPoints],
                [$player->deaths, $scoring->deathOther, EditRefusal::NoDeathPoints],
            ]
            : [
                [$player->hitsOther, $scoring->hitOther, EditRefusal::NoHitPoints],
                [$player->hitsOwn, $scoring->hitOwn, EditRefusal::NoOwnHitPoints],
                [$player->deathsOther, $scoring->deathOther, EditRefusal::NoDeathPoints],
                [$player->deathsOwn, $scoring->deathOwn, EditRefusal::NoOwnDeathPoints],
            ];
        $counted[] = [$player->shots, $scoring->shot, EditRefusal::NoShotPoints];

        $score = 0;
        foreach ($counted as [$count, $points, $what]) {
            if ($count === 0) {
                continue;
            }
            if ($points === null) {
                throw new EditRefused($what);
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
            throw new EditRefused(EditRefusal::NoLives);
        }
        foreach ($game->players() as $player) {
            $stats = $player->stats;
            if ( ! $stats instanceof LaserMaxxPlayerStats || $stats->scoreBonus !== 0 || $player->remainingLives() <= 0) {
                continue;
            }
            if ($needsAmmo) {
                // EVO-6: the ammo the console reports. EVO-5: the ammo the game was given less the shots.
                if ($stats instanceof Evo5PlayerStats && $game->ammo === null) {
                    throw new EditRefused(EditRefusal::NoAmmo);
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
            throw new EditRefused(EditRefusal::NoTeams);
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
