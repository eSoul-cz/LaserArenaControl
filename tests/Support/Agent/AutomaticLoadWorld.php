<?php

declare(strict_types=1);

namespace Tests\Support\Agent;

use App\Agent\AgentStatusReader;
use App\Agent\Commands\AgentCommand;
use App\Agent\Commands\AgentCommandType;
use App\Agent\Commands\AgentReply;
use App\Agent\Commands\RedisAgentCommandQueue;
use App\Core\App;
use App\Devices\DeviceRegistry;
use App\Devices\DeviceType;
use App\Devices\IssuedToken;
use App\Game\Application\UnifiedGamesSwitch;
use App\Http\Controllers\Api\AgentEndpoint;
use App\Http\Controllers\Api\GameLoading;
use App\Http\Controllers\GameControl;
use App\Models\System;
use App\Modes\ConsoleStyleSet;
use App\Modes\ConsoleStyleStore;
use App\Modes\DeviceSystemModes;
use App\Modes\ModeEditor;
use App\Modes\StylePlan;
use App\Services\EventService;
use App\Services\Mercure\MercureHub;
use App\Tools\Console\ConsoleStyleCommands;
use App\Tools\Console\Setup\ConsoleSetups;
use App\Tools\Console\Setup\PublishedSetupEvents;
use App\Tools\Console\Setup\SetupRun;
use Closure;
use Lsr\Caching\Cache;
use Lsr\Db\DB;
use Lsr\Orm\ModelRepository;
use Psr\Clock\ClockInterface;
use Redis;
use RuntimeException;
use Spiral\RoadRunner\Metrics\Metrics;
use stdClass;
use Tests\Support\InProcessClient;
use Tests\Support\InventedConsole;

/**
 * An EVO-6 console that LAC set up, with a program on its PC that does not exist: the test plays it through the real
 * agent endpoint, and drives LAC through the page's endpoints. Needs the database and Redis.
 */
final class AutomaticLoadWorld
{
    /** Services that keep what the test replaces */
    private const array REBUILT = [
        'agent.commands', 'agent.messages', 'console.gateways', 'console.loadSetup', 'console.setups', 'console.setupEvents', 'console.preparer',
        'console.styleCommands', 'gamesLoad',
    ];

    public readonly string $loadDir;
    /**
     * `on`: the program says `ok` to whatever is queued, while a request waits for it. `queued`: called with every
     * command LAC queues. `silent`: LAC's wait for a reply ends at once, as after its 30 s.
     */
    private readonly stdClass $answers;
    public int $systemId;
    private IssuedToken $agent;
    /** @var array<string, object> */
    private array $restore = [];
    /** @var list<array<string, mixed>> Commands the program took and the test has not looked at */
    private array $inbox = [];
    /** @var list<array<string, mixed>> Commands the program holds: it answers them one at a time, in this order */
    private array $pending = [];
    /** @var list<array{string, string, ?string}> Id, state and message of every run the pages were told of */
    public array $told = [];
    /** @var list<string> Snapshots of loads that were there before the test */
    private readonly array $snapshots;

    public function __construct(bool $releaseStyles = true, bool $automatic = true) {
        $this->snapshots = DB::getConnection()->query('SELECT load_id FROM mode_load_snapshots')->fetchPairs();
        $this->loadDir = sys_get_temp_dir() . '/lac-automatic-' . bin2hex(random_bytes(4)) . '/';
        mkdir($this->loadDir);
        DB::insert('systems', ['name' => 'Invented EVO-6', 'type' => 'evo6', 'game_load_dir' => $this->loadDir, 'active' => 1, 'default' => 0]);
        $this->systemId = DB::getConnection()->getInsertId();
        $this->clearCaches();

        $this->answers = (object) ['on' => false, 'queued' => null, 'silent' => false, 'refusesEnd' => false];
        $this->replace('agent.commands.queue', new readonly class ($this->service(Redis::class), $this->service(ClockInterface::class), $this->answers) extends RedisAgentCommandQueue {
            public function __construct(Redis $redis, ClockInterface $clock, private stdClass $answers) {
                parent::__construct($redis, $clock);
            }

            public function push(int $deviceId, string $session, AgentCommand $command, int $validSeconds): void {
                parent::push($deviceId, $session, $command, $validSeconds);
                if ($this->answers->queued !== null) {
                    ($this->answers->queued)($command);
                }
                if ($this->answers->on) {
                    $refused = $this->answers->refusesEnd && $command->type === AgentCommandType::END;
                    $this->saveReply(new AgentReply($command->id, ! $refused, $refused ? 'console' : null));
                }
            }

            public function awaitReply(string $commandId, int $timeoutSeconds): ?AgentReply {
                return $this->answers->silent ? null : parent::awaitReply($commandId, $timeoutSeconds);
            }
        });
        $this->replace('events', new class ($this->service(MercureHub::class), $this) extends EventService {
            public function __construct(MercureHub $hub, private readonly AutomaticLoadWorld $world) {
                parent::__construct($hub);
            }

            public function trigger(string $type, string|array $message): bool {
                if ($type === PublishedSetupEvents::TYPE && is_array($message)) {
                    $this->world->told[] = [$message['id'], $message['state'], $message['message']];
                }

                return true;
            }
        });
        $this->replace('modes.systems', new DeviceSystemModes(
            DB::getConnection(),
            $this->service(AgentStatusReader::class),
            new UnifiedGamesSwitch(true),
        ));
        $this->silenceMetrics();

        $registry = $this->service(DeviceRegistry::class);
        $this->agent = $registry->register(DeviceType::AGENT, 'automatic load test', $this->systemId);
        $registry->setConsoleControl($this->systemId, true);
        $this->service(ModeEditor::class)->saveLayout(InventedConsole::pods());
        $systems = App::getService('modes.systems');
        assert($systems instanceof DeviceSystemModes);
        if ($releaseStyles) {
            $systems->setReleaseStyles($this->system(), true);
            $systems->setAutomatic($this->system(), $automatic);
            $styles = $this->service(ConsoleStyleSet::class);
            $styles->sending($this->system(), $this->plan());
            $styles->written($this->system());
        }
    }

    public function close(): void {
        foreach (array_reverse($this->restore) as $name => $service) {
            App::getContainer()->removeService($name);
            App::getContainer()->addService($name, $service);
        }
        $this->forgetServices();
        $redis = $this->service(Redis::class);
        $id = $this->agent->device->id;
        $redis->del(array_merge($redis->keys('lac:agent:' . $id . ':*'), ['lac:console:setup:' . $this->systemId]));
        DB::delete('devices', ['id_device = %i', $id]);
        DB::delete('console_release_styles', ['id_system = %i', $this->systemId]);
        DB::delete('console_style_backups', ['id_system = %i', $this->systemId]);
        DB::delete('arena_pods', ['1 = 1']);
        DB::delete('systems', ['id_system = %i', $this->systemId]);
        DB::delete('mode_load_snapshots', $this->snapshots === [] ? ['1 = 1'] : ['load_id NOT IN %in', $this->snapshots]);
        $this->clearCaches();
        array_map(unlink(...), glob($this->loadDir . '*') ?: []);
        rmdir($this->loadDir);
    }

    public function system(): System {
        return System::get($this->systemId);
    }

    /** One write of everything LAC has for a console that holds none of it yet */
    public function plan(): StylePlan {
        $console = InventedConsole::export([InventedConsole::style('00-T-TURNAJ', 'tdm')]);

        return $this->service(ConsoleStyleSet::class)->plan($this->system(), $console);
    }

    public function sync(StylePlan $plan): SetupRun {
        return $this->service(ConsoleStyleCommands::class)->sync($this->system(), $plan);
    }

    /**
     * @return list<string> The titles LAC records as written to this console
     */
    public function writtenTitles(): array {
        return array_values(array_column($this->service(ConsoleStyleStore::class)->written($this->systemId), 'title'));
    }

    /**
     * @param list<string> $capabilities
     */
    public function hello(array $capabilities = ['profileWriter', 'styles', 'program'], string $console = 'STANDBY'): void {
        $this->send(
            ['type' => 'hello', 'v' => 0, 'system' => (string) $this->systemId, 'run' => 'run-' . bin2hex(random_bytes(3)), 'capabilities' => $capabilities],
            ['type' => 'state', 'at' => date(DATE_ATOM), 'console' => $console],
        );
    }

    public function state(string $console): void {
        $this->send(['type' => 'state', 'at' => date(DATE_ATOM), 'console' => $console]);
    }

    /** LMXControl says who drives, as it does with every `state`: `driving` itself, or the old one runs */
    public function driver(string $control, string $old = 'none'): void {
        $this->send([
            'type'    => 'state',
            'at'      => date(DATE_ATOM),
            'console' => 'STANDBY',
            'program' => ['control' => $control, 'old' => $old, 'console' => 'running', 'modes' => 'linked'],
        ]);
    }

    /**
     * A call that waits for the program, as loads of today do: the program says `ok` while it waits.
     *
     * @param callable(): array{0: int, 1: array<string, mixed>} $call
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function answering(callable $call): array {
        $this->answers->on = true;
        try {
            return $call();
        } finally {
            $this->answers->on = false;
            // Those are dealt with
            $this->commands();
        }
    }

    /**
     * @return list<array<string, mixed>> The commands LAC queued since the last look
     */
    public function commands(): array {
        $this->take(InProcessClient::send('POST', '/api/agent/v0/messages', '', $this->headers())->getBody()->__toString());
        $commands = $this->inbox;
        $this->inbox = [];

        return $commands;
    }

    /** The one command LAC queued */
    public function command(): array {
        $commands = $this->commands();
        if (count($commands) !== 1) {
            throw new RuntimeException('Expected one command, got ' . json_encode(array_column($commands, 'type')));
        }

        return $commands[0];
    }

    /**
     * @param array<string, mixed> $command
     * @param array<string, mixed> $fields  `ok`, `settings`, `code`, `message`
     */
    public function reply(array $command, array $fields = ['ok' => true, 'settings' => 'written']): void {
        $this->pending = array_values(array_filter($this->pending, static fn (array $held): bool => $held['id'] !== $command['id']));
        $this->send(['type' => 'reply', 'id' => $command['id']] + $fields);
    }

    /**
     * The program answers the oldest command it holds: it runs them one at a time, in the order they came.
     *
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed> The command answered
     */
    public function answer(array $fields = ['ok' => true, 'settings' => 'written']): array {
        $this->commands();
        $command = $this->pending[0] ?? throw new RuntimeException('The program holds no command.');
        $this->reply($command, $fields);

        return $command;
    }

    /**
     * The stop button while the program may be busy. It takes the `end` behind what it holds, so it answers those first
     * (`$ahead`), each reaching LAC while the stop still waits, and then the `end`. With null it answers nothing and
     * LAC's wait for the stop ends.
     *
     * @param array<string, mixed>|null $ahead
     * @param bool                      $armed Whether there is a game for the `end`: without one the program refuses it
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function stop(?array $ahead = ['ok' => true, 'settings' => 'written'], bool $armed = true): array {
        $this->answers->refusesEnd = ! $armed;
        if ($ahead === null) {
            $this->answers->silent = true;
        } else {
            $this->answers->on = true;
            $this->answers->queued = function (AgentCommand $command) use ($ahead): void {
                if ($command->type !== AgentCommandType::END) {
                    return;
                }
                foreach ($this->pending as $held) {
                    $this->service(ConsoleSetups::class)->reply(
                        $this->systemId,
                        new AgentReply($held['id'], $ahead['ok'], $ahead['code'] ?? null, settings: $ahead['settings'] ?? null),
                    );
                }
                $this->pending = [];
            };
        }
        try {
            return $this->control('stop', '');
        } finally {
            $this->answers->on = false;
            $this->answers->silent = false;
            $this->answers->refusesEnd = false;
            $this->answers->queued = null;
        }
    }

    /**
     * What happens while a request waits for the program: `$then` runs once, as soon as a command of `$type` is queued.
     */
    public function whileWaitingFor(AgentCommandType $type, Closure $then): void {
        $this->answers->queued = function (AgentCommand $command) use ($type, $then): void {
            if ($command->type === $type) {
                $this->answers->queued = null;
                $then();
            }
        };
    }

    /** LAC is restarted: nothing of it stays but what is stored */
    public function restart(): void {
        $this->forgetServices();
    }

    /** As if LAC had recorded none of the console's styles */
    public function forgetStyles(): void {
        DB::delete('console_release_styles', ['id_system = %i', $this->systemId]);
    }

    /**
     * The page's load of a game: the load file, then the console.
     *
     * @param array<string, mixed> $body
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function load(array $body = []): array {
        return $this->request('POST', '/api/game/load/' . $this->systemId, $body + self::body());
    }

    /**
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function control(string $action, string $mode): array {
        return $this->request('POST', '/control/' . $action . '/' . $this->systemId, ['mode' => $mode]);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    public function prepare(array $body = []): array {
        [$status, $answer] = $this->request('POST', '/control/prepare/' . $this->systemId, $body + self::body());
        if ($status !== 200) {
            throw new RuntimeException('Prepare answered ' . $status . ': ' . json_encode($answer));
        }

        return $answer['values'];
    }

    /** The run the page follows */
    public function run(): ?array {
        return $this->request('GET', '/control/setup/' . $this->systemId)[1]['values']['console'] ?? null;
    }

    /** As if LAC's time for the command under way had passed */
    public function runOut(): void {
        $this->changeRun(static function (array &$slot): void {
            $slot['current']['deadline'] = 0;
        });
    }

    /**
     * @param callable(array<string, mixed>&): void $change
     */
    public function changeRun(callable $change): void {
        $redis = $this->service(Redis::class);
        $key = 'lac:console:setup:' . $this->systemId;
        $slot = json_decode((string) $redis->get($key), true, 32, JSON_THROW_ON_ERROR);
        $change($slot);
        $redis->setex($key, 60, json_encode($slot, JSON_THROW_ON_ERROR));
    }

    public function settingsFile(): ?array {
        $file = $this->loadDir . '0000.settings.json';

        return is_file($file) ? json_decode((string) file_get_contents($file), true, 16, JSON_THROW_ON_ERROR) : null;
    }

    /** @return array<string, mixed> The metadata in the load file */
    public function meta(): array {
        preg_match('/GROUP\{,(.*),\d\}#/', (string) file_get_contents($this->loadDir . '0000.game'), $match);
        $json = gzinflate((string) gzinflate((string) base64_decode($match[1] ?? '', true)));

        return json_decode((string) $json, true, 32, JSON_THROW_ON_ERROR);
    }

    /**
     * A team deathmatch of two players.
     *
     * @return array<string, mixed>
     */
    public static function body(): array {
        return [
            'game-mode' => '1',
            'player'    => [
                1 => ['name' => 'Anna', 'team' => '0', 'code' => ''],
                2 => ['name' => 'Bob', 'team' => '1', 'code' => ''],
            ],
            'team'      => [0 => ['name' => 'Red'], 1 => ['name' => 'Green']],
        ];
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function request(string $method, string $path, ?array $body = null): array {
        $response = InProcessClient::send($method, $path, $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR));

        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true) ?? []];
    }

    /**
     * @param array<string, mixed> ...$messages
     */
    private function send(array ...$messages): void {
        $lines = implode('', array_map(static fn (array $m): string => json_encode($m, JSON_THROW_ON_ERROR) . "\n", $messages));
        $response = InProcessClient::send('POST', '/api/agent/v0/messages', $lines, $this->headers());
        $this->take($response->getBody()->__toString());
    }

    private function take(string $body): void {
        foreach (array_filter(explode("\n", $body)) as $line) {
            $message = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
            if ( ! in_array($message['type'], ['welcome', 'pong', 'error', 'ack'], true)) {
                $this->inbox[] = $message;
                if (isset($message['id'])) {
                    $this->pending[] = $message;
                }
            }
        }
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array {
        return ['X-Device-Token' => $this->agent->token, 'Content-Type' => 'application/x-ndjson'];
    }

    private function replace(string $name, object $service): void {
        $this->restore[$name] = App::getService($name);
        App::getContainer()->removeService($name);
        App::getContainer()->addService($name, $service);
        $this->forgetServices();
    }

    /** Built again on demand, with what the container holds now */
    private function forgetServices(): void {
        $container = App::getContainer();
        $controllers = array_merge(...array_map($container->findByType(...), [AgentEndpoint::class, GameControl::class, GameLoading::class]));
        foreach ([...self::REBUILT, ...$controllers] as $name) {
            $container->removeService($name);
        }
    }

    /** There is no RoadRunner RPC in a test run: the control metrics go nowhere. */
    private function silenceMetrics(): void {
        $silent = new class extends Metrics {
            public function __construct() {
            }

            public function add(string $name, float $value, array $labels = []): void {
            }

            public function set(string $name, float $value, array $labels = []): void {
            }
        };
        foreach (App::getContainer()->findByType(Metrics::class) as $name) {
            $this->replace($name, $silent);
        }
    }

    private function clearCaches(): void {
        ModelRepository::clearInstances();
        $cache = App::getService('cache');
        if ($cache instanceof Cache) {
            $cache->clean([Cache::All => true]);
        }
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return T
     */
    private function service(string $type): object {
        $service = App::getServiceByType($type);
        assert($service instanceof $type);

        return $service;
    }
}
