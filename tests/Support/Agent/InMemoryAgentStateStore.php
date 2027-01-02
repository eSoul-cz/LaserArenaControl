<?php

declare(strict_types=1);

namespace Tests\Support\Agent;

use App\Agent\State\AgentConnection;
use App\Agent\State\AgentStateStore;
use App\Agent\Update\ProgramUpdate;
use DateTimeImmutable;
use RuntimeException;

final class InMemoryAgentStateStore implements AgentStateStore
{
    /** @var array<int, AgentConnection> */
    public array $connections = [];
    /** @var array<int, DateTimeImmutable> */
    public array $loads = [];
    /** @var array<int, array<string, mixed>> */
    public array $updates = [];
    /** The device whose state cannot be read */
    public ?int $failing = null;

    public function connection(int $deviceId): ?AgentConnection {
        if ($deviceId === $this->failing) {
            throw new RuntimeException('The state cannot be read.');
        }
        return $this->connections[$deviceId] ?? null;
    }

    public function saveConnection(int $deviceId, AgentConnection $connection): void {
        $this->connections[$deviceId] = $connection;
    }

    public function recordLoad(int $systemId, DateTimeImmutable $at): void {
        $this->loads[$systemId] = $at;
    }

    public function lastLoadAt(int $systemId): ?DateTimeImmutable {
        return $this->loads[$systemId] ?? null;
    }

    public function programUpdate(int $deviceId): ?ProgramUpdate {
        return isset($this->updates[$deviceId]) ? ProgramUpdate::fromArray($this->updates[$deviceId]) : null;
    }

    public function saveProgramUpdate(int $deviceId, ProgramUpdate $update): void {
        $this->updates[$deviceId] = $update->toArray();
    }

    public function forgetProgramUpdate(int $deviceId): void {
        unset($this->updates[$deviceId]);
    }
}
