<?php

declare(strict_types=1);

namespace App\Game\Domain\Scoring;

/** A player of a {@see Scoresheet} */
final readonly class SheetPlayer
{
    public function __construct(
        public int     $score,
        /** The part of the score the survival bonus is */
        public int     $survivalBonus = 0,
        public ?string $team = null,
        public int     $position = 0,
    ) {
    }

    public function withPosition(int $position): self {
        return new self($this->score, $this->survivalBonus, $this->team, $position);
    }
}
