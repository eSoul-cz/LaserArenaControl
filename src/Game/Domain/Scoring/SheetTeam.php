<?php

declare(strict_types=1);

namespace App\Game\Domain\Scoring;

/** A team of a {@see Scoresheet} */
final readonly class SheetTeam
{
    public function __construct(
        /** The score without bonus points */
        public int  $score,
        /** Bonus points of a tournament match */
        public ?int $bonus = null,
        public int  $position = 0,
        /** The place the staff typed, which wins over the score */
        public ?int $handPosition = null,
    ) {
    }

    public function total(): int {
        return $this->score + ($this->bonus ?? 0);
    }

    public function withScore(int $score): self {
        return new self($score, $this->bonus, $this->position, $this->handPosition);
    }

    public function withBonus(?int $bonus): self {
        return new self($this->score, $bonus, $this->position, $this->handPosition);
    }

    public function withPosition(int $position): self {
        return new self($this->score, $this->bonus, $position, $this->handPosition);
    }

    public function withHandPosition(?int $position): self {
        return new self($this->score, $this->bonus, $this->position, $position);
    }
}
