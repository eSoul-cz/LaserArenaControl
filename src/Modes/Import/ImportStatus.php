<?php

declare(strict_types=1);

namespace App\Modes\Import;

enum ImportStatus: string
{
    /** A mode or named mode of the release plays the style as it is */
    case Same = 'same';
    /** It plays it with changes for one game (length, mines, hit streak …) */
    case Variation = 'variation';
    /** Not recognised: no mode plays it as it is, or several do; a person decides */
    case None = 'none';
    /** A tournament style: LAC leaves it alone */
    case Tournament = 'tournament';
}
