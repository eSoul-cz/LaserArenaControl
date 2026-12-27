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
        throw new \LogicException('Not implemented.');
    }
}
