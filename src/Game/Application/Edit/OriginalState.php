<?php

declare(strict_types=1);

namespace App\Game\Application\Edit;

use App\Game\Domain\Scoring\Scoresheet;
use App\Game\Domain\Scoring\SheetPlayer;
use App\Game\Domain\Scoring\SheetTeam;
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
        private array            $players,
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

    /** @return array<int,Team|null> The team each remembered player was in, among the teams of the game, by vest */
    public function teams(Game $game): array {
        $teams = [];
        foreach ($game->players() as $player) {
            if (array_key_exists($player->vest, $this->players)) {
                $ref = $this->players[$player->vest]['team'];
                $teams[$player->vest] = $ref === null ? null : self::find($game, $ref);
            }
        }

        return $teams;
    }

    /** The scores, bonuses and places the game had, by the keys of its teams now */
    public function sheet(Game $game): Scoresheet {
        $teams = [];
        foreach ($game->teams() as $team) {
            $was = $this->state($team);
            if ($was !== null) {
                $teams[Scoresheets::key($team)] = new SheetTeam($was['score'], $was['bonus'], $was['position']);
            }
        }
        $players = [];
        foreach ($this->players as $vest => $player) {
            $team = $player['team'] === null ? null : self::find($game, $player['team']);
            $players[$vest] = new SheetPlayer($player['score'], $player['bonus'], $team === null ? null : Scoresheets::key($team), $player['position']);
        }

        return new Scoresheet($teams, $players);
    }

    /** Give the game the kind and catalogue mode it had; {@see sheet()} holds its scores */
    public function apply(Game $game): void {
        $game->type = $this->type;
        $game->modeCode = $this->code;
        if ($this->legacyType !== null) {
            $legacy = self::legacy($game);
            $legacy['gameType'] = $this->legacyType;
            self::setLegacy($game, $legacy);
        }
    }

    /** A recalculation of the game counts the remembered one the same way */
    public function recalculate(Game $game): void {
        $sheet = $this->sheet($game)->recalculated();
        foreach ($game->teams() as $team) {
            $now = $sheet->teams[Scoresheets::key($team)] ?? null;
            foreach ($this->teams as &$state) {
                if ($now !== null && $state === $this->state($team)) {
                    $state['score'] = $now->score;
                    $state['position'] = $now->position;
                }
            }
            unset($state);
        }
        foreach ($this->players as $vest => &$player) {
            $now = $sheet->players[$vest];
            $player['position'] = $now->position;
        }
        unset($player);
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
        if ($now === null) {
            return;
        }
        if ($before === null) {
            // The stored game was not changed by hand: what it has is what it had
            new self($now->mode, $stored->modeCode ?? $now->code, $now->type, $now->takesBonus, $now->players, $now->teams, $now->legacyType)->keep($file);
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
        new self($now->mode, $before->code ?? $now->code, $now->type, $now->takesBonus, $players, $teams, $now->legacyType)->keep($file);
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
