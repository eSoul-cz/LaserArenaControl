<?php

declare(strict_types=1);

namespace App\Modes\Import;

enum ImportStatus: string
{
    /** A mode or named mode of the release plays the style as it is */
    case Same = 'same';
    /** It plays it with changes for one game (length, mines, hit streak …) */
    case Variation = 'variation';
    /** It is that kind of game, with settings the release does not have */
    case Differs = 'differs';
    /** No mode of the release is that kind of game */
    case None = 'none';
    /** A tournament style: LAC leaves it alone */
    case Tournament = 'tournament';
}
