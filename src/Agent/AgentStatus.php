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

    public const string DRIVER_PROGRAM = 'program';
    public const string DRIVER_OLD = 'old';
    public const string DRIVER_NOBODY = 'nobody';

    public function __construct(
        public string            $state,
        public ?Device           $device = null,
        public ?AgentConnection  $connection = null,
        public ?DateTimeImmutable $lastSeenAt = null,
        /** @var array{machine: string, other: string}|null Set while a second program uses the same token */
        public ?array             $conflict = null,
    ) {
    }

    public function isOnline(): bool {
        return $this->state === self::ONLINE;
    }

    /**
     * Whether the switch in the settings says the program drives ({@see Device::$consoleControl}): what a person asked
     * for, which the program may still be on its way to.
     */
    public function switchedToProgram(): bool {
        return $this->device?->consoleControl === true;
    }

    /**
     * Whether LAC's commands for the console go to this program: what the program itself says while it is connected,
     * so that LAC and the program never disagree on the driver, and the switch while it does not say.
     */
    public function drivesConsole(): bool {
        $program = $this->program();
        if ($program === null) {
            return $this->switchedToProgram();
        }
        return $program['control'] === 'driving' && $program['old'] !== 'running';
    }

    /**
     * Who drives the console now, as far as LAC can tell: `program`, `old` (the old LMXControl on the console PC) or
     * `nobody`.
     */
    public function driver(): string {
        if ($this->drivesConsole()) {
            // A program that is away takes no command.
            return $this->isOnline() ? self::DRIVER_PROGRAM : self::DRIVER_NOBODY;
        }
        $program = $this->program();
        if ($program !== null) {
            return $program['old'] === 'running' ? self::DRIVER_OLD : self::DRIVER_NOBODY;
        }
        // Away: the program that drove when it was last heard from keeps the old one stopped.
        return ! $this->isOnline() && ($this->connection?->state['program']['control'] ?? null) === 'driving'
            ? self::DRIVER_NOBODY
            : self::DRIVER_OLD;
    }

    /**
     * Who drives the console and what the console program is doing, as the program last said; null from an older one
     * and while it is not connected.
     *
     * @return array{control: string, old: string, console?: string, modes: string, task?: array{name: string, running: bool, outcome?: string, message?: string, at?: string}}|null
     */
    public function program(): ?array {
        return $this->isOnline() ? ($this->connection?->state['program'] ?? null) : null;
    }

    /**
     * How many seconds the clock of the console PC is behind LAC's (ahead: negative), as its last `state` showed it;
     * null within the tolerance, and when the agent is not connected.
     */
    public function clockSkew(): ?int {
        if ( ! $this->isOnline()) {
            return null;
        }
        $skew = $this->connection?->clockOffset() ?? 0;
        return $skew === 0 ? null : $skew;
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
            'agent'          => $this->connection?->programName(),
            'machine'        => $this->connection?->machine,
            'consoleBuild'   => $this->connection?->console,
            'console'        => $console['console'] ?? null,
            'phase'          => $console['phase'] ?? null,
            'game'           => $console['game'] ?? null,
            'queue'          => $console['queue'] ?? null,
            'lastResult'     => $this->connection?->lastResult,
            'control'        => $this->drivesConsole(),
            'clockSkew'      => $this->clockSkew(),
            'program'        => $this->program(),
            'conflict'       => $this->conflict,
        ];
    }
}
