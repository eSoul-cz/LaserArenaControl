<?php

declare(strict_types=1);

namespace App\Game\Application\Edit;

use Lsr\LgDomain\Game\GameType;

/**
 * What a game mode means for the scores of a game it is given to.
 */
final readonly class HandMode
{
    public function __construct(
        /** The legacy mode number */
        public ?int     $number,
        public GameType $type,
        /** The base mode of the catalogue the mode belongs to, null when it is not known */
        public ?string  $code,
        /** Whether the survival bonus of the mode asks for ammo left too; null when the mode awards no bonus */
        public ?bool    $bonusNeedsAmmo = null,
    ) {
    }

    public function withType(GameType $type): self {
        return $type === $this->type ? $this : new self($this->number, $type, $this->code, $this->bonusNeedsAmmo);
    }
}
