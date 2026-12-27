<?php

declare(strict_types=1);

namespace App\Groups\Domain;

use InvalidArgumentException;
use Random\Randomizer;

/**
 * Splits people into teams, at random or fair (the sums of strength as close as they can be).
 */
final readonly class DivideTeams
{
    public function __construct(
        private Randomizer $randomizer,
    ) {
    }

    /**
     * @param array<int,float> $strength Everybody of the group: strength by person id ({@see Strength::of()})
     * @param list<TeamState>  $teams    Teams that aren't retired, in their order. A paused team isn't touched.
     * @param int              $size     The most people in a team
     * @param bool             $fill     Fill the free places of the existing teams
     * @param bool             $create   Make new teams for who is left (with $who = All and no $fill: only new teams)
     * @param list<int>        $paused   People on a pause; they stay where they are
     *
     * @throws InvalidArgumentException $size below 1, or neither $fill nor $create
     */
    public function plan(
        array $strength,
        array $teams,
        DivideWho $who,
        int $size,
        bool $fill,
        bool $create,
        bool $fair,
        array $paused = [],
    ): DividePlan {
        if ($size < 1 || ( ! $fill && ! $create)) {
            throw new InvalidArgumentException('Teams need a size and somewhere to go.');
        }
        $pause = array_fill_keys($paused, true);
        $teamed = $active = [];
        foreach ($teams as $team) {
            foreach ($team->people as $person) {
                $teamed[$person] = true;
                if ($team->paused) {
                    $pause[$person] = true;
                }
            }
            if ( ! $team->paused) {
                $active[] = $team;
            }
        }

        $pool = $left = [];
        foreach (array_keys($strength) as $person) {
            if ($who === DivideWho::Free && isset($teamed[$person])) {
                continue;
            }
            if (isset($pause[$person])) {
                $left[] = $person;
            } else {
                $pool[] = $person;
            }
        }
        $waiting = count($pool);

        // The slots: the people who stay, and how many places each gets. Everybody anew leaves only who pauses.
        $kept = $places = [];
        foreach ($active as $i => $team) {
            $kept[$i] = $who === DivideWho::All
                ? array_values(array_filter($team->people, static fn (int $person): bool => isset($pause[$person])))
                : $team->people;
            $places[$i] = 0;
        }
        if ($fill) {
            while ($waiting > 0) {
                $smallest = null;
                foreach ($kept as $i => $people) {
                    $count = count($people) + $places[$i];
                    if ($count < $size && ($smallest === null || $count < count($kept[$smallest]) + $places[$smallest])) {
                        $smallest = $i;
                    }
                }
                if ($smallest === null) {
                    break;
                }
                $places[$smallest]++;
                $waiting--;
            }
        }
        $existing = count($active);
        if ($create && $waiting > 0) {
            $new = intdiv($waiting + $size - 1, $size);
            for ($i = 0; $i < $new; $i++) {
                $places[$existing + $i] = intdiv($waiting, $new) + ($i < $waiting % $new ? 1 : 0);
            }
            $waiting = 0;
        }

        $pool = array_values($this->randomizer->shuffleArray($pool));
        // Cut before anybody is sorted by strength: who gets no place is drawn, not the weakest.
        $total = array_sum($places);
        $noRoom = array_slice($pool, $total);
        $pool = array_slice($pool, 0, $total);
        if ($fair) {
            $sums = [];
            foreach (array_keys($places) as $i) {
                $sums[$i] = 0.0;
                foreach ($kept[$i] ?? [] as $person) {
                    $sums[$i] += isset($pause[$person]) ? 0.0 : $strength[$person] ?? 0.0;
                }
            }
            $assigned = self::fair($pool, $places, $sums, $strength);
        } else {
            $assigned = [];
            $from = 0;
            foreach ($places as $i => $count) {
                $assigned[$i] = array_slice($pool, $from, $count);
                $from += $count;
            }
        }

        $changed = $removed = [];
        foreach ($active as $i => $team) {
            $people = [...$kept[$i], ...$assigned[$i]];
            if (count($people) !== count($team->people) || array_diff($people, $team->people) !== []) {
                $changed[$team->id] = $people;
                if ($people === [] && ! $team->fixed) {
                    $removed[] = $team->id;
                }
            }
        }
        $created = [];
        for ($i = $existing; $i < count($places); $i++) {
            $created[] = $assigned[$i];
        }
        return new DividePlan($changed, $created, $noRoom, $left, $removed);
    }

    /**
     * Strongest first, each to the weakest side with a free place (a snake draft that also counts who is there already),
     * then swaps of two people as long as one brings their sides closer.
     *
     * @param list<int>        $pool     Shuffled (decides between equals), not more people than there are places
     * @param array<int,int>   $places   Free places by slot
     * @param array<int,float> $sums     Strength already in each slot
     * @param array<int,float> $strength
     *
     * @return array<int,list<int>> People by slot
     */
    private static function fair(array $pool, array $places, array $sums, array $strength): array {
        usort($pool, static fn (int $a, int $b): int => $strength[$b] <=> $strength[$a]);
        $assigned = array_fill_keys(array_keys($places), []);
        foreach ($pool as $person) {
            $weakest = null;
            foreach ($places as $i => $free) {
                if ($free > count($assigned[$i]) && ($weakest === null || $sums[$i] < $sums[$weakest])) {
                    $weakest = $i;
                }
            }
            if ($weakest === null) {
                break;
            }
            $assigned[$weakest][] = $person;
            $sums[$weakest] += $strength[$person];
        }

        $slots = array_keys($assigned);
        do {
            $swapped = false;
            foreach ($slots as $x => $i) {
                foreach (array_slice($slots, $x + 1) as $j) {
                    foreach (array_keys($assigned[$i]) as $k) {
                        foreach (array_keys($assigned[$j]) as $l) {
                            $a = $assigned[$i][$k];
                            $b = $assigned[$j][$l];
                            $moved = $strength[$a] - $strength[$b];
                            // Lowers the sum of squares of the sides, so the loop ends.
                            if ($moved * ($moved - ($sums[$i] - $sums[$j])) < -1e-6) {
                                $assigned[$i][$k] = $b;
                                $assigned[$j][$l] = $a;
                                $sums[$i] -= $moved;
                                $sums[$j] += $moved;
                                $swapped = true;
                            }
                        }
                    }
                }
            }
        } while ($swapped);

        // The swaps wrote into the middle of the lists; say that they still are lists.
        return array_map(array_values(...), $assigned);
    }
}
