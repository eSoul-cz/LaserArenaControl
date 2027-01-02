<?php

declare(strict_types=1);

namespace App\Agent\State;

use App\Agent\AgentStatus;
use DateTimeImmutable;

/**
 * What LAC knows about the agent of one device: who it is (from `hello`), what the console does (the last `state`),
 * the update the program rolled back and what became of the last result file. Kept short-lived in Redis, shared by every RoadRunner worker.
 *
 * @phpstan-type ProgramTask array{name: string, running: bool, outcome?: string, message?: string, at?: string}
 * @phpstan-type ProgramState array{control: string, old: string, console?: string, modes: string, task?: ProgramTask}
 * @phpstan-type ConsoleState array{
 *     at?: string, console: string, download?: string, phase?: string, game?: string, source?: string, consoleVersion?: string,
 *     bus?: string, queue?: array{pending?: int, rejected?: int}, program?: ProgramState, armedSince?: int
 * }
 * @phpstan-type ResultState array{at?: string, file: string, hash: string, status: string, error?: string}
 * @phpstan-type UpdateFailure array{version: string, reason?: string}
 */
final readonly class AgentConnection
{
    /**
     * @param list<string> $capabilities
     * @param ConsoleState|null $state The last `state` message, as the agent sent it; `armedSince` is LAC's own
     * @param ResultState|null $lastResult The last `result` message
     * @param int|null $tokenRotatedAt When the token the session was opened with replaced an earlier one (Unix time);
     *                                 null for a device's first token
     * @param UpdateFailure|null $updateFailed The version the program rolled back and does not install again
     * @param string $replacedRun The run whose session this one took over, with the computer it ran on
     * @param DateTimeImmutable|null $otherSeenAt When a program of another run last called with the same token
     */
    public function __construct(
        public string            $session,
        public string            $agent,
        public string            $machine,
        public string            $run,
        public string            $console,
        public array             $capabilities,
        public DateTimeImmutable $connectedAt,
        public DateTimeImmutable $lastSeenAt,
        public ?array            $state = null,
        public ?DateTimeImmutable $stateAt = null,
        public ?array            $lastResult = null,
        public ?int              $tokenRotatedAt = null,
        public ?array            $updateFailed = null,
        public string            $replacedRun = '',
        public string            $replacedMachine = '',
        public ?DateTimeImmutable $otherSeenAt = null,
        public string            $otherMachine = '',
    ) {
    }

    /**
     * How many seconds the clock of the console PC is behind LAC's (ahead: negative), as its last `state` showed it;
     * 0 within {@see AgentStatus::CLOCK_TOLERANCE_SECONDS} and when nothing tells. The console's times (the starts and
     * ends of games, their events) are by that clock.
     */
    public function clockOffset(): int {
        $sent = $this->state['at'] ?? null;
        $sentAt = is_string($sent) ? strtotime($sent) : false;
        if ($this->stateAt === null || $sentAt === false) {
            return 0;
        }
        $offset = $this->stateAt->getTimestamp() - $sentAt;
        return abs($offset) > AgentStatus::CLOCK_TOLERANCE_SECONDS ? $offset : 0;
    }

    public function withSeen(DateTimeImmutable $at): self {
        return self::fromArray(['lastSeenAt' => $at->format(DATE_ATOM)] + $this->toArray());
    }

    /**
     * @param ConsoleState $state
     * @param UpdateFailure|null $updateFailed Null keeps what is known
     */
    public function withState(array $state, DateTimeImmutable $at, ?array $updateFailed = null): self {
        $stamp = $at->format(DATE_ATOM);
        return self::fromArray(
            ['state' => $state, 'stateAt' => $stamp, 'lastSeenAt' => $stamp, 'updateFailed' => $updateFailed ?? $this->updateFailed]
            + $this->toArray(),
        );
    }

    /**
     * @param ResultState $result
     */
    public function withResult(array $result, DateTimeImmutable $at): self {
        return self::fromArray(['lastResult' => $result, 'lastSeenAt' => $at->format(DATE_ATOM)] + $this->toArray());
    }

    /**
     * Another program of the same token still calls ({@see AgentMessageHandler::fromOtherProgram()}).
     */
    public function withOther(string $run, DateTimeImmutable $at): self {
        return self::fromArray([
            'otherSeenAt'  => $at->format(DATE_ATOM),
            'otherMachine' => $run === $this->replacedRun ? $this->replacedMachine : '',
        ] + $this->toArray());
    }

    /**
     * The version the program last said it runs (`hello.agent`: `lac-agent <version> <os>/<arch> ...`), or null.
     */
    public function programVersion(): ?string {
        return preg_match('~^lac-agent (\S+)~', $this->agent, $matches) === 1 ? $matches[1] : null;
    }

    /**
     * The program as people know it, "LMXControl 1.2.3"; what it said of itself when that has no version.
     */
    public function programName(): ?string {
        $version = $this->programVersion();
        if ($version !== null) {
            return 'LMXControl ' . $version;
        }
        return $this->agent === '' ? null : $this->agent;
    }

    /** Whether the program can be told to take over, stop and start the console (`hello.capabilities`). */
    public function controlsConsoleProgram(): bool {
        return in_array('program', $this->capabilities, true);
    }

    /**
     * The architecture of the program's Windows build, or null when it did not say one.
     */
    public function programArchitecture(): ?string {
        return preg_match('~ windows/(386|amd64)\b~', $this->agent, $matches) === 1 ? $matches[1] : null;
    }

    /**
     * Whether the program can replace itself with the release of this LAC: a released Windows build that is already
     * LMXControl (capability `program`). A development build never does, and neither does a program of before that name:
     * it refuses the new file and would download it again and again; it is installed anew on the console PC.
     */
    public function updatesItself(): bool {
        return $this->controlsConsoleProgram()
               && $this->programArchitecture() !== null
               && ! in_array($this->programVersion(), [null, 'dev'], true);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array {
        return [
            'session'        => $this->session,
            'agent'          => $this->agent,
            'machine'        => $this->machine,
            'run'            => $this->run,
            'console'        => $this->console,
            'capabilities'   => $this->capabilities,
            'connectedAt'    => $this->connectedAt->format(DATE_ATOM),
            'lastSeenAt'     => $this->lastSeenAt->format(DATE_ATOM),
            'state'          => $this->state,
            'stateAt'        => $this->stateAt?->format(DATE_ATOM),
            'lastResult'     => $this->lastResult,
            'tokenRotatedAt' => $this->tokenRotatedAt,
            'updateFailed'   => $this->updateFailed,
            'replacedRun'    => $this->replacedRun,
            'replacedMachine' => $this->replacedMachine,
            'otherSeenAt'    => $this->otherSeenAt?->format(DATE_ATOM),
            'otherMachine'   => $this->otherMachine,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self {
        /** @var list<string> $capabilities */
        $capabilities = array_values(array_filter((array) ($data['capabilities'] ?? []), is_string(...)));
        /** @var ConsoleState|null $state */
        $state = isset($data['state']) && is_array($data['state']) ? $data['state'] : null;
        /** @var ResultState|null $result */
        $result = isset($data['lastResult']) && is_array($data['lastResult']) ? $data['lastResult'] : null;

        /** @var UpdateFailure|null $updateFailed */
        $updateFailed = isset($data['updateFailed']) && is_array($data['updateFailed']) ? $data['updateFailed'] : null;

        return new self(
            (string) ($data['session'] ?? ''),
            (string) ($data['agent'] ?? ''),
            (string) ($data['machine'] ?? ''),
            (string) ($data['run'] ?? ''),
            (string) ($data['console'] ?? ''),
            $capabilities,
            new DateTimeImmutable((string) ($data['connectedAt'] ?? 'now')),
            new DateTimeImmutable((string) ($data['lastSeenAt'] ?? 'now')),
            $state,
            isset($data['stateAt']) ? new DateTimeImmutable((string) $data['stateAt']) : null,
            $result,
            isset($data['tokenRotatedAt']) ? (int) $data['tokenRotatedAt'] : null,
            $updateFailed,
            (string) ($data['replacedRun'] ?? ''),
            (string) ($data['replacedMachine'] ?? ''),
            isset($data['otherSeenAt']) ? new DateTimeImmutable((string) $data['otherSeenAt']) : null,
            (string) ($data['otherMachine'] ?? ''),
        );
    }
}
