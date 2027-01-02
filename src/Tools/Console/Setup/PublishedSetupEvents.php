<?php

declare(strict_types=1);

namespace App\Tools\Console\Setup;

use App\Services\EventService;

/**
 * The live event `console-setup` of the arena's pages: the run as {@see SetupRun::view()} gives it, and its system.
 */
final readonly class PublishedSetupEvents implements SetupEvents
{
    public const string TYPE = 'console-setup';

    public function __construct(private EventService $events) {
    }

    public function changed(int $systemId, SetupRun $run): void {
        $this->events->trigger(self::TYPE, ['system' => $systemId] + $run->view());
    }
}
