<?php

declare(strict_types=1);

namespace App\Tools\GameLoading;

use App\Tools\GameLoading\Setup\ConsoleSetup;

/**
 * A game whose load file was written.
 */
final readonly class LoadedGame
{
    /**
     * @param array<string, string|numeric> $meta  Of the load file
     * @param ConsoleSetup|null             $setup On a console LAC set up
     */
    public function __construct(public array $meta, public ?ConsoleSetup $setup) {
    }
}
