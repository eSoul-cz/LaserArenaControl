<?php

declare(strict_types=1);

namespace App\Agent;

use App\Agent\State\AgentConnection;
use App\Devices\Device;
use DateTimeImmutable;

/**
 * The connection state of the agent of one system, as the UI shows it.
 */
final readonly class AgentStatus
{
    public const string NONE = 'none';
    public const string OFFLINE = 'offline';
    public const string ONLINE = 'online';

    /**
     * The clocks of LAC and of the console PC may seem to differ by this much: a message takes a moment, and both times
     * are read to whole seconds.
     */
    public const int CLOCK_TOLERANCE_SECONDS = 2;

    public function __construct(
        public string            $state,
        public ?Device           $device = null,
        public ?AgentConnection  $connection = null,
        public ?DateTimeImmutable $lastSeenAt = null,
    ) {
    }

    public function isOnline(): bool {
        return $this->state === self::ONLINE;
    }

    /**
     * Whether LAC drives the console of the system through this agent ({@see Device::$consoleControl}).
     */
    public function drivesConsole(): bool {
        return $this->device?->consoleControl === true;
    }

    /**
     * How many seconds the clock of the console PC is behind LAC's (ahead: negative), as its last `state` showed it;
     * null within the tolerance, and when the agent is not connected.
     */
    public function clockSkew(): ?int {
        $sent = $this->connection?->state['at'] ?? null;
        $received = $this->connection?->stateAt;
        if ( ! $this->isOnline() || $received === null || ! is_string($sent)) {
            return null;
        }
        $sentAt = strtotime($sent);
        if ($sentAt === false) {
            return null;
        }
        $skew = $received->getTimestamp() - $sentAt;
        return abs($skew) > self::CLOCK_TOLERANCE_SECONDS ? $skew : null;
    }

    /**
     * The version the program last said it runs (`hello.agent`: `lac-agent <version> <os>/<arch> ...`), or null.
     */
    public function programVersion(): ?string {
        return preg_match('~^lac-agent (\S+)~', $this->connection->agent ?? '', $matches) === 1 ? $matches[1] : null;
    }

    /**
     * The architecture of the program's build, or null when it did not say.
     */
    public function programArchitecture(): ?string {
        return preg_match('~ windows/(386|amd64)\b~', $this->connection->agent ?? '', $matches) === 1 ? $matches[1] : null;
    }

    /**
     * When the last result file was reported, in LAC's time zone.
     */
    public function lastResultAt(): ?DateTimeImmutable {
        $at = $this->connection?->lastResult['at'] ?? null;
        $timestamp = is_string($at) ? strtotime($at) : false;
        return $timestamp === false ? null : (new DateTimeImmutable())->setTimestamp($timestamp);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array {
        $console = $this->connection?->state;
        return [
            'state'          => $this->state,
            'device'         => $this->device === null ? null : ['id' => $this->device->id, 'name' => $this->device->name],
            'lastSeenAt'     => $this->lastSeenAt?->format(DATE_ATOM),
            'agent'          => $this->connection?->agent,
            'machine'        => $this->connection?->machine,
            'consoleBuild'   => $this->connection?->console,
            'console'        => $console['console'] ?? null,
            'phase'          => $console['phase'] ?? null,
            'game'           => $console['game'] ?? null,
            'queue'          => $console['queue'] ?? null,
            'lastResult'     => $this->connection?->lastResult,
            'control'        => $this->drivesConsole(),
            'clockSkew'      => $this->clockSkew(),
        ];
    }
}
