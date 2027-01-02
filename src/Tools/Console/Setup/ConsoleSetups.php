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
 * The writes into a console that take longer than a request should: the command is queued, the request returns, and the
 * program's reply is taken by the request that brings it. The run is kept in {@see SetupRunStore} and told to the pages
 * ({@see SetupEvents}); a page also reads it ({@see self::last()}), which is when an unanswered command runs out.
 *
 * A system has one write at a time: a load waits while a `prepare` or a `sync` is unanswered, and neither starts while
 * another command is.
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
     * A load of `$mode`, when it cannot be done the way of today: it writes settings, or a write is under way. The
     * console is sent nothing by this call's caller then.
     *
     * @param AgentCommandType $type `LOAD` or `LOAD_START`
     *
     * @return SetupRun|null Null: load it the way of today (also everything of a console with the arena's own styles)
     */
    public function load(System $system, ConsoleGateway $gateway, AgentCommandType $type, string $mode): ?SetupRun {
        if ( ! $this->modes->releaseStyles($system)) {
            return null;
        }
        $file = StyleSettingsFile::read($system, $mode);
        $kind = $type === AgentCommandType::LOAD_START ? SetupRun::LOAD_START : SetupRun::LOAD;
        $run = $this->newRun($kind, $mode, writes: $file !== null || str_starts_with($mode, 'LAC-'), setup: $file['setup'] ?? []);
        $refused = match (true) {
            // Only the program writes settings; a working style holds whatever the last load left in it
            $run->writes && ! $gateway instanceof AgentConsoleGateway => 'noProgram',
            $run->writes && $file === null                           => 'noSettings',
            default                                                  => null,
        };
        if ($refused !== null) {
            $this->change($system, function (SetupSlot $slot, array &$changed) use ($system, $run, $refused): void {
                $this->fail($system, $run, 'notWritten', $refused);
                $slot->current = $run;
                $slot->next = null;
                $changed[] = $run;
            });
            return $run;
        }
        if ( ! $gateway instanceof AgentConsoleGateway || ( ! $run->writes && ! $this->waits($system))) {
            $this->forget($system);
            return null;
        }
        $run->params = $gateway->loadParams($mode);

        return $this->start($system, $run);
    }

    /**
     * Send the command, or keep it until the write under way ends.
     *
     * @return SetupRun|null Null when a `prepare` or a `sync` cannot start because another command is unanswered
     */
    public function start(System $system, SetupRun $run): ?SetupRun {
        return $this->change($system, function (SetupSlot $slot, array &$changed) use ($system, $run): ?SetupRun {
            $current = $slot->current;
            if ($current !== null && $current->state === SetupRun::WRITING) {
                if ( ! $run->isLoad()) {
                    return null;
                }
                if ( ! $current->isLoad()) {
                    $slot->next = $run;
                    $changed[] = $run;
                    return $run;
                }
            }
            $this->send($system, $run);
            $slot->current = $run;
            $slot->next = null;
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

    /**
     * Drop a load that still waits: the staff stopped or cancelled the game.
     */
    public function cancelWaiting(System $system): void {
        if ( ! $this->modes->releaseStyles($system)) {
            return;
        }
        $this->change($system, function (SetupSlot $slot, array &$changed) use ($system): void {
            if ($slot->next !== null) {
                $this->fail($system, $slot->next, $slot->next->writes ? 'notWritten' : null, 'cancelled');
                $changed[] = $slot->next;
                $slot->next = null;
            }
        });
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
     * @param list<string>         $remove
     */
    public function newRun(
        string $kind,
        string $title,
        bool   $writes = true,
        array  $params = [],
        array  $setup = [],
        array  $remove = [],
    ): SetupRun {
        return new SetupRun(
            'r-' . bin2hex(random_bytes(8)),
            $kind,
            $title,
            $this->clock->now()->getTimestamp(),
            $writes,
            $params,
            $setup,
            $remove,
        );
    }

    /** Whether a load must wait for a write under way */
    private function waits(System $system): bool {
        return $this->change($system, static fn (SetupSlot $slot): bool => $slot->current !== null
            && $slot->current->state === SetupRun::WRITING && ! $slot->current->isLoad());
    }

    /** A load of today's way takes the place of an earlier run: the page must not show what no longer holds */
    private function forget(System $system): void {
        $this->change($system, static function (SetupSlot $slot): void {
            if ($slot->next === null && ($slot->current?->state !== SetupRun::WRITING || $slot->current->isLoad())) {
                $slot->current = null;
            }
        });
    }

    /**
     * One change of the slot: what ran out first, then the change, then the load that waited, then the pages are told.
     *
     * @template T
     *
     * @param Closure(SetupSlot, list<SetupRun>&): T $change
     * @param string|null                            $replied Command whose reply the change takes: it has not run out
     *
     * @return T
     */
    private function change(System $system, Closure $change, ?string $replied = null): mixed {
        $id = (int) $system->id;
        $changed = [];
        $result = $this->store->update($id, function (SetupSlot $slot) use ($system, $change, $replied, &$changed): mixed {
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
        if ($next === null || $slot->current?->state === SetupRun::WRITING) {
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
        if ($run->isLoad() && $settings !== null && $run->setup !== []) {
            $run->fallback = $this->fallbacks->build($system, $run->setup, $settings, $run->message);
        }
    }

    /** What a `sync` wrote is recorded, and the setting up goes on, whether a page still watches or not */
    private function synced(System $system, SetupRun $run): void {
        try {
            if ($run->state === SetupRun::DONE) {
                $this->styles->written($system, $run->remove);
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
