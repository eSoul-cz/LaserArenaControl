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

    /** Whether the same match read later still has this game, these scores and points, and the same ones are right */
    public function sameAs(self $later): bool {
        return $later->kept === null && $this->match->code === $later->match->code && $this->values() === $later->values();
    }

    /** @return array<int,array{int|null,int|null,int|null,int}> Team, score, points and right points by slot id */
    private function values(): array {
        $values = [];
        foreach ($this->slots as [$slot, $right]) {
            $values[(int) $slot->id] = [$slot->team?->id, $slot->score, $slot->points, $right];
        }
        ksort($values);

        return $values;
    }
}
