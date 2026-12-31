<?php

declare(strict_types=1);

namespace App\Agent\State;

use DateTimeImmutable;

/**
 * What LAC knows about the agent of one device: who it is (from `hello`), what the console does (the last `state`),
 * the update the program rolled back and what became of the last result file. Kept short-lived in Redis, shared by every RoadRunner worker.
 *
 * @phpstan-type ConsoleState array{
 *     at?: string, console: string, download?: string, phase?: string, game?: string, source?: string, consoleVersion?: string,
 *     bus?: string, queue?: array{pending?: int, rejected?: int}, armedSince?: int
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
    ) {
    }

    public function withSeen(DateTimeImmutable $at): self {
        return new self(
            $this->session,
            $this->agent,
            $this->machine,
            $this->run,
            $this->console,
            $this->capabilities,
            $this->connectedAt,
            $at,
            $this->state,
            $this->stateAt,
            $this->lastResult,
            $this->tokenRotatedAt,
            $this->updateFailed,
        );
    }

    /**
     * @param ConsoleState $state
     * @param UpdateFailure|null $updateFailed Null keeps what is known
     */
    public function withState(array $state, DateTimeImmutable $at, ?array $updateFailed = null): self {
        return new self(
            $this->session,
            $this->agent,
            $this->machine,
            $this->run,
            $this->console,
            $this->capabilities,
            $this->connectedAt,
            $at,
            $state,
            $at,
            $this->lastResult,
            $this->tokenRotatedAt,
            $updateFailed ?? $this->updateFailed,
        );
    }

    /**
     * @param ResultState $result
     */
    public function withResult(array $result, DateTimeImmutable $at): self {
        return new self(
            $this->session,
            $this->agent,
            $this->machine,
            $this->run,
            $this->console,
            $this->capabilities,
            $this->connectedAt,
            $at,
            $this->state,
            $this->stateAt,
            $result,
            $this->tokenRotatedAt,
            $this->updateFailed,
        );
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
        );
    }
}
