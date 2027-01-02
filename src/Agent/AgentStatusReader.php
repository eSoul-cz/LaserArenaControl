<?php

declare(strict_types=1);

namespace App\Agent;

use App\Agent\Protocol\AgentMessageHandler;
use App\Agent\State\AgentStateStore;
use App\Devices\Device;
use App\Devices\DeviceRegistry;
use Psr\Clock\ClockInterface;

readonly class AgentStatusReader
{
    public function __construct(
        private DeviceRegistry  $registry,
        private AgentStateStore $store,
        private ClockInterface  $clock,
        private int             $heartbeatSeconds = 15,
    ) {
    }

    public function forSystem(int $systemId): AgentStatus {
        $device = $this->registry->agentForSystem($systemId);
        if ($device === null) {
            return new AgentStatus(AgentStatus::NONE);
        }

        return $this->forDevice($device);
    }

    /**
     * The console state (`STANDBY`, `ARMED`, ...) the agent of the system reported with its last `state`, when that is
     * recent enough (within twice the heartbeat) and the agent is online; otherwise null. A download the agent reports
     * as running by itself is `DOWNLOADING`; `DOWNLOAD` is one that may wait for the operator's decision.
     */
    public function freshConsoleState(int $systemId): ?string {
        $status = $this->forSystem($systemId);
        $stateAt = $status->connection?->stateAt;
        $console = $status->connection?->state['console'] ?? null;
        if ( ! $status->isOnline() || $stateAt === null || $console === null) {
            return null;
        }
        $age = $this->clock->now()->getTimestamp() - $stateAt->getTimestamp();
        if ($age > AgentMessageHandler::OFFLINE_AFTER_HEARTBEATS * $this->heartbeatSeconds) {
            return null;
        }
        $running = $console === 'DOWNLOAD' && ($status->connection->state['download'] ?? null) === 'running';
        return $running ? 'DOWNLOADING' : $console;
    }

    /**
     * The state of this very device, also when it is not the system's active agent any more.
     */
    public function forDevice(Device $device): AgentStatus {
        $connection = $this->store->connection($device->id);
        $lastSeen = $connection?->lastSeenAt;
        // A session opened with a token that was replaced since belongs to a program that can no longer call.
        $online = $connection !== null
            && $connection->tokenRotatedAt === $device->rotatedAt?->getTimestamp()
            && $this->clock->now()->getTimestamp() - $connection->lastSeenAt->getTimestamp()
            <= AgentMessageHandler::OFFLINE_AFTER_HEARTBEATS * $this->heartbeatSeconds;

        // A second program calls at least every long poll and heartbeat; silent longer, it is gone.
        $other = $online && $connection->otherSeenAt !== null
            && $this->clock->now()->getTimestamp() - $connection->otherSeenAt->getTimestamp() <= 4 * $this->heartbeatSeconds;

        return new AgentStatus(
            $online ? AgentStatus::ONLINE : AgentStatus::OFFLINE,
            $device,
            $connection,
            $lastSeen ?? $device->lastSeenAt,
            $other ? ['machine' => $connection->machine, 'other' => $connection->otherMachine] : null,
        );
    }
}
