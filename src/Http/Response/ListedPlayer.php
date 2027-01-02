<?php

declare(strict_types=1);

namespace App\Http\Response;

use App\Models\Auth\Player;

/**
 * A registered player as the customers' Laser Liga page is given one: what it shows, and nothing else of the account
 * (no e-mail, no birthday) reaches it by itself.
 */
final readonly class ListedPlayer
{
    public function __construct(
        public string $nickname,
        public string $code,
        /** Skill */
        public int    $rank,
    ) {
    }

    public static function of(Player $player): self {
        return new self($player->nickname, $player->getCode(), $player->rank);
    }
}
