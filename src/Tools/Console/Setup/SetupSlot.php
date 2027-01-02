<?php

declare(strict_types=1);

namespace App\Tools\Console\Setup;

/**
 * The runs of one system: the command the console has, and the load that waits for it.
 */
final class SetupSlot
{
    public function __construct(public ?SetupRun $current = null, public ?SetupRun $next = null) {
    }

    /** Whether the console has a command without an answer */
    public function writing(): bool {
        return $this->current?->state === SetupRun::WRITING;
    }

    /** The run the page follows; a `held` load is answered by its own request */
    public function visible(): ?SetupRun {
        return $this->next ?? ($this->current?->held === true ? null : $this->current);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array {
        return ['current' => $this->current?->toArray(), 'next' => $this->next?->toArray()];
    }

    /**
     * @param array<string, mixed> $data Of {@see self::toArray()}
     */
    public static function fromArray(array $data): self {
        /** @var array{current: ?array<string, mixed>, next: ?array<string, mixed>} $data */
        return new self(
            $data['current'] === null ? null : SetupRun::fromArray($data['current']),
            $data['next'] === null ? null : SetupRun::fromArray($data['next']),
        );
    }
}
