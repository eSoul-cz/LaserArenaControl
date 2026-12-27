<?php

declare(strict_types=1);

namespace App\Groups\Domain;

/**
 * A team that isn't retired.
 */
final readonly class TeamState
{
    /**
     * @param list<int> $people
     * @param bool      $fixed  It has a game: its people don't change any more
     */
    public function __construct(
        public int $id,
        public array $people,
        public bool $fixed = false,
        public bool $paused = false,
    ) {
    }
}
