<?php

declare(strict_types=1);

namespace App\Modes;

use App\Models\System;

/**
 * How a system gets its game modes: whose styles its console holds and whether LAC sets up every game by itself
 * (docs/automatic-modes.md, "How a system loads").
 */
interface SystemModes
{
    /** The console was set up by LAC: it holds the release's styles, not the arena's own */
    public function releaseStyles(System $system): bool;

    /** Null = automatic can be used; else why not: `evo5`, `off`, `ownStyles`, `noProgram`, `noWriter`, `legacyTables` */
    public function automaticUnavailable(System $system): ?string;
}
