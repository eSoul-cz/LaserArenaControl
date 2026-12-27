<?php

declare(strict_types=1);

namespace App\Gate\Hiding;

/** What the new game page shows of the gate's switch to hide results. */
final readonly class HidingStatus
{
    /**
     * @param bool            $hidden    Results are kept hidden
     * @param bool            $lingering The switch ended by itself, the game it covered is still on the gate
     * @param int|null        $until     Unix timestamp of the end of the minutes, at the latest the next 5:00
     * @param int             $remaining Games still to be loaded and hidden
     */
    private function __construct(
        public bool        $hidden,
        public bool        $lingering = false,
        public ?HidingMode $mode = null,
        public ?int        $until = null,
        public int         $remaining = 0,
    ) {
    }

    public static function off(): self {
        return new self(false);
    }

    public static function on(HidingState $state): self {
        return new self(true, false, $state->mode, $state->until, $state->remaining);
    }

    public static function lingering(HidingState $state): self {
        return new self(true, true, $state->mode, $state->until, 0);
    }
}
