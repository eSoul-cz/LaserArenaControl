<?php

declare(strict_types=1);

namespace App\Tools\Console\Setup;

use App\Agent\AgentStatusReader;
use App\Agent\Commands\AgentCommandService;
use App\Agent\Commands\AgentCommandType;
use App\Agent\Commands\AgentReply;
use App\Agent\Commands\AgentReplyListener;
use App\Agent\Commands\AgentUnavailableException;
use App\Models\System;
use App\Modes\ConsoleStyleSet;
use App\Modes\SystemModes;
use App\Tools\Console\AgentConsoleGateway;
use App\Tools\Console\ConsoleGateway;
use App\Tools\Console\StyleSettingsFile;
use Closure;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The writes into a console: one at a time per system, and a load waits for the one without an answer. The command is
 * queued, the request returns, and the program's reply is taken by the request that brings it. The run is kept in
 * {@see SetupRunStore} and told to the pages ({@see SetupEvents}); a page also reads it ({@see self::last()}), which is
 * when an unanswered command runs out. The states and what every event does to them: `docs/automatic-modes.md`,
 * "One write at a time".
 */
final class ConsoleSetups implements AgentReplyListener
{
    /** A load that waited longer is dropped: it must never reach the console after the staff gave up on it */
    public const int MAX_WAIT_SECONDS = 60;

    /**
     * @param Closure(int): System|null $systems How a system is found by its id
     */
    public function __construct(
        private readonly SetupRunStore       $store,
        private readonly AgentCommandService $commands,
        private readonly AgentStatusReader   $status,
        private readonly SystemModes         $modes,
        private readonly FallbackBuilder     $fallbacks,
        private readonly ConsoleStyleSet     $styles,
        private readonly SetupEvents         $events,
        private readonly ClockInterface      $clock,
        private readonly LoggerInterface     $logger,
        private readonly ?SyncFinisher       $finisher = null,
        private readonly ?Closure            $systems = null,
    ) {
    }

    /**
     * A load of `$mode` on a console LAC set up.
     *
     * @param AgentCommandType $type `LOAD` or `LOAD_START`
     *
     * @return SetupRun|null Null: load it the way of today (everything of a console with the arena's own styles). A
     *                       `held` run too, and then the request calls {@see self::answered()} once the program
     *                       answered. Any other run is followed by the page: the console gets nothing from the caller.
     */
    public function load(System $system, ConsoleGateway $gateway, AgentCommandType $type, string $mode): ?SetupRun {
        if ( ! $this->modes->releaseStyles($system)) {
            return null;
        }
        $file = StyleSettingsFile::read($system, $mode);
        $kind = $type === AgentCommandType::LOAD_START ? SetupRun::LOAD_START : SetupRun::LOAD;
        $run = $this->newRun($kind, $mode, writes: $file !== null || str_starts_with($mode, 'LAC-'), setup: $file['setup'] ?? []);
        $agent = $gateway instanceof AgentConsoleGateway ? $gateway : null;
        $refused = match (true) {
            // Only the program writes settings; a working style holds whatever the last load left in it
            $run->writes && $agent === null => 'noProgram',
            $run->writes && $file === null  => 'noSettings',
            default                         => null,
        };

        return $this->change($system, function (SetupSlot $slot, array &$changed) use ($system, $run, $agent, $refused, $mode): ?SetupRun {
            $writing = $slot->writing();
            if ($refused !== null) {
                // Whatever waited is not what the staff asked for last
                $this->dropWaiting($system, $slot, 'replaced', $changed);
                $this->fail($system, $run, 'notWritten', $refused);
                // A write under way stays as it is: its reply is still to come
                if ( ! $writing) {
                    $slot->current = $run;
                }
            } elseif ($writing) {
                if ($agent === null) {
                    // Only the program's commands are queued: the other way of control loads as it did
                    return null;
                }
                $this->dropWaiting($system, $slot, 'replaced', $changed);
                $run->params = $agent->loadParams($mode);
                $slot->next = $run;
            } elseif ( ! $run->writes) {
                // The request itself sends it and waits; whatever comes meanwhile waits for it
                $run->held = true;
                $this->sent($run, AgentCommandType::from($run->kind)->timeoutSeconds());
                $slot->current = $run;
                return $run;
            } else {
                assert($agent !== null);
                $run->params = $agent->loadParams($mode);
                $this->send($system, $run);
                $slot->current = $run;
            }
            $changed[] = $run;
            return $run;
        });
    }

    /** The request of a `held` load got the program's answer, or gave up on it */
    public function answered(System $system, ?SetupRun $run): void {
        if ($run === null || ! $run->held) {
            return;
        }
        $this->change($system, static function (SetupSlot $slot) use ($run): void {
            if ($slot->current?->id === $run->id) {
                $slot->current = null;
            }
        });
    }

    /**
     * Send a `prepare` or a `sync`. Neither ever waits.
     *
     * @return SetupRun|null Null while another write is unanswered
     */
    public function start(System $system, SetupRun $run): ?SetupRun {
        return $this->change($system, function (SetupSlot $slot, array &$changed) use ($system, $run): ?SetupRun {
            if ($slot->writing()) {
                return null;
            }
            $this->send($system, $run);
            $slot->current = $run;
            $changed[] = $run;
            return $run;
        });
    }

    /**
     * The run of the system the page follows, after what ran out meanwhile; null when there is none.
     */
    public function last(System $system): ?SetupRun {
        return $this->change($system, static fn (SetupSlot $slot): ?SetupRun => $slot->visible());
    }

    /** Whether a write into the console is unanswered */
    public function writing(System $system): bool {
        return $this->change($system, static fn (SetupSlot $slot): bool => $slot->writing());
    }

    /**
     * The staff stop or cancel the game: the load that waits is dropped. Called before the stop is sent, and it drops
     * the load before anything runs out, so no reply and no passed time can send it any more. It never keeps the stop
     * from the console.
     *
     * @return bool Whether that was all there was to stop: the dropped load waited behind a `prepare` or a `sync`, not
     *              behind a load the console has
     */
    public function stop(System $system): bool {
        if ( ! $this->modes->releaseStyles($system)) {
            return false;
        }
        $all = false;
        try {
            $this->change(
                $system,
                static fn (): null => null,
                first: function (SetupSlot $slot, array &$changed) use ($system, &$all): void {
                    $all = $slot->next !== null && $slot->current?->isLoad() === false;
                    $this->dropWaiting($system, $slot, 'cancelled', $changed);
                },
            );
        } catch (Throwable $e) {
            $this->logger->error('The load waiting for the console was not dropped.', ['exception' => $e]);
        }

        return $all;
    }

    public function reply(int $systemId, AgentReply $reply): void {
        try {
            $system = $this->system($systemId);
            $this->change($system, function (SetupSlot $slot, array &$changed) use ($system, $reply): void {
                $current = $slot->current;
                if ($current === null || $current->commandId !== $reply->id || $current->state !== SetupRun::WRITING) {
                    return;
                }
                $this->finish($system, $current, $reply);
                $changed[] = $current;
            }, $reply->id);
        } catch (Throwable $e) {
            $this->logger->error('A reply of the console program was not taken.', ['exception' => $e]);
        }
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $setup
     */
    public function newRun(
        string $kind,
        string $title,
        bool   $writes = true,
        array  $params = [],
        array  $setup = [],
    ): SetupRun {
        return new SetupRun(
            'r-' . bin2hex(random_bytes(8)),
            $kind,
            $title,
            $this->clock->now()->getTimestamp(),
            $writes,
            $params,
            $setup,
        );
    }

    /**
     * @param list<SetupRun> $changed
     */
    private function dropWaiting(System $system, SetupSlot $slot, string $why, array &$changed): void {
        $next = $slot->next;
        if ($next === null) {
            return;
        }
        $this->fail($system, $next, $next->writes ? 'notWritten' : null, $why);
        $changed[] = $next;
        $slot->next = null;
    }

    /**
     * One change of the slot: what ran out first, then the change, then the load that waited, then the pages are told.
     *
     * @template T
     *
     * @param Closure(SetupSlot, list<SetupRun>&): T         $change
     * @param string|null                                    $replied Command whose reply the change takes: it has not run out
     * @param (Closure(SetupSlot, list<SetupRun>&): void)|null $first What must happen before anything runs out or is sent
     *
     * @return T
     */
    private function change(System $system, Closure $change, ?string $replied = null, ?Closure $first = null): mixed {
        $id = (int) $system->id;
        $changed = [];
        $result = $this->store->update($id, function (SetupSlot $slot) use ($system, $change, $replied, $first, &$changed): mixed {
            if ($first !== null) {
                $first($slot, $changed);
            }
            $current = $slot->current;
            if ($current !== null && $current->state === SetupRun::WRITING && $current->commandId !== $replied
                && $this->clock->now()->getTimestamp() > $current->deadline) {
                $this->finish($system, $current, null);
                $changed[] = $current;
            }
            $this->next($system, $slot, $changed);
            $result = $change($slot, $changed);
            $this->next($system, $slot, $changed);
            return $result;
        });
        /** @var list<SetupRun> $changed */
        foreach ($changed as $run) {
            if ($run->held) {
                continue;
            }
            $this->events->changed($id, $run);
            if ($run->kind === SetupRun::SYNC && ($run->state === SetupRun::DONE || $run->state === SetupRun::FAILED)) {
                $this->synced($system, $run);
            }
        }

        return $result;
    }

    /**
     * Send the load that waited, once the write it waited for ended.
     *
     * @param list<SetupRun> $changed
     */
    private function next(System $system, SetupSlot $slot, array &$changed): void {
        $next = $slot->next;
        if ($next === null || $slot->writing()) {
            return;
        }
        if ($this->clock->now()->getTimestamp() - $next->requestedAt > self::MAX_WAIT_SECONDS) {
            $this->fail($system, $next, $next->writes ? 'notWritten' : null, 'waited');
        } else {
            $this->send($system, $next);
        }
        $slot->current = $next;
        $slot->next = null;
        $changed[] = $next;
    }

    private function send(System $system, SetupRun $run): void {
        $status = $this->status->forSystem((int) $system->id);
        // Commands go to whoever drives the console, which may have changed since the run began to wait
        if ( ! $status->drivesConsole()) {
            $this->fail($system, $run, $run->writes ? 'notWritten' : null, 'noProgram');
            return;
        }
        // A program without the writer would load the style as it is, or skip a `prepare` without an answer
        if ($run->writes && ! in_array('profileWriter', $status->connection->capabilities ?? [], true)) {
            $this->fail($system, $run, 'notWritten', 'unsupported');
            return;
        }
        $type = AgentCommandType::from($run->kind);
        $timeout = $type->timeoutSeconds($run->writes);
        try {
            $run->commandId = $this->commands->post((int) $system->id, $type, $run->params, $timeout);
        } catch (AgentUnavailableException $e) {
            $this->fail($system, $run, $run->writes ? 'notWritten' : null, 'offline', $e->getMessage());
            return;
        }
        $this->sent($run, $timeout);
    }

    /** The console has the command now, and its time runs */
    private function sent(SetupRun $run, int $timeout): void {
        $run->state = SetupRun::WRITING;
        $run->deadline = $this->clock->now()->getTimestamp() + $timeout;
        $run->params = [];
    }

    /**
     * @param AgentReply|null $reply Null: none came in time
     */
    private function finish(System $system, SetupRun $run, ?AgentReply $reply): void {
        // A reply that does not say what became of the style counts as `unconfirmed`
        $settings = $run->writes ? $reply->settings ?? 'unconfirmed' : null;
        if ($reply !== null && $reply->ok && ( ! $run->writes || $settings === 'written')) {
            $run->state = SetupRun::DONE;
            $run->settings = $settings;
            return;
        }
        $this->fail(
            $system,
            $run,
            $settings,
            $reply->code ?? 'timeout',
            $reply?->failureText(),
            $reply !== null && $reply->ok && $run->isLoad() ? SetupMessages::loadedUnconfirmed() : null,
        );
    }

    private function fail(
        System  $system,
        SetupRun $run,
        ?string $settings,
        string  $code,
        ?string $detail = null,
        ?string $message = null,
    ): void {
        $run->state = SetupRun::FAILED;
        $run->settings = $settings;
        $run->message = $message ?? SetupMessages::failure($settings, $code);
        $run->detail = $detail;
        $run->params = [];
        // A load nobody tried has nothing to offer instead
        if ($run->isLoad() && $settings !== null && $run->setup !== [] && $code !== 'cancelled' && $code !== 'replaced') {
            $run->fallback = $this->fallbacks->build($system, $run->setup, $settings, $run->message);
        }
    }

    /** A confirmed `sync` is recorded, and the setting up goes on, whether a page still watches or not */
    private function synced(System $system, SetupRun $run): void {
        try {
            if ($run->state === SetupRun::DONE) {
                $this->styles->written($system);
            }
            $this->finisher?->finished($system, $run->state === SetupRun::DONE);
        } catch (Throwable $e) {
            $this->logger->error('The end of a sync of the console styles was not handled.', ['exception' => $e]);
        }
    }

    private function system(int $id): System {
        return $this->systems === null ? System::get($id) : ($this->systems)($id);
    }
}
