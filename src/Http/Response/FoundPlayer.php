<?php

declare(strict_types=1);

namespace App\Http\Response;

use App\Models\Auth\Player;
use DateTimeImmutable;

/**
 * A registered player as the player search answers. The search needs no sign-in, so this is all it says: every field
 * is named here and nothing of the account reaches it by itself.
 */
final readonly class FoundPlayer
{
    public function __construct(
        public string $nickname,
        public string $code,
        public int    $rank,
        /** The birthday mark of the new game pages; null when the account gives no birthday */
        public ?bool  $birthdayToday,
    ) {
    }

    public static function of(Player $player): self {
        return new self(
            $player->nickname,
            $player->getCode(),
            $player->rank,
            $player->birthday === null ? null : $player->birthday->format('m-d') === new DateTimeImmutable()->format('m-d'),
        );
    }
}
