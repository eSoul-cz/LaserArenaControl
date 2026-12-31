<?php

declare(strict_types=1);

namespace App\Devices;

use Closure;
use Psr\Clock\ClockInterface;
use SensitiveParameter;

/**
 * The device registry of ADR-P18: every external device has its own API token, sent in `X-Device-Token`.
 *
 * A token is `<device id>.<43 characters of base64url>` (256 random bits). Only the SHA-256 of the secret part is
 * stored, so a database copy gives nobody access, and the secret needs no slow hash: it is random, not a password.
 * Rotating replaces the hash (the old token stops working at once), revoking keeps the row for the record.
 * The service holds no state, so it is safe in a long-running worker.
 */
readonly class DeviceRegistry
{
    /** The last-seen time is written at most this often per device, so a chatty agent does not write on every message. */
    public const int LAST_SEEN_RESOLUTION_SECONDS = 60;

    private const string TOKEN_PATTERN = '/^(\d{1,10})\.([A-Za-z0-9_-]{43})$/';

    public function __construct(
        private DeviceStore    $store,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Register a device. A system serves one active agent at a time: revoke or rotate the old one first.
     *
     * @throws DeviceRegistryException
     */
    public function register(DeviceType $type, string $name, ?int $systemId = null): IssuedToken {
        $name = trim($name);
        if ($name === '') {
            throw new DeviceRegistryException('A device needs a name.');
        }
        match ($type) {
            DeviceType::AGENT => $this->checkAgentRegistration($systemId),
        };

        $secret = $this->newSecret();
        $device = $this->store->insert($type, $name, $systemId, hash('sha256', $secret), $this->clock->now());

        return new IssuedToken($device, $device->id . '.' . $secret);
    }

    /**
     * @throws DeviceRegistryException
     */
    private function checkAgentRegistration(?int $systemId): void {
        if ($systemId === null) {
            throw new DeviceRegistryException('An agent serves one system: name the system.');
        }
        $existing = $this->store->findActiveForSystem(DeviceType::AGENT, $systemId);
        if ($existing !== null) {
            throw new DeviceRegistryException(
                sprintf('System %d already has the active agent "%s" (#%d).', $systemId, $existing->name, $existing->id),
            );
        }
    }

    /**
     * Issue a new token for the device; the old one stops working. An agent that drove the console stops doing so:
     * it has to be given the new token first, and a person switches the control back.
     *
     * @param (Closure(string): void)|null $deliver Gets the new token before it replaces the old one: when it fails,
     *                                              the old token stays
     *
     * @throws DeviceRegistryException
     */
    public function rotate(int $id, ?Closure $deliver = null): IssuedToken {
        $device = $this->store->find($id);
        if ($device === null || $device->isRevoked()) {
            throw new DeviceRegistryException(sprintf('Device #%d does not exist or is revoked.', $id));
        }
        $secret = $this->newSecret();
        if ($deliver !== null) {
            $deliver($id . '.' . $secret);
        }
        $now = $this->clock->now();
        $this->store->replaceTokenHash($id, hash('sha256', $secret), $now);
        $device = $this->store->find($id) ?? $device;

        return new IssuedToken($device, $id . '.' . $secret);
    }

    /**
     * @throws DeviceRegistryException
     */
    public function revoke(int $id): void {
        $device = $this->store->find($id);
        if ($device === null) {
            throw new DeviceRegistryException(sprintf('Device #%d does not exist.', $id));
        }
        if ( ! $device->isRevoked()) {
            $this->store->revoke($id, $this->clock->now());
        }
    }

    /**
     * The device a token belongs to, or null for a malformed, unknown, rotated-away or revoked token.
     */
    public function authenticate(#[SensitiveParameter] string $token): ?Device {
        if (preg_match(self::TOKEN_PATTERN, $token, $matches) !== 1) {
            return null;
        }
        $id = (int) $matches[1];
        $stored = $this->store->findTokenHash($id);
        $given = hash('sha256', $matches[2]);
        // Compare against something even for an unknown id, so the answer takes the same time.
        if ( ! hash_equals($stored ?? str_repeat('0', 64), $given) || $stored === null) {
            return null;
        }
        $device = $this->store->find($id);
        if ($device === null || $device->isRevoked()) {
            return null;
        }

        $now = $this->clock->now();
        if (
            $device->lastSeenAt === null
            || $now->getTimestamp() - $device->lastSeenAt->getTimestamp() >= self::LAST_SEEN_RESOLUTION_SECONDS
        ) {
            $this->store->touchLastSeen($id, $now);
        }

        return $device;
    }

    /**
     * Whether LAC drives the console of the system through its agent. Off for every newly registered agent; it holds
     * from the next request on.
     *
     * @throws DeviceRegistryException Switching on without a registered agent
     */
    public function setConsoleControl(int $systemId, bool $on): void {
        $agent = $this->agentForSystem($systemId);
        if ($agent === null) {
            if ($on) {
                throw new DeviceRegistryException(sprintf('System %d has no active agent.', $systemId));
            }
            return;
        }
        $this->store->setConsoleControl($agent->id, $on);
    }

    /**
     * The version of the program the system's console PC is to run; null offers it no update.
     *
     * @throws DeviceRegistryException Choosing a version without a registered agent
     */
    public function setUpdateVersion(int $systemId, ?string $version): void {
        $agent = $this->agentForSystem($systemId);
        if ($agent === null) {
            if ($version !== null) {
                throw new DeviceRegistryException(sprintf('System %d has no active agent.', $systemId));
            }
            return;
        }
        $this->store->setUpdateVersion($agent->id, $version);
    }

    public function agentForSystem(int $systemId): ?Device {
        return $this->store->findActiveForSystem(DeviceType::AGENT, $systemId);
    }

    /**
     * @return list<Device>
     */
    public function list(?DeviceType $type = null, bool $includeRevoked = false): array {
        return $this->store->all($type, $includeRevoked);
    }

    private function newSecret(): string {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }
}
