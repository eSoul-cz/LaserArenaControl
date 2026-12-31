<?php

declare(strict_types=1);

namespace App\Devices;

use DateTimeImmutable;

/**
 * One registered device. The token itself is never stored, only its hash (see {@see DeviceRegistry}).
 */
final readonly class Device
{
    public function __construct(
        public int                $id,
        public DeviceType         $type,
        public string             $name,
        public ?int               $systemId,
        public DateTimeImmutable  $createdAt,
        public ?DateTimeImmutable $rotatedAt = null,
        public ?DateTimeImmutable $revokedAt = null,
        public ?DateTimeImmutable $lastSeenAt = null,
        /** An agent's device: LAC drives the console through it; off, LAC drives it without the agent. */
        public bool               $consoleControl = false,
        /** An agent's device: the version of the program a person chose for it; null, it is offered no update. */
        public ?string            $updateVersion = null,
    ) {
    }

    public function isRevoked(): bool {
        return $this->revokedAt !== null;
    }
}
