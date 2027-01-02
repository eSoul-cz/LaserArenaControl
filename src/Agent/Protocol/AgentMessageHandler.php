<?php

declare(strict_types=1);

namespace App\Agent\Protocol;

use App\Agent\AgentSystems;
use App\Agent\Commands\AgentCommand;
use App\Agent\Commands\AgentCommandQueue;
use App\Agent\Commands\AgentCommandType;
use App\Agent\Commands\AgentReply;
use App\Agent\Commands\AgentReplyListener;
use App\Agent\Live\LiveEvent;
use App\Agent\Live\LiveEventIntake;
use App\Agent\State\AgentConnection;
use App\Agent\State\AgentStateStore;
use App\Agent\Update\ProgramUpdates;
use App\Core\Telemetry\Telemetry;
use App\Devices\Device;
use App\Groups\Application\GameLinks;
use App\Http\Controllers\Api\AgentEndpoint;
use App\Packs\PackIntake;
use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;
use Throwable;

/**
 * LAC's side of the agent protocol (`docs/protocol.md` of lac-agent, version 0): the messages an agent sends and what
 * LAC answers. It knows nothing of the transport; {@see AgentEndpoint} carries the messages
 * over HTTPS. The handler holds no state of its own (the state is in the {@see AgentStateStore}), so it is safe in a
 * long-running worker.
 *
 * Messages that carry personal data (`liveEvent` rankings) are never written to a log here.
 */
readonly class AgentMessageHandler
{
    public const int PROTOCOL_VERSION = 0;
    /** The format of the answer to the agent's self-test. */
    private const int CHECK_FORMAT = 1;

    private const array PROGRAM_CONTROL = ['listening', 'driving', 'givenBack'];
    private const array PROGRAM_OLD = ['none', 'running', 'kept'];
    private const array PROGRAM_MODES = ['variations', 'linked'];
    /** An agent that was not heard from for this many heartbeats is considered offline. */
    public const int OFFLINE_AFTER_HEARTBEATS = 2;
    public const int MAX_LINE_BYTES = 1048576;
    /** The lock of a device's body is released by then even when the worker dies holding it. */
    public const float LOCK_TTL_SECONDS = 30.0;

    /** The lock of a device's records is this prefix and its id. */
    public const string LOCK_PREFIX = 'agent-messages-';

    private const int MAX_TEXT = 200;
    /** What an agent says of the console's bus; one that does not listen to it says nothing. */
    private const array BUS_STATES = ['up', 'down'];
    private const array CONSOLE_STATES = ['STANDBY', 'ARMED', 'PLAYING', 'DOWNLOAD', 'UNKNOWN'];
    private const array PHASES = ['idle', 'setup', 'entry', 'playing', 'over', 'results'];
    private const array RESULT_STATUSES = ['queued', 'uploaded', 'retry', 'rejected'];

    public function __construct(
        private AgentStateStore $store,
        private AgentSystems    $systems,
        private ClockInterface  $clock,
        private LockFactory     $locks,
        private AgentCommandQueue $commands,
        private LiveEventIntake $live,
        private int             $heartbeatSeconds = 15,
        private ?PackIntake     $packs = null,
        private ?GameLinks      $groups = null,
        private ?LoggerInterface $logger = null,
        private ?ProgramUpdates $programs = null,
        private ?AgentReplyListener $replies = null,
    ) {
    }

    /**
     * Whether the device has said `hello` lately.
     */
    public function hasSession(Device $device): bool {
        return $device->systemId !== null && $this->store->connection($device->id) !== null;
    }

    /**
     * The current session of the device (`welcome.session`), or null before its `hello`.
     */
    public function session(Device $device): ?string {
        return $device->systemId === null ? null : $this->store->connection($device->id)?->session;
    }

    /**
     * A request of a program whose session a program of another run has taken over with the same token: two programs
     * are running. The current one keeps the session, and the older one's messages are not taken, so its state and hits
     * do not mix with the current game; staff are told. Once the current one falls silent, the older one is asked to say
     * hello again and takes over.
     *
     * @param string $run The run the request names, empty from a program that names none
     * @param string $body The request's lines; a `hello` among them opens its own session
     * @return list<array<string, mixed>>|null What to answer it, null when the request is not of another program
     */
    public function fromOtherProgram(Device $device, string $run, string $body): ?array {
        $lock = $this->locks->createLock(self::LOCK_PREFIX . $device->id, self::LOCK_TTL_SECONDS);
        $lock->acquire(true);
        try {
            return $this->otherProgram($device, $run, $body);
        } finally {
            $lock->release();
        }
    }

    /**
     * {@see fromOtherProgram()}, for a caller that holds the device's lock.
     *
     * @return list<array<string, mixed>>|null
     */
    private function otherProgram(Device $device, string $run, string $body): ?array {
        if ($run === '') {
            return null;
        }
        $first = json_decode(explode("\n", ltrim($body), 2)[0], true);
        if (is_array($first) && ($first['type'] ?? null) === 'hello') {
            return null;
        }

        $connection = $this->store->connection($device->id);
        if ($connection === null || $connection->run === '' || $connection->run === $run) {
            return null;
        }
        $now = $this->clock->now();
        if ($now->getTimestamp() - $connection->lastSeenAt->getTimestamp()
            > self::OFFLINE_AFTER_HEARTBEATS * $this->heartbeatSeconds) {
            return [$this->error(AgentErrorCode::INVALID, 'Send hello first.')];
        }
        $this->store->saveConnection($device->id, $connection->withOther($run, $now));
        return [];
    }

    /**
     * An empty request (the agent's long poll) is a sign of life.
     */
    public function touch(Device $device): void {
        $lock = $this->locks->createLock(self::LOCK_PREFIX . $device->id, self::LOCK_TTL_SECONDS);
        $lock->acquire(true);
        try {
            $connection = $this->store->connection($device->id);
            if ($connection !== null) {
                $this->store->saveConnection($device->id, $connection->withSeen($this->clock->now()));
            }
        } finally {
            $lock->release();
        }
    }

    public function heartbeatSeconds(): int {
        return $this->heartbeatSeconds;
    }

    /**
     * What `GET /api/agent/v0/check` answers to the agent's self-test: whether the token and the system fit together and
     * whether the program that runs with the token is heard. It only reads: no session is opened or ended, no command
     * is taken and the connection is not marked as heard.
     *
     * @param string $system What the agent sends as `hello.system`
     * @return array{check: int, v: int, time: string, systemMatches: bool, connected: bool, drive: bool}
     */
    public function check(Device $device, string $system): array {
        $connection = $device->systemId === null ? null : $this->store->connection($device->id);
        $now = $this->clock->now();
        return [
            'check'         => self::CHECK_FORMAT,
            'v'             => self::PROTOCOL_VERSION,
            'time'          => $this->time($now),
            'systemMatches' => $this->isOwnSystem($device, $system),
            // As the UI's "online": a session of a token replaced since is of a program that can no longer call.
            'connected'     => $connection !== null
                && $connection->tokenRotatedAt === $device->rotatedAt?->getTimestamp()
                && $now->getTimestamp() - $connection->lastSeenAt->getTimestamp()
                <= self::OFFLINE_AFTER_HEARTBEATS * $this->heartbeatSeconds,
            // The switch in the settings: setup replaces the old LMXControl at once when it is on.
            'drive'         => $device->consoleControl,
        ];
    }

    /** Whether the name is the id or the name of the system the device was registered for. */
    private function isOwnSystem(Device $device, string $system): bool {
        $known = $device->systemId === null ? null : $this->systems->find($device->systemId);
        return $known !== null && in_array(mb_strtolower($system), array_map(mb_strtolower(...), $known->identifiers()), true);
    }

    /**
     * Handle every line of an NDJSON body in order.
     *
     * @return list<array<string, mixed>> The messages LAC sends back, in order
     */
    public function handleBody(Device $device, string $body): array {
        return $this->handleRequest($device, $body, '')->messages;
    }

    /**
     * {@see handleBody()} of a request that names its run: a body of another program is not handled, and the answer says
     * so, for the caller to give it nothing of the session.
     */
    public function handleRequest(Device $device, string $body, string $run): AgentAnswer {
        // One body of a device at a time: every message reads the connection record and writes it back, so two
        // bodies running on two workers would let an older snapshot overwrite a newer one.
        $lock = $this->locks->createLock(self::LOCK_PREFIX . $device->id, self::LOCK_TTL_SECONDS);
        $lock->acquire(true);
        try {
            // Checked under the same lock: a `hello` of a newer run must not come between the check and the write.
            $other = $this->otherProgram($device, $run, $body);
            return $other === null
                ? new AgentAnswer($this->handleLines($device, $body))
                : new AgentAnswer($other, ofOtherProgram: true);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function handleLines(Device $device, string $body): array {
        $answers = [];
        /** @var list<array<string, mixed>> $liveEvents */
        $liveEvents = [];
        foreach (preg_split('/\r?\n/', $body) ?: [] as $line) {
            if (trim($line) === '') {
                continue; // a blank line is a keep-alive
            }
            if (strlen($line) > self::MAX_LINE_BYTES) {
                $answers[] = $this->error(AgentErrorCode::INVALID, 'The message is too long.');
                continue;
            }
            try {
                $message = json_decode($line, true, LiveEvent::JSON_DEPTH, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $answers[] = $this->error(AgentErrorCode::INVALID, 'The message is not JSON.');
                continue;
            }
            if ( ! is_array($message) || array_is_list($message) || ! isset($message['type']) || ! is_string($message['type'])) {
                $answers[] = $this->error(AgentErrorCode::INVALID, 'The message has no type.');
                continue;
            }
            /** @var array<string, mixed> $message */
            if ($message['type'] === 'liveEvent') {
                $liveEvents[] = $message;
                continue;
            }
            if ($message['type'] === 'hello' && $liveEvents !== []) {
                // The events before a new `hello` belong to the run that sent them, not to the one it opens.
                array_push($answers, ...$this->handleLiveEvents($device, $liveEvents));
                $liveEvents = [];
            }
            array_push($answers, ...$this->handle($device, $message));
        }
        if ($liveEvents !== []) {
            array_push($answers, ...$this->handleLiveEvents($device, $liveEvents));
        }
        return $answers;
    }

    /**
     * @param array<string, mixed> $message
     * @return list<array<string, mixed>>
     */
    private function handle(Device $device, array $message): array {
        $type = $message['type'] ?? null;
        if ($type === 'hello') {
            return [$this->hello($device, $message)];
        }

        $connection = $device->systemId === null ? null : $this->store->connection($device->id);
        if ($connection === null) {
            return [$this->error(AgentErrorCode::INVALID, 'Send hello first.')];
        }
        $now = $this->clock->now();

        switch ($type) {
            case 'ping':
                $this->store->saveConnection($device->id, $connection->withSeen($now));
                return [['type' => 'pong', 'at' => $this->text($message['at'] ?? null) ?? $this->time($now)]];
            case 'state':
                $state = $this->state($message);
                $was = $connection->state;
                $wasArmed = ($was['console'] ?? null) === 'ARMED';
                if ($state['console'] === 'ARMED') {
                    // Since when the console has shown this game as armed; another number is another game
                    $same = $wasArmed && ( ! isset($was['game'], $state['game']) || $was['game'] === $state['game']);
                    $state['armedSince'] = $same ? $was['armedSince'] ?? $now->getTimestamp() : $now->getTimestamp();
                }
                $connection = $connection->withState($state, $now, $this->updateFailure($message['updateFailed'] ?? null));
                $this->store->saveConnection($device->id, $connection);
                $this->askToRelease($device, $connection);
                $this->programUpdates($device, fn (ProgramUpdates $programs) => $programs->observe($device, $connection));
                // Armed or counting down, and now standing by: the game was given up, and no file of the console says so.
                // The agent also stands by between cancelling the armed game and loading the next one, which LAC has sent
                // by then: only what was there when the console turned armed is given up.
                if ($wasArmed && $state['console'] === 'STANDBY') {
                    $this->groups?->cancelled((int) $device->systemId, (int) ($was['armedSince'] ?? 0));
                }
                $this->live->refreshRules($device->systemId, $connection->run, $this->text($message['game'] ?? null));
                return [];
            case 'result':
                $result = $this->result($message);
                $this->store->saveConnection(
                    $device->id,
                    $result === null ? $connection->withSeen($now) : $connection->withResult($result, $now),
                );
                return [];
            case 'reply':
                // The caller of the command waits for it, or nobody does and the listener takes it.
                $reply = AgentReply::fromMessage($message);
                if ($reply !== null) {
                    $this->commands->saveReply($reply);
                    $this->programUpdates($device, fn (ProgramUpdates $programs) => $programs->replied($device, $reply));
                    try {
                        $this->replies?->reply((int) $device->systemId, $reply);
                    } catch (Throwable $e) {
                        // The rest of the agent's batch must not be lost with it.
                        ($this->logger ?? Telemetry::logger(LOG_DIR, 'agent'))->error('Failed to take a reply.', ['exception' => $e]);
                    }
                }
                $this->store->saveConnection($device->id, $connection->withSeen($now));
                return [];
            case 'liveEvent':
                return $this->handleLiveEvents($device, [$message]);
            case 'packs':
                try {
                    $this->packs?->packs((int) $device->systemId, $message);
                } catch (Throwable $e) {
                    // The packs are extra: the rest of the agent's batch and its replies must not be lost with them.
                    ($this->logger ?? Telemetry::logger(LOG_DIR, 'agent'))->error('Failed to record the packs.', ['exception' => $e]);
                }
                $this->store->saveConnection($device->id, $connection->withSeen($now));
                return [];
            case 'error':
            case 'pong':
                // Counted as a sign of life.
                $this->store->saveConnection($device->id, $connection->withSeen($now));
                return [];
            default:
                // A message of an unknown type is skipped, so a newer agent does not break this LAC.
                return [];
        }
    }

    /**
     * The program's own update is extra: its failure must not lose the rest of the agent's batch.
     *
     * @param callable(ProgramUpdates): void $step
     */
    private function programUpdates(Device $device, callable $step): void {
        if ($this->programs === null) {
            return;
        }
        try {
            $step($this->programs);
        } catch (Throwable $e) {
            ($this->logger ?? Telemetry::logger(LOG_DIR, 'agent'))->error(
                'Failed to follow the update of the console program.',
                ['system' => $device->systemId, 'exception' => $e],
            );
        }
    }

    /**
     * The live events of one body go to the intake together: one read and one write of the game state.
     *
     * @param list<array<string, mixed>> $messages
     * @return list<array<string, mixed>>
     */
    private function handleLiveEvents(Device $device, array $messages): array {
        $connection = $device->systemId === null ? null : $this->store->connection($device->id);
        if ($device->systemId === null || $connection === null) {
            return [$this->error(AgentErrorCode::INVALID, 'Send hello first.')];
        }
        $events = [];
        foreach ($messages as $message) {
            $event = LiveEvent::fromMessage($message);
            if ($event !== null) {
                $events[] = $event;
            }
        }
        $this->live->accept($device->systemId, $connection->run, $events, $connection->clockOffset());
        $this->store->saveConnection($device->id, $connection->withSeen($this->clock->now()));
        return [];
    }

    /**
     * @param array<string, mixed> $message
     * @return array<string, mixed>
     */
    private function hello(Device $device, array $message): array {
        $version = $message['v'] ?? null;
        if ($version !== self::PROTOCOL_VERSION) {
            return $this->error(AgentErrorCode::UNSUPPORTED_VERSION, 'This LAC speaks protocol version 0.');
        }
        $system = $message['system'] ?? null;
        if ( ! is_string($system) || ! $this->isOwnSystem($device, $system)) {
            return $this->error(AgentErrorCode::INVALID, 'This token does not belong to that system.');
        }

        // A new session never gets the commands of the old one: a stale `start` must not be replayed, and a long poll
        // of the old session is woken and ends empty. LAC's own timeout of a command covers the one that was waiting.
        $old = $this->store->connection($device->id);
        if ($old !== null) {
            $this->commands->release($device->id, $old->session);
        }

        $now = $this->clock->now();
        $session = 's-' . bin2hex(random_bytes(6));
        $capabilities = [];
        foreach ((array) ($message['capabilities'] ?? []) as $capability) {
            if (is_string($capability) && count($capabilities) < 20) {
                $capabilities[] = mb_substr($capability, 0, 40);
            }
        }
        $run = $this->text($message['run'] ?? null) ?? '';
        // A program that says hello again keeps what it replaced before; a new run remembers the one it takes over from.
        $replaced = $old !== null && $old->run !== $run ? [$old->run, $old->machine] : [$old->replacedRun ?? '', $old->replacedMachine ?? ''];
        $this->store->saveConnection(
            $device->id,
            new AgentConnection(
                $session,
                $this->text($message['agent'] ?? null) ?? '',
                $this->text($message['machine'] ?? null) ?? '',
                $run,
                $this->text($message['console'] ?? null) ?? '',
                $capabilities,
                $now,
                $now,
                tokenRotatedAt: $device->rotatedAt?->getTimestamp(),
                updateFailed: $this->updateFailure($message['updateFailed'] ?? null),
                replacedRun: $replaced[0],
                replacedMachine: $replaced[1],
                otherSeenAt: $old !== null && $old->run === $run ? $old->otherSeenAt : null,
                otherMachine: $old !== null && $old->run === $run ? $old->otherMachine : '',
            ),
        );

        return [
            'type'             => 'welcome',
            'session'          => $session,
            'v'                => self::PROTOCOL_VERSION,
            'time'             => $this->time($now),
            'heartbeatSeconds' => $this->heartbeatSeconds,
            // Who drives: the program replaces the old LMXControl, or puts it back, to match the switch.
            'drive'            => $device->consoleControl,
        ];
    }

    /**
     * The switch says the old LMXControl and the program still drives: it refused to give the console back while it
     * was busy, its answer was lost, or it took over after LAC stopped waiting. It is asked again with every `state`
     * (at least each heartbeat) until it does; nobody waits for the answer.
     */
    private function askToRelease(Device $device, AgentConnection $connection): void {
        $program = $connection->state['program'] ?? null;
        if (
            $device->consoleControl
            || ($program['control'] ?? null) !== 'driving'
            || ($program['task']['running'] ?? false)
            || ! $connection->controlsConsoleProgram()
        ) {
            return;
        }
        $type = AgentCommandType::RELEASE_CONTROL;
        $this->commands->push($device->id, $connection->session, new AgentCommand('c-' . bin2hex(random_bytes(8)), $type), $type->timeoutSeconds());
    }

    /**
     * @param array<string, mixed> $message
     * @return array{at?: string, console: string, download?: string, phase?: string, game?: string, source?: string, consoleVersion?: string, bus?: string, queue?: array{pending?: int, rejected?: int}, program?: array{control: string, old: string, console?: string, modes: string, task?: array{name: string, running: bool, outcome?: string, message?: string, at?: string}}}
     */
    private function state(array $message): array {
        $console = is_string($message['console'] ?? null) ? $message['console'] : 'UNKNOWN';
        $state = ['console' => in_array($console, self::CONSOLE_STATES, true) ? $console : 'UNKNOWN'];
        if (($at = $this->text($message['at'] ?? null)) !== null) {
            $state['at'] = $at;
        }
        if (is_string($message['phase'] ?? null) && in_array($message['phase'], self::PHASES, true)) {
            $state['phase'] = $message['phase'];
        }
        if (in_array($message['bus'] ?? null, self::BUS_STATES, true)) {
            $state['bus'] = $message['bus'];
        }
        if (in_array($message['download'] ?? null, ['running', 'question'], true)) {
            $state['download'] = $message['download'];
        }
        foreach (['game', 'source', 'consoleVersion'] as $field) {
            if (($value = $this->text($message[$field] ?? null)) !== null) {
                $state[$field] = $value;
            }
        }
        if (($program = $this->program($message['program'] ?? null)) !== null) {
            $state['program'] = $program;
        }
        if (is_array($message['queue'] ?? null)) {
            $queue = [];
            foreach (['pending', 'rejected'] as $field) {
                if (is_int($message['queue'][$field] ?? null)) {
                    $queue[$field] = max(0, $message['queue'][$field]);
                }
            }
            $state['queue'] = $queue;
        }
        return $state;
    }

    /**
     * @return array{control: string, old: string, console?: string, modes: string, task?: array{name: string, running: bool, outcome?: string, message?: string, at?: string}}|null
     */
    private function program(mixed $value): ?array {
        if (
            ! is_array($value)
            || ! in_array($value['control'] ?? null, self::PROGRAM_CONTROL, true)
            || ! in_array($value['old'] ?? null, self::PROGRAM_OLD, true)
            || ! in_array($value['modes'] ?? null, self::PROGRAM_MODES, true)
        ) {
            return null;
        }
        $program = ['control' => $value['control'], 'old' => $value['old'], 'modes' => $value['modes']];
        if (in_array($value['console'] ?? null, ['running', 'stopped'], true)) {
            $program['console'] = $value['console'];
        }
        $task = $value['task'] ?? null;
        if (is_array($task) && ($name = $this->text($task['name'] ?? null)) !== null) {
            $program['task'] = ['name' => $name, 'running' => ($task['running'] ?? null) === true];
            foreach (['outcome', 'message', 'at'] as $field) {
                if (($text = $this->text($task[$field] ?? null)) !== null) {
                    $program['task'][$field] = $text;
                }
            }
        }
        return $program;
    }

    /**
     * @return array{version: string, reason?: string}|null
     */
    private function updateFailure(mixed $value): ?array {
        if ( ! is_array($value) || ($version = $this->text($value['version'] ?? null)) === null) {
            return null;
        }
        $failure = ['version' => $version];
        if (in_array($value['reason'] ?? null, ['unhealthy', 'restarts'], true)) {
            $failure['reason'] = $value['reason'];
        }
        return $failure;
    }

    /**
     * @param array<string, mixed> $message
     * @return array{at?: string, file: string, hash: string, status: string, error?: string}|null
     */
    private function result(array $message): ?array {
        $file = $this->text($message['file'] ?? null);
        $hash = $this->text($message['hash'] ?? null);
        $status = $message['status'] ?? null;
        if ($file === null || $hash === null || ! is_string($status) || ! in_array($status, self::RESULT_STATUSES, true)) {
            return null;
        }
        $result = ['file' => $file, 'hash' => $hash, 'status' => $status];
        if (($at = $this->text($message['at'] ?? null)) !== null) {
            $result['at'] = $at;
        }
        if (($error = $this->text($message['error'] ?? null)) !== null) {
            $result['error'] = $error;
        }
        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function error(AgentErrorCode $code, string $message): array {
        return ['type' => 'error', 'code' => $code->value, 'message' => $message];
    }

    private function text(mixed $value): ?string {
        if ( ! is_string($value) || $value === '') {
            return null;
        }
        return mb_substr($value, 0, self::MAX_TEXT);
    }

    private function time(DateTimeImmutable $time): string {
        return $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }
}
