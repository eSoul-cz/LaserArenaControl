<?php

declare(strict_types=1);

namespace App\Agent\State;

use App\Agent\Update\ProgramUpdate;
use DateTimeImmutable;

/**
 * Where the workers share what the agents report, and what else tells about an agent. Nothing here is kept in worker
 * memory.
 */
interface AgentStateStore
{
    public function connection(int $deviceId): ?AgentConnection;

    public function saveConnection(int $deviceId, AgentConnection $connection): void;

    /**
     * A game was asked to be loaded on the system, however its console is driven.
     */
    public function recordLoad(int $systemId, DateTimeImmutable $at): void;

    /**
     * The last game asked to be loaded on the system in the last day.
     */
    public function lastLoadAt(int $systemId): ?DateTimeImmutable;

    /**
     * Where the program of a device stands on its way to LAC's version; null when it has nothing to do there.
     */
    public function programUpdate(int $deviceId): ?ProgramUpdate;

    public function saveProgramUpdate(int $deviceId, ProgramUpdate $update): void;

    public function forgetProgramUpdate(int $deviceId): void;
}
