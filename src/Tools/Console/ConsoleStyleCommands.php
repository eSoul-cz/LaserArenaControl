<?php

declare(strict_types=1);

namespace App\Tools\Console;

use App\Agent\AgentStatusReader;
use App\Agent\Commands\AgentCommandService;
use App\Agent\Commands\AgentCommandType;
use App\Agent\Commands\AgentReply;
use App\Agent\Commands\AgentUnavailableException;
use App\Agent\State\AgentConnection;
use App\Exceptions\ConnectionTimeoutException;
use App\Models\System;
use App\Modes\ConsoleExport;
use App\Modes\ConsoleStyleSet;
use App\Tools\Console\Setup\ConsoleSetups;
use App\Tools\Console\Setup\SetupRun;
use UnexpectedValueException;

/**
 * The commands of the console's setting up: read its styles, write them, stop and start it. Every one of them is refused
 * while a game is loaded, armed or running, where it would touch the console.
 */
final readonly class ConsoleStyleCommands
{
    /** The export of 100 styles is some 300 KiB unpacked */
    private const int MAX_EXPORT_BYTES = 5_000_000;

    public function __construct(
        private AgentCommandService $commands,
        private AgentStatusReader   $status,
        private ConsoleSetups       $setups,
    ) {
    }

    /**
     * @throws ConsoleUnsupportedException
     * @throws ConsoleReadException
     * @throws AgentUnavailableException
     * @throws ConnectionTimeoutException
     */
    public function read(System $system): ConsoleExport {
        $this->program($system, 'styles', drives: false);
        $reply = $this->commands->send((int) $system->id, AgentCommandType::STYLES);
        if ( ! $reply->ok || $reply->export === null) {
            throw new ConsoleReadException($reply->ok ? 'The reply holds no styles.' : $reply->failureText());
        }
        $packed = base64_decode($reply->export['data'], true);
        $json = $reply->export['encoding'] !== 'gzip' || $packed === false || $packed === ''
            ? false
            : @gzdecode($packed, self::MAX_EXPORT_BYTES);
        if ($json === false) {
            throw new ConsoleReadException('The styles of the reply cannot be unpacked.');
        }
        try {
            return ConsoleExport::fromJson($json);
        } catch (UnexpectedValueException $e) {
            throw new ConsoleReadException($e->getMessage(), previous: $e);
        }
    }

    /**
     * Returns at once: the run says what became of it, {@see ConsoleSetups::last()}. Once the program answers `written`,
     * what LAC wrote is recorded ({@see ConsoleStyleSet::written()}).
     *
     * @param list<array{title: string, settings: array<string, string>}> $styles
     * @param list<string>                                               $remove
     *
     * @throws ConsoleUnsupportedException
     * @throws ConsoleBusyException
     * @throws AgentUnavailableException
     */
    public function sync(System $system, array $styles, array $remove): SetupRun {
        $this->program($system, 'profileWriter');
        $this->idle($system);
        $run = $this->setups->start($system, $this->setups->newRun(
            SetupRun::SYNC,
            '',
            params: ['styles' => $styles, 'remove' => $remove],
            remove: $remove,
        ));

        return $run ?? throw new ConsoleBusyException('A write into the console is under way.');
    }

    /**
     * Whether the console program runs, as the program last said; null when that is not known. Styles are added and
     * deleted only once it is false.
     */
    public function running(System $system): ?bool {
        $status = $this->status->forSystem((int) $system->id);
        $program = $status->isOnline() ? $status->connection?->state['program'] ?? null : null;
        $console = is_array($program) ? $program['console'] : null;

        return $console === null ? null : $console === 'running';
    }

    /** The run of the system the page follows */
    public function last(System $system): ?SetupRun {
        return $this->setups->last($system);
    }

    /**
     * Only after a person confirmed it. The program answers at once that it has begun; its `state` says how it ended.
     *
     * @throws ConsoleUnsupportedException
     * @throws ConsoleBusyException
     * @throws AgentUnavailableException
     * @throws ConnectionTimeoutException
     */
    public function stop(System $system): AgentReply {
        $this->program($system);
        $this->idle($system);

        return $this->commands->send((int) $system->id, AgentCommandType::CONSOLE_STOP);
    }

    /**
     * @throws ConsoleUnsupportedException
     * @throws AgentUnavailableException
     * @throws ConnectionTimeoutException
     */
    public function start(System $system): AgentReply {
        $this->program($system);

        return $this->commands->send((int) $system->id, AgentCommandType::CONSOLE_START);
    }

    /**
     * @param string|null $capability The program must announce it
     * @param bool        $drives     The system's console must be driven by the program
     */
    private function program(System $system, ?string $capability = null, bool $drives = true): void {
        $status = $this->status->forSystem((int) $system->id);
        if ($status->device === null || ($drives && ! $status->device->consoleControl)) {
            throw new ConsoleUnsupportedException('The program on the console PC does not drive this console.');
        }
        if ( ! $status->isOnline() || ! $status->connection instanceof AgentConnection) {
            throw new AgentUnavailableException('The LaserMaxx PC agent of this system is offline.');
        }
        if ($capability !== null && ! in_array($capability, $status->connection->capabilities, true)) {
            throw new ConsoleUnsupportedException('The program on the console PC does not announce ' . $capability . '.');
        }
    }

    private function idle(System $system): void {
        $state = $this->status->freshConsoleState((int) $system->id);
        if (in_array($state, ['ARMED', 'PLAYING', 'DOWNLOAD', 'DOWNLOADING'], true)
            || $this->setups->last($system)?->state === SetupRun::WRITING) {
            throw new ConsoleBusyException('A game is loaded or running, or a write into the console is under way.');
        }
    }
}
