<?php

declare(strict_types=1);

namespace App\Modes;

use Lsr\LgDomain\Mode\SettingDifference;

/**
 * The plain style offered instead of a game that could not be written into the console.
 */
final readonly class Fallback
{
    /**
     * @param ?string                 $preset      Of the style offered; another than asked when that one is not on the console
     * @param list<SettingDifference> $differences expected = wanted, observed = what the style plays
     */
    public function __construct(public string $title, public ?string $preset, public array $differences) {
    }
}
