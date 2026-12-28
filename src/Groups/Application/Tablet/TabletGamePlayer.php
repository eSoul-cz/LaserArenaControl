<?php

declare(strict_types=1);

namespace App\Groups\Application\Tablet;

use App\Groups\Application\View\GamePlayer;

/** A player of a game on the tablet */
final readonly class TabletGamePlayer
{
    public function __construct(
        public string $name,
        public int    $color,
        public ?int   $score,
        public ?int   $position,
    ) {
    }

    public static function of(GamePlayer $player): self {
        return new self($player->name, $player->color, $player->score, $player->position);
    }
}
