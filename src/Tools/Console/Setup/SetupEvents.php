<?php

declare(strict_types=1);

namespace App\Tools\Console\Setup;

/**
 * Tells the pages that a run changed.
 */
interface SetupEvents
{
    public function changed(int $systemId, SetupRun $run): void;
}
