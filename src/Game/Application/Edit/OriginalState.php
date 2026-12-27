<?php

declare(strict_types=1);

namespace App\Game\Application\Edit;

use Lsr\LgDomain\Game\Game;
use Lsr\LgDomain\Game\GameType;
use Lsr\LgDomain\Game\Stats\LaserMaxxPlayerStats;
use Lsr\LgDomain\Game\Team;

/**
 * A stored game as it was before the first change of its mode by hand, kept in `meta.legacy.staff`: the mode number and
 * catalogue mode, the kind of game, each player's score, survival bonus, place and team, and each team's score and place.
 * A team is known by its id, and by its colour where it has none yet; no team is not a team without a colour.
 *
 * Bonus points of a tournament, links to it, the group and the skill are not part of it: the first are changes of their
 * own, the skill is calculated again.
 *
 * @phpstan-type TeamRef array{id:int|null,color:int|null}
 * @phpstan-type PlayerState array{score:int,bonus:int,position:int,team:TeamRef|null}
 * @phpstan-type TeamState array{id:int|null,color:int|null,score:int,position:int,bonus:int|null}
 */
final class OriginalState
{
    private const string KEY = 'staff';

    /**
     * @param array<int,PlayerState> $players By vest
     * @param list<TeamState> $teams
     */
    private function __construct(
        public readonly ?int     $mode,
        public readonly ?string  $code,
        public readonly GameType $type,
        /** Whether the mode the game had may have given the survival bonus its players hold */
        public readonly bool     $takesBonus,
        public readonly array    $players,
        private array            $teams,
        private readonly ?string $legacyType,
    ) {
    }

    public static function of(Game $game): ?self {
        $state = self::legacy($game)[self::KEY] ?? null;
        if ( ! is_array($state)) {
            return null;
        }

        /** @var array{mode:int|null,code:string|null,type:string,takes:bool,players:array<int,PlayerState>,teams:list<TeamState>,gameType?:string} $state */
        return new self($state['mode'], $state['code'], GameType::from($state['type']), $state['takes'], $state['players'], $state['teams'], $state['gameType'] ?? null);
    }

    /**
     * @param HandMode|null $mode The mode the game has
     */
    public static function remember(Game $game, ?HandMode $mode): self {
        $players = [];
        foreach ($game->players() as $player) {
            $stats = $player->stats;
            $players[$player->vest] = [
                'score'    => $player->score,
                'bonus'    => $stats instanceof LaserMaxxPlayerStats ? $stats->scoreBonus : 0,
                'position' => $player->position,
                'team'     => $player->team === null ? null : ['id' => $player->team->id, 'color' => $player->team->color],
            ];
        }
        $teams = [];
        foreach ($game->teams() as $team) {
            $teams[] = ['id' => $team->id, 'color' => $team->color, 'score' => $team->score, 'position' => $team->position, 'bonus' => $team->bonus];
        }
        $legacyType = self::legacy($game)['gameType'] ?? null;
        $state = new self(
            $mode?->number,
            $game->modeCode,
            $game->type,
            // A mode whose base is not known may have been a survival one
            $mode === null || $mode->bonusNeedsAmmo !== null || $mode->code === null,
            $players,
            $teams,
            is_string($legacyType) ? $legacyType : null,
        );
        $state->keep($game);

        return $state;
    }

    /** The team the player was in, among the teams of the game */
    public function teamOf(Game $game, int $vest): ?Team {
        $ref = $this->players[$vest]['team'] ?? null;

        return $ref === null ? null : self::find($game, $ref);
    }

    /** Bonus points the team had */
    public function bonusOf(Team $team): ?int {
        return $this->state($team)['bonus'] ?? null;
    }

    /**
     * Give the game what it had: its kind, catalogue mode, players' scores, bonuses and places, teams' scores and places.
     * Players stay in the teams they are in; {@see teamOf()} says where they were.
     */
    public function apply(Game $game): void {
        $game->type = $this->type;
        $game->modeCode = $this->code;
        foreach ($game->players() as $player) {
            $was = $this->players[$player->vest] ?? null;
            if ($was === null) {
                continue;
            }
            $player->score = $was['score'];
            $player->position = $was['position'];
            if ($player->stats instanceof LaserMaxxPlayerStats) {
                $player->stats->scoreBonus = $was['bonus'];
            }
        }
        foreach ($game->teams() as $team) {
            $was = $this->state($team);
            if ($was !== null) {
                $team->score = $was['score'];
                $team->position = $was['position'];
            }
        }
        if ($this->legacyType !== null) {
            $legacy = self::legacy($game);
            $legacy['gameType'] = $this->legacyType;
            self::setLegacy($game, $legacy);
        }
    }

    /** Whether the scores of the game are other than the ones it had */
    public function differs(Game $game): bool {
        foreach ($game->players() as $player) {
            if (($this->players[$player->vest]['score'] ?? null) !== $player->score) {
                return true;
            }
        }

        return array_any($game->teams(), fn (Team $team): bool => ($this->state($team)['score'] ?? null) !== $team->score);
    }

    /**
     * A recalculation gave teams the survival bonus their score lacked ({@see GameScores::repairTeam()}): the remembered
     * teams get it too.
     */
    public function repairTeams(Game $game): void {
        foreach ($this->teams as &$state) {
            $members = array_filter(
                $this->players,
                static fn (array $player): bool => $player['team'] !== null && $player['team']['id'] === $state['id'] && $player['team']['color'] === $state['color'],
            );
            $bonus = count(array_filter($members, static fn (array $player): bool => $player['bonus'] === GameScores::SURVIVAL_BONUS)) * GameScores::SURVIVAL_BONUS;
            if ($bonus > 0 && $state['score'] === array_sum(array_column($members, 'score')) - $bonus) {
                $state['score'] += $bonus;
            }
        }
        unset($state);
        $this->keep($game);
    }

    /**
     * Keep in the memory the players of a game written again that its new file no longer has.
     *
     * @param list<int> $vests Vests of the file
     */
    public static function keepLost(Game $stored, Game $file, array $vests): void {
        $before = self::of($stored);
        $now = self::of($file);
        if ($before === null || $now === null) {
            return;
        }
        $players = $now->players;
        foreach ($before->players as $vest => $player) {
            if ( ! in_array($vest, $vests, true)) {
                $players[$vest] = $player;
            }
        }
        $teams = $now->teams;
        foreach ($before->teams as $team) {
            if ( ! array_any($teams, static fn (array $known): bool => $known['color'] === $team['color'])) {
                $teams[] = $team;
            }
        }
        new self($now->mode, $now->code, $now->type, $now->takesBonus, $players, $teams, $now->legacyType)->keep($file);
    }

    public function keep(Game $game): void {
        $legacy = self::legacy($game);
        $legacy[self::KEY] = [
            'mode'    => $this->mode,
            'code'    => $this->code,
            'type'    => $this->type->value,
            'takes'   => $this->takesBonus,
            'players' => $this->players,
            'teams'   => $this->teams,
        ] + ($this->legacyType === null ? [] : ['gameType' => $this->legacyType]);
        self::setLegacy($game, $legacy);
    }

    /** The game is as it was again */
    public function forget(Game $game): void {
        $legacy = self::legacy($game);
        unset($legacy[self::KEY]);
        self::setLegacy($game, $legacy);
    }

    /** @return array<array-key,mixed> `meta.legacy`: what LAC keeps of a game and sends nowhere */
    public static function legacy(Game $game): array {
        $legacy = $game->meta['legacy'] ?? null;

        return is_array($legacy) ? $legacy : [];
    }

    /** @param array<array-key,mixed> $legacy */
    public static function setLegacy(Game $game, array $legacy): void {
        if ($legacy === []) {
            unset($game->meta['legacy']);
        } else {
            $game->meta['legacy'] = $legacy;
        }
    }

    /** @return TeamState|null */
    private function state(Team $team): ?array {
        return array_find($this->teams, static fn (array $state): bool => $state['id'] !== null && $state['id'] === $team->id)
            ?? array_find($this->teams, static fn (array $state): bool => $state['id'] === null && $state['color'] === $team->color);
    }

    /** @param TeamRef $ref */
    private static function find(Game $game, array $ref): ?Team {
        return array_find($game->teams(), static fn (Team $team): bool => $ref['id'] !== null && $team->id === $ref['id'])
            ?? ($ref['color'] === null ? null : $game->team($ref['color']));
    }
}
