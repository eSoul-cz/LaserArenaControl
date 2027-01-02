<?php

declare(strict_types=1);

namespace App\Tools\Console\Setup;

use Closure;

/**
 * The runs of every system, shared by all workers.
 */
interface SetupRunStore
{
    /**
     * Read, change and keep the slot of a system as one step: no other worker changes it meanwhile.
     *
     * @template T
     *
     * @param Closure(SetupSlot): T $change
     *
     * @return T
     */
    public function update(int $systemId, Closure $change): mixed;
}
