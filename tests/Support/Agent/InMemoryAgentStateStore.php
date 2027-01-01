<?php

declare(strict_types=1);

namespace Tests\Support\Agent;

use App\Agent\State\AgentConnection;
use App\Agent\State\AgentStateStore;
use DateTimeImmutable;

final class InMemoryAgentStateStore implements AgentStateStore
{
    /** @var array<int, AgentConnection> */
    public array $connections = [];
    /** @var array<int, DateTimeImmutable> */
    public array $loads = [];

    public function connection(int $deviceId): ?AgentConnection {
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
}
