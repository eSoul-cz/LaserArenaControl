<?php

declare(strict_types=1);

namespace App\Groups\Domain;

/**
 * Who should play next: teams not yet waiting in the line, that have met the least, that have waited the longest.
 */
final class NextPair
{
    /**
     * @param list<NextPairTeam> $teams    In their order, which decides ties
     * @param list<list<int>>    $games    The team ids of each played or running game
     * @param list<list<int>>    $prepared The team ids of each prepared game
     */
    public static function suggest(array $teams, array $games, array $prepared = []): ?Suggestion {
        $met = [];
        foreach ([...$games, ...$prepared] as $game) {
            foreach ($game as $a) {
                foreach ($game as $b) {
                    if ($a !== $b) {
                        $met[$a][$b] = ($met[$a][$b] ?? 0) + 1;
                    }
                }
            }
        }
        $queued = array_fill_keys(array_merge([], ...$prepared), 1);

        $best = null;
        $bestRank = [];
        $here = array_values(array_filter($teams, static fn (NextPairTeam $team): bool => ! $team->paused));
        foreach ($here as $i => $a) {
            foreach (array_slice($here, $i + 1) as $b) {
                // Smaller is better: in the line already, met before, waited shorter.
                $rank = [
                    ($queued[$a->id] ?? 0) + ($queued[$b->id] ?? 0),
                    $met[$a->id][$b->id] ?? 0,
                    -($a->waitingMinutes + $b->waitingMinutes),
                ];
                if ($best === null || $rank < $bestRank) {
                    $best = new Suggestion([$a->id, $b->id], [$a->waitingMinutes, $b->waitingMinutes], $rank[1]);
                    $bestRank = $rank;
                }
            }
        }
        return $best;
    }
}
