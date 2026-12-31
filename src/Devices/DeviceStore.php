<?php

declare(strict_types=1);

namespace App\Devices;

use DateTimeImmutable;

/**
 * Persistence of the device registry.
 */
interface DeviceStore
{
    public function insert(DeviceType $type, string $name, ?int $systemId, string $tokenHash, DateTimeImmutable $now): Device;

    public function find(int $id): ?Device;

    /**
     * The stored hash of the device's token.
     */
    public function findTokenHash(int $id): ?string;

    /**
     * The device of the type registered for the system that is not revoked, or null.
     */
    public function findActiveForSystem(DeviceType $type, int $systemId): ?Device;

    /**
     * @return list<Device> Ordered by id; revoked ones only when asked for.
     */
    public function all(?DeviceType $type = null, bool $includeRevoked = false): array;

    /**
     * A new token starts with the console control off ({@see Device::$consoleControl}); both change together or neither.
     */
    public function replaceTokenHash(int $id, string $tokenHash, DateTimeImmutable $now): void;

    public function revoke(int $id, DateTimeImmutable $now): void;

    public function setConsoleControl(int $id, bool $on): void;

    public function setUpdateVersion(int $id, ?string $version): void;

    public function touchLastSeen(int $id, DateTimeImmutable $now): void;
}
