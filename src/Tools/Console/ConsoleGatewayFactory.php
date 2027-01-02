<?php

declare(strict_types=1);

namespace App\Tools\Console;

use App\Agent\AgentStatus;
use App\Agent\AgentStatusReader;
use App\Agent\Commands\AgentCommandService;
use App\Models\System;

/**
 * Chooses how a system's console is driven, at every request. The TCP control app (`LMXController`) is the default;
 * the program on the console PC (`lac-agent`) drives it while it says it does, or while the system's switch in the
 * settings says so and it says nothing ({@see AgentStatus::drivesConsole()}). The program stays connected
 * either way.
 */
readonly class ConsoleGatewayFactory
{
    public function __construct(
        private AgentCommandService $commands,
        private AgentStatusReader   $status,
        private GameLoadFileReader  $loadFile,
    ) {
    }

    /**
     * @return ConsoleGateway|null Null when the system has neither the program to use nor a console IP
     */
    public function forSystem(System $system): ?ConsoleGateway {
        if ($system->id !== null && $this->status->forSystem($system->id)->drivesConsole()) {
            return new AgentConsoleGateway($system, $this->commands, $this->status, $this->loadFile);
        }
        if ($system->systemIp === '') {
            return null;
        }
        return new LmxTcpConsoleGateway($system->systemIp);
    }
}
