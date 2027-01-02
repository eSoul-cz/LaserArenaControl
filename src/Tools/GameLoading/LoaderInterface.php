<?php

declare(strict_types=1);

namespace App\Tools\GameLoading;

use App\Models\System;
use App\Tools\GameLoading\Setup\ConsoleSetup;

interface LoaderInterface
{
    public System $system {
        get;
        set;
    }

    /** What the load does with the mode on a console LAC set up; null: load it as the mode says. Set before every load. */
    public ?ConsoleSetup $setup {
        get;
        set;
    }

    /**
     * Prepare a game for loading
     *
     * @param  array<string, mixed>  $data
     *
     * @return array<string,string|numeric> Metadata
     */
    public function loadGame(array $data): array;

    public function loadMusic(int $musicId, string $musicFile, string $system, ?float $timeSinceStart = null): void;
}
