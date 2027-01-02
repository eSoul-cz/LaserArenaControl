<?php

declare(strict_types=1);

namespace App\Competition\Dto;

use App\Competition\Models\Game;
use App\Competition\Models\GameTeam;

/** A match of two teams stored as a draw whose game has a winner, or one that cannot be told */
final readonly class RecountedMatch
{
    /**
     * @param list<array{GameTeam,int}> $slots The teams of the match with the points each should have
     * @param string|null               $kept  Why the match is left as it is
     */
    public function __construct(
        public Game    $match,
        public array   $slots,
        public ?string $kept = null,
    ) {
    }
}
