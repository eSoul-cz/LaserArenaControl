<?php

declare(strict_types=1);

namespace App\Groups\Domain;

/** A team of a finished game, for the ranking */
final readonly class RankingSide
{
    /**
     * @param int|null $teamId The team of the group that played it, null when none was named
     */
    public function __construct(
        public int    $color,
        public string $name,
        public ?int   $teamId,
        public int    $score,
        public int    $bonus,
    ) {
    }
}
