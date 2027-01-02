<?php

declare(strict_types=1);

namespace App\Agent\Update;

use App\Agent\AgentStatus;
use App\Agent\Commands\AgentCommand;
use App\Agent\Commands\AgentCommandQueue;
use App\Agent\Commands\AgentCommandType;
use App\Agent\Commands\AgentReply;
use App\Agent\Protocol\AgentMessageHandler;
use App\Agent\State\AgentConnection;
use App\Agent\State\AgentStateStore;
use App\Core\Telemetry\Telemetry;
use App\Devices\Device;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Brings the program on every console PC to the version that belongs to this LAC ({@see AgentReleases}), older or newer
 * than the one it runs. Nobody chooses a version.
 *
 * The program restarts to change its version, so it gets one only while its console stands by with no result waiting
 * and no game loaded from LAC lately; else LAC offers nothing and sends no `update` command. So that it does not happen
 * in the middle of an evening: as long as no game was played since the program started (or since LAC first saw it behind,
 * which is right after LAC's own update), {@see QUIET_SECONDS} of standing by are enough; after a game it takes
 * {@see EVENING_QUIET_SECONDS} without one.
 *
 * A failed update is not tried again by itself: not before LAC's version changes or a person asks ({@see retry()}).
 */
readonly class ProgramUpdates
{
    public const int QUIET_SECONDS = 180;
    public const int EVENING_QUIET_SECONDS = 7200;
    /** A game loaded from LAC may wait this long for its players; a console driven the old way does not show it. */
    public const int LOAD_HOLD_SECONDS = 900;
    /** Between two `update` commands, when the first one was put off or never answered */
    public const int ASK_AGAIN_SECONDS = 600;
    /** From the program taking the file to the new version saying hello */
    public const int SWITCH_SECONDS = 180;
    private const int COMMAND_SECONDS = 30;
    private const int MAX_UNANSWERED = 2;
    private const array GAME_STATES = ['ARMED', 'PLAYING', 'DOWNLOAD'];

    public function __construct(
        private AgentReleases     $releases,
        private AgentStateStore   $store,
        private AgentCommandQueue $commands,
        private LockFactory       $locks,
        private ClockInterface    $clock,
        private int               $heartbeatSeconds = 15,
        private ?LoggerInterface  $logger = null,
    ) {
    }

    /**
     * Look at a `state` of the program, and ask it to update when this is the moment. The caller holds the device's lock.
     */
    public function observe(Device $device, AgentConnection $connection): void {
        $target = $this->releases->version();
        $record = $this->store->programUpdate($device->id);
        if ($target === null || $connection->programVersion() === $target || ! $connection->updatesItself()) {
            if ($record !== null) {
                $this->store->forgetProgramUpdate($device->id);
            }
            return;
        }

        $now = $this->now();
        if ($record === null || $record->version !== $target) {
            $record = new ProgramUpdate($target, $connection->run, $now);
        } elseif ($record->run !== $connection->run) {
            $this->restarted($device, $record, $connection, $now);
        }
        if ($now - $record->seenAt > AgentMessageHandler::OFFLINE_AFTER_HEARTBEATS * $this->heartbeatSeconds) {
            $record->quietSince = null;
        }
        $record->seenAt = $now;

        if (in_array($connection->state['console'] ?? null, self::GAME_STATES, true)) {
            $record->busyAt = $now;
            // The program gives up a file it took when a game starts before it swapped the programs.
            $record->servedAt = null;
        }
        $record->quietSince = $this->standsBy($connection, $now) ? $record->quietSince ?? $now : null;

        if ($record->failure === null) {
            $this->judge($device, $record, $connection, $now);
        }
        if (
            $record->failure === null
            && $record->askId === null
            && $record->servedAt === null
            && ($record->askedAt === null || $now - $record->askedAt >= self::ASK_AGAIN_SECONDS)
            && $this->isGoodMoment($device, $record, $now)
            && $this->releases->file((string) $connection->programArchitecture()) !== null
        ) {
            $record->askId = bin2hex(random_bytes(8));
            $record->askedAt = $now;
            $this->commands->push(
                $device->id,
                $connection->session,
                new AgentCommand($record->askId, AgentCommandType::UPDATE),
                self::COMMAND_SECONDS,
            );
        }
        $this->store->saveProgramUpdate($device->id, $record);
    }

    /**
     * The program's answer to a command; only the one to our `update` matters here. The caller holds the device's lock.
     */
    public function replied(Device $device, AgentReply $reply): void {
        $record = $this->store->programUpdate($device->id);
        if ($record === null || $record->askId !== $reply->id) {
            return;
        }
        $record->askId = null;
        $record->unanswered = 0;
        // The messages are those of lac-agent (`docs/protocol.md`, "Console control").
        if ($reply->ok) {
            if ($reply->message === 'this version failed on this PC before') {
                $cause = $this->store->connection($device->id)?->updateFailed['reason'] ?? null;
                $this->failed($device, $record, ProgramUpdate::ROLLED_BACK, $cause);
            } elseif ($reply->message === 'a development build is not updated') {
                $this->failed($device, $record, ProgramUpdate::UNSUPPORTED, $reply->message);
            }
        } elseif ($reply->code === 'busy') {
            $record->servedAt = null;
        } elseif ($reply->code === 'unsupported' || $reply->code === 'invalid') {
            $this->failed($device, $record, ProgramUpdate::UNSUPPORTED, $reply->message);
        } else {
            $this->failed($device, $record, ProgramUpdate::ERROR, $reply->message ?? $reply->code);
        }
        $this->store->saveProgramUpdate($device->id, $record);
    }

    /**
     * For the program that asks for a version itself (on its start, every few hours, and on the command): what it may
     * take now, or null.
     */
    public function offer(Device $device): ?ProgramUpdate {
        return $this->locked($device, function () use ($device): ?ProgramUpdate {
            $record = $this->store->programUpdate($device->id);
            $connection = $this->store->connection($device->id);
            $now = $this->now();
            if (
                $record === null || $connection === null || $record->failure !== null
                || $record->version !== $this->releases->version() || $record->run !== $connection->run
                || ! $this->standsBy($connection, $now) || ! $this->isGoodMoment($device, $record, $now)
            ) {
                return null;
            }
            return $record;
        });
    }

    /**
     * The program takes the file: from now it should come back in the new version.
     */
    public function downloading(Device $device): void {
        $this->locked($device, function () use ($device): void {
            $record = $this->store->programUpdate($device->id);
            if ($record !== null && $record->failure === null) {
                $record->servedAt = $this->now();
                $this->store->saveProgramUpdate($device->id, $record);
            }
        });
    }

    /**
     * A person asks for another try after a failure. It still waits for the console to stand by.
     */
    public function retry(Device $device): void {
        $this->locked($device, function () use ($device): void {
            $record = $this->store->programUpdate($device->id);
            if ($record === null) {
                return;
            }
            $record->failure = $record->detail = $record->askId = $record->askedAt = $record->servedAt = null;
            $record->unanswered = 0;
            $record->retry = true;
            $this->store->saveProgramUpdate($device->id, $record);
        });
    }

    public function view(AgentStatus $status): ProgramUpdateView {
        $target = $this->releases->version();
        $connection = $status->connection;
        $running = $connection?->programVersion();
        $view = static fn (string $state, ?string $reason = null, ?string $detail = null): ProgramUpdateView =>
            new ProgramUpdateView($state, $target, $running, $reason, $detail);
        if ($target === null) {
            return $view(ProgramUpdateView::UNPINNED);
        }
        if ($status->device === null || $connection === null) {
            return $view(ProgramUpdateView::UNKNOWN);
        }
        if ($running === $target) {
            return $view(ProgramUpdateView::CURRENT);
        }
        if ( ! $connection->updatesItself()) {
            return $view(ProgramUpdateView::UNSUPPORTED);
        }

        $record = $this->store->programUpdate($status->device->id);
        if ($record?->version !== $target) {
            $record = null;
        }
        if ($record?->failure === ProgramUpdate::UNSUPPORTED) {
            return $view(ProgramUpdateView::UNSUPPORTED, detail: $record->detail);
        }
        if ($record?->failure !== null) {
            return $view(ProgramUpdateView::FAILED, $record->failure, $record->detail);
        }
        if (($connection->updateFailed['version'] ?? null) === $target && $record?->retry !== true) {
            return $view(ProgramUpdateView::FAILED, ProgramUpdate::ROLLED_BACK, $connection->updateFailed['reason'] ?? null);
        }
        if ($this->releases->file((string) $connection->programArchitecture()) === null) {
            return $view(ProgramUpdateView::MISSING);
        }
        if ( ! $status->isOnline()) {
            return $view(ProgramUpdateView::OFFLINE);
        }
        $now = $this->now();
        if ($record !== null && ($record->servedAt !== null || ($record->askId !== null && $now - $record->askedAt < 60))) {
            return $view(ProgramUpdateView::UPDATING);
        }

        $console = $connection->state['console'] ?? 'UNKNOWN';
        $load = $this->lastLoad($status->device);
        return $view(ProgramUpdateView::WAITING, match (true) {
            $status->conflict !== null                                             => ProgramUpdateView::WAIT_CONFLICT,
            in_array($console, self::GAME_STATES, true),
            $load !== null && $now - $load < self::LOAD_HOLD_SECONDS               => ProgramUpdateView::WAIT_GAME,
            $console !== 'STANDBY'                                                 => ProgramUpdateView::WAIT_CONSOLE,
            ($connection->state['queue']['pending'] ?? null) !== 0                 => ProgramUpdateView::WAIT_RESULTS,
            $record !== null && ! $record->retry
            && $now - $this->lastGame($record, $load) < self::EVENING_QUIET_SECONDS => ProgramUpdateView::WAIT_EVENING,
            default                                                                => ProgramUpdateView::WAIT_SOON,
        });
    }

    /**
     * The program has started again and still runs another version than this LAC's.
     */
    private function restarted(Device $device, ProgramUpdate $record, AgentConnection $connection, int $now): void {
        if ($record->failure === null && $record->servedAt !== null) {
            $rolledBack = ($connection->updateFailed['version'] ?? null) === $record->version;
            $this->failed(
                $device,
                $record,
                $rolledBack ? ProgramUpdate::ROLLED_BACK : ProgramUpdate::NOT_INSTALLED,
                $rolledBack ? $connection->updateFailed['reason'] ?? null : null,
            );
        }
        $record->run = $connection->run;
        $record->since = $now;
        $record->busyAt = $record->quietSince = $record->askId = $record->askedAt = null;
        $record->unanswered = 0;
    }

    /**
     * What else tells that the update did not work.
     */
    private function judge(Device $device, ProgramUpdate $record, AgentConnection $connection, int $now): void {
        if ( ! $record->retry && ($connection->updateFailed['version'] ?? null) === $record->version) {
            $this->failed($device, $record, ProgramUpdate::ROLLED_BACK, $connection->updateFailed['reason'] ?? null);
        } elseif ($record->servedAt !== null) {
            if ($now - $record->servedAt > self::SWITCH_SECONDS) {
                $this->failed($device, $record, ProgramUpdate::NOT_INSTALLED);
            }
        } elseif ($record->askId !== null && $now - $record->askedAt >= self::ASK_AGAIN_SECONDS) {
            // A command can get lost on the way; a program that does not know it never answers.
            $record->askId = null;
            if (++$record->unanswered >= self::MAX_UNANSWERED) {
                $this->failed($device, $record, ProgramUpdate::NO_ANSWER);
            }
        }
    }

    private function failed(Device $device, ProgramUpdate $record, string $failure, ?string $detail = null): void {
        $record->fail($failure, $detail);
        ($this->logger ?? Telemetry::logger(LOG_DIR, 'agent'))->warning(
            'The console program did not take the version of this LAC.',
            ['system' => $device->systemId, 'version' => $record->version, 'reason' => $failure, 'detail' => $detail],
        );
    }

    /**
     * Whether the console stands by with nothing waiting, as a `state` of a moment ago says, and only one program talks.
     */
    private function standsBy(AgentConnection $connection, int $now): bool {
        $fresh = AgentMessageHandler::OFFLINE_AFTER_HEARTBEATS * $this->heartbeatSeconds;
        return $connection->stateAt !== null && $now - $connection->stateAt->getTimestamp() <= $fresh
            && ($connection->state['console'] ?? null) === 'STANDBY'
            && ($connection->state['queue']['pending'] ?? null) === 0
            && ($connection->otherSeenAt === null || $now - $connection->otherSeenAt->getTimestamp() > 2 * $fresh);
    }

    private function isGoodMoment(Device $device, ProgramUpdate $record, int $now): bool {
        if ($record->quietSince === null || $now - $record->quietSince < ($record->retry ? 0 : self::QUIET_SECONDS)) {
            return false;
        }
        $load = $this->lastLoad($device);
        if ($load !== null && $now - $load < self::LOAD_HOLD_SECONDS) {
            return false;
        }
        return $record->retry || $now - $this->lastGame($record, $load) >= self::EVENING_QUIET_SECONDS;
    }

    /**
     * The last game since the record began: seen on the console, or loaded from LAC; 0 when there was none.
     */
    private function lastGame(ProgramUpdate $record, ?int $load): int {
        return max($record->busyAt ?? 0, $load !== null && $load >= $record->since ? $load : 0);
    }

    private function lastLoad(Device $device): ?int {
        return $device->systemId === null ? null : $this->store->lastLoadAt($device->systemId)?->getTimestamp();
    }

    private function now(): int {
        return $this->clock->now()->getTimestamp();
    }

    /**
     * @template T
     * @param callable(): T $change
     * @return T
     */
    private function locked(Device $device, callable $change): mixed {
        // The lock of the device's messages: both write the same records.
        $lock = $this->locks->createLock(AgentMessageHandler::LOCK_PREFIX . $device->id, AgentMessageHandler::LOCK_TTL_SECONDS);
        $lock->acquire(true);
        try {
            return $change();
        } finally {
            $lock->release();
        }
    }
}
