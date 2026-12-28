<?php

declare(strict_types=1);

namespace App\Services\LaserLiga;

use App\Groups\Domain\NameKey;
use App\Models\Auth\Player;

/** Which of the players LaserLiga finds are answered to a search that needs no sign-in */
final class PlayerSearchMatch
{
    /** Whether the searched text is in what a result shows (name, code), or is the player's whole e-mail */
    public static function matches(Player $player, string $search): bool {
        $search = trim($search);

        return str_contains($search, '@')
            ? strcasecmp($player->email ?? '', $search) === 0
            : mb_stripos($player->getCode(), $search) !== false
              || str_contains(NameKey::of($player->nickname), NameKey::of($search));
    }
}
