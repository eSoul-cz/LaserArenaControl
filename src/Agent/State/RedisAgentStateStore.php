<?php

declare(strict_types=1);

namespace App\Agent\State;

use App\Agent\Update\ProgramUpdate;
use DateTimeImmutable;
use JsonException;
use Redis;

readonly class RedisAgentStateStore implements AgentStateStore
{
    /** The record outlives the connection so the UI can say when an agent was last seen. */
    private const int CONNECTION_TTL_SECONDS = 7 * 86400;
    private const int LOAD_TTL_SECONDS = 86400;
    /** A failed update is remembered this long after the program was last heard from. */
    private const int UPDATE_TTL_SECONDS = 30 * 86400;

    public function __construct(
        private Redis $redis,
        private string $prefix = 'lac:agent:',
    ) {
    }

    public function connection(int $deviceId): ?AgentConnection {
        $json = $this->redis->get($this->prefix . $deviceId . ':connection');
        if ( ! is_string($json)) {
            return null;
        }
        try {
            $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        return is_array($data) ? AgentConnection::fromArray($data) : null;
    }

    public function saveConnection(int $deviceId, AgentConnection $connection): void {
        $this->redis->setEx(
            $this->prefix . $deviceId . ':connection',
            self::CONNECTION_TTL_SECONDS,
            json_encode($connection->toArray(), JSON_THROW_ON_ERROR),
        );
    }

    public function recordLoad(int $systemId, DateTimeImmutable $at): void {
        $this->redis->setEx($this->prefix . 'load:' . $systemId, self::LOAD_TTL_SECONDS, (string) $at->getTimestamp());
    }

    public function lastLoadAt(int $systemId): ?DateTimeImmutable {
        $timestamp = $this->redis->get($this->prefix . 'load:' . $systemId);
        return is_numeric($timestamp) ? (new DateTimeImmutable())->setTimestamp((int) $timestamp) : null;
    }

    public function programUpdate(int $deviceId): ?ProgramUpdate {
        $json = $this->redis->get($this->prefix . $deviceId . ':update');
        if ( ! is_string($json)) {
            return null;
        }
        try {
            $data = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        return is_array($data) ? ProgramUpdate::fromArray($data) : null;
    }

    public function saveProgramUpdate(int $deviceId, ProgramUpdate $update): void {
        $this->redis->setEx(
            $this->prefix . $deviceId . ':update',
            self::UPDATE_TTL_SECONDS,
            json_encode($update->toArray(), JSON_THROW_ON_ERROR),
        );
    }

    public function forgetProgramUpdate(int $deviceId): void {
        $this->redis->del($this->prefix . $deviceId . ':update');
    }
}
