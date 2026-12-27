<?php

declare(strict_types=1);

namespace App\Groups\Domain;

/**
 * Two teams that should play next, and why.
 */
final readonly class Suggestion
{
    /**
     * @param array{int,int} $teamIds
     * @param array{int,int} $waitingMinutes In the order of $teamIds
     * @param int            $met            Games the two have together, played and prepared
     */
    public function __construct(
        public array $teamIds,
        public array $waitingMinutes,
        public int $met,
    ) {
    }
}
