<?php

declare(strict_types=1);

namespace App\Game\Domain\Scoring;

/**
 * What the score of a game consists of, and when places follow from it. Every change of a finished game by hand, and a
 * result file written again, is a step from one sheet to another; this class is the one place of that calculation.
 *
 * - A player's score is counted elsewhere (the console, or the mode's rules). It holds the survival bonus.
 * - A team's score is the sum of its players and what the console gave the team besides (or a row of a player that is
 *   missing or left over). A change of the players' scores keeps that difference. The one difference explained is the
 *   survival bonus older versions gave the players and not their team: such a team gets it.
 * - A game that changes its kind has other teams: each scores the sum of its players. A team without players keeps its
 *   score otherwise.
 * - Bonus points of a tournament match come on top of a team's score; together they are its total.
 * - Places follow where a total (or a player's score) changed; elsewhere the given ones stay, as the console may rank by
 *   more than the score. Places typed by the staff win over both.
 */
final readonly class Scoresheet
{
    /**
     * @param array<string,SheetTeam> $teams By a key that stays when the game is written again
     * @param array<int,SheetPlayer>  $players By vest
     */
    public function __construct(
        public array $teams,
        public array $players,
    ) {
    }

    /** The score of a team with its bonus points */
    public function total(string $team): int {
        return $this->teams[$team]->total();
    }

    /** Teams that lack just the survival bonus of their players get it. Places are left as they are. */
    public function repaired(): self {
        $teams = $this->teams;
        foreach ($teams as $key => $team) {
            $members = $this->members($key);
            $bonus = array_sum(array_map(static fn (SheetPlayer $player): int => $player->survivalBonus, $members));
            if ($bonus !== 0 && $team->score === self::sum($members) - $bonus) {
                $teams[$key] = $team->withScore($team->score + $bonus);
            }
        }

        return new self($teams, $this->players);
    }

    /**
     * The players have other scores, bonuses or teams: after a change of mode.
     *
     * @param array<int,SheetPlayer> $players By vest
     */
    public function withPlayers(array $players, bool $kindChanged): self {
        $before = $this->repaired();
        $after = new self($before->teams, $players);
        $teams = $after->teams;
        foreach ($teams as $key => $team) {
            $members = $after->members($key);
            if ($kindChanged) {
                $teams[$key] = $team->withScore(self::sum($members));
            } elseif ($members !== []) {
                $teams[$key] = $team->withScore(self::sum($members) + $team->score - self::sum($before->members($key)));
            }
        }

        return new self($teams, $players)->placed($this, $kindChanged);
    }

    /** The scores counted again from what the game holds: the players' stay, a team that lacks the bonus gets it */
    public function recalculated(): self {
        $sheet = $this->repaired()->placed($this);
        // Places that do not follow the scores are set anew
        if ( ! $sheet->playersFollow()) {
            $sheet = $sheet->rankPlayers();
        }
        if ( ! $sheet->teamsFollow()) {
            $sheet = $sheet->rankTeams();
        }

        return $sheet->handPlaced();
    }

    /**
     * The game is paired with a tournament match: the staff sees each team's total and place and may type others.
     *
     * A total typed other than shown is the team's result, kept as bonus points over its score. Places typed other than
     * shown are the result of all paired teams, whatever their scores.
     *
     * @param array<string,array{score:int|null,position:int|null}> $typed By team, the paired teams
     */
    public function paired(array $typed): self {
        $repaired = $this->repaired();
        $teams = $repaired->teams;
        // Places typed before and confirmed now stay typed
        $byHand = false;
        foreach ($typed as $key => ['position' => $position]) {
            $byHand = $byHand || $this->teams[$key]->handPosition !== null || ($position !== null && $position !== $this->teams[$key]->position);
        }
        foreach ($typed as $key => ['score' => $score, 'position' => $position]) {
            $team = $teams[$key];
            if ($score !== null && $score !== $this->total($key)) {
                $team = $team->withBonus($score === $team->score ? null : $score - $team->score);
            }
            $teams[$key] = $team->withHandPosition($byHand ? $position ?? $this->teams[$key]->position : null);
        }

        return new self($teams, $this->players)->placed($this);
    }

    /** @param array<string,int|null> $bonus By team; teams not given keep theirs */
    public function withBonus(array $bonus): self {
        $teams = $this->teams;
        foreach ($bonus as $key => $points) {
            $teams[$key] = $teams[$key]->withBonus($points);
        }

        return new self($teams, $this->players)->placed($this);
    }

    /** The match is taken back: its bonus points and the places typed for it go with it */
    public function withoutMatch(): self {
        $teams = array_map(static fn (SheetTeam $team): SheetTeam => $team->withBonus(null)->withHandPosition(null), $this->teams);
        $sheet = new self($teams, $this->players)->placed($this);

        // Places typed by hand say nothing about the scores
        return array_any($this->teams, static fn (SheetTeam $team): bool => $team->handPosition !== null) ? $sheet->rankTeams() : $sheet;
    }

    /**
     * The game as it was (`$original`) with what was changed besides the mode since: bonus points and typed places.
     */
    public function restored(self $original): self {
        $teams = $this->teams;
        foreach ($teams as $key => $team) {
            $was = $original->teams[$key] ?? null;
            if ($was !== null) {
                $teams[$key] = new SheetTeam($was->score, $team->bonus, $was->position, $team->handPosition);
            }
        }
        $players = $this->players;
        foreach ($players as $vest => $player) {
            $players[$vest] = $original->players[$vest] ?? $player;
        }

        return new self($teams, $players)->placed($original)->handPlaced();
    }

    /**
     * The result file is written again: the scores, teams and places of the file, with the bonus points and typed places
     * of this stored sheet.
     */
    public function importedAgain(self $file): self {
        $teams = $file->teams;
        foreach ($teams as $key => $team) {
            $kept = $this->teams[$key] ?? null;
            $teams[$key] = $team->withBonus($kept?->bonus)->withHandPosition($kept?->handPosition);
        }

        return new self($teams, $file->players)->placed($file);
    }

    /** @return array<string,int> How much each team with players scores besides their sum, where it is not nothing */
    public function differences(): array {
        $differences = [];
        foreach ($this->teams as $key => $team) {
            $members = $this->members($key);
            $difference = $team->score - self::sum($members);
            if ($members !== [] && $difference !== 0) {
                $differences[$key] = $difference;
            }
        }

        return $differences;
    }

    /** @return list<SheetPlayer> */
    private function members(string $team): array {
        return array_values(array_filter($this->players, static fn (SheetPlayer $player): bool => $player->team === $team));
    }

    /** @param list<SheetPlayer> $players */
    private static function sum(array $players): int {
        return array_sum(array_map(static fn (SheetPlayer $player): int => $player->score, $players));
    }

    /**
     * Places of what changed since `$before`; typed places over them.
     */
    private function placed(self $before, bool $all = false): self {
        $sheet = $this;
        $playersChanged = $all || array_any(
            $this->players,
            static fn (SheetPlayer $player, int $vest): bool => ($before->players[$vest] ?? null)?->score !== $player->score,
        );
        if ($playersChanged) {
            $sheet = $sheet->rankPlayers();
        }
        $teamsChanged = $all || array_any(
            $this->teams,
            static fn (SheetTeam $team, string $key): bool => ($before->teams[$key] ?? null)?->total() !== $team->total(),
        );
        if ($teamsChanged) {
            $sheet = $sheet->rankTeams();
        }

        return $sheet->handPlaced();
    }

    private function handPlaced(): self {
        $teams = array_map(
            static fn (SheetTeam $team): SheetTeam => $team->handPosition === null ? $team : $team->withPosition($team->handPosition),
            $this->teams,
        );

        return new self($teams, $this->players);
    }

    /** Places of the teams by their total; a team nobody is in is last, equal ones keep their order */
    private function rankTeams(): self {
        $order = [];
        foreach ($this->teams as $key => $team) {
            $order[$key] = [$this->members($key) === [], -$team->total(), $team->position ?: PHP_INT_MAX, $key];
        }
        uasort($order, static fn (array $a, array $b): int => $a <=> $b);
        $teams = $this->teams;
        foreach (array_keys($order) as $index => $key) {
            $teams[$key] = $teams[$key]->withPosition($index + 1);
        }

        return new self($teams, $this->players);
    }

    private function rankPlayers(): self {
        $order = [];
        foreach ($this->players as $vest => $player) {
            $order[$vest] = [-$player->score, $player->position ?: PHP_INT_MAX, $vest];
        }
        uasort($order, static fn (array $a, array $b): int => $a <=> $b);
        $players = $this->players;
        foreach (array_keys($order) as $index => $vest) {
            $players[$vest] = $players[$vest]->withPosition($index + 1);
        }

        return new self($this->teams, $players);
    }

    /** Whether no player with a place is behind one with a lower score; a player without a place is not ranked */
    private function playersFollow(): bool {
        $places = [];
        foreach ($this->players as $player) {
            if ($player->position > 0) {
                $places[$player->position] = $player->score;
            }
        }
        ksort($places);

        return self::descending(array_values($places));
    }

    /** The same for the teams, with a team nobody is in behind every other one */
    private function teamsFollow(): bool {
        $places = [];
        foreach ($this->teams as $key => $team) {
            if ($team->position > 0) {
                $places[$team->position] = $this->members($key) === [] ? PHP_INT_MIN : $team->total();
            }
        }
        ksort($places);

        return self::descending(array_values($places));
    }

    /** @param list<int> $values */
    private static function descending(array $values): bool {
        for ($i = 1; $i < count($values); ++$i) {
            if ($values[$i] > $values[$i - 1]) {
                return false;
            }
        }

        return true;
    }
}
