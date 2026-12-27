<?php

declare(strict_types=1);

namespace App\Gate\Hiding;

/** How long the gate's switch to hide results lasts, as the staff chose it. */
enum HidingMode: string
{
    /** Until the staff switch it off. */
    case OPEN = 'open';
    /** For the next games loaded, one of them or more. */
    case GAMES = 'games';
    case MINUTES = 'minutes';
}
