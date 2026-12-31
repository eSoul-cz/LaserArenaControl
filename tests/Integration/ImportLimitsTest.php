<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Agent\Live\LiveEventIntake;
use App\Agent\Live\LiveSystemDirectory;
use App\Agent\Protocol\AgentMessageHandler;
use App\Agent\Results\AgentResultUploader;
use App\Agent\Results\CommandBusResultImportDispatcher;
use App\Agent\Timeline\GameTimelines;
use App\Agent\Timeline\LiveEventArchive;
use App\Core\Info;
use App\CQRS\CommandHandlers\ImportResultFileCommandHandler;
use App\CQRS\Commands\ImportResultFileCommand;
use App\DataObjects\Import\QueuedResultFileImport;
use App\DataObjects\Import\ResultFileImportStatus;
use App\Devices\DeviceRegistry;
use App\Devices\DeviceType;
use App\Devices\IssuedToken;
use App\Game\Application\UnifiedGamesSwitch;
use App\GameModels\Factory\GameFactory;
use App\Http\Controllers\Api\AgentEndpoint;
use App\Models\System;
use App\Services\ResultFileImporter;
use App\Services\ResultFileImportFinalizer;
use App\Services\ResultFileImportStateRepository;
use App\Services\ResultFileRewriteCheck;
use App\Services\ResultFileVersionFactory;
use App\Services\ResultPrintService;
use App\Services\ResultsPrecacheService;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Dibi\DriverException;
use Dibi\Event;
use Lsr\Core\App;
use Lsr\CQRS\CommandBus;
use Lsr\Db\DB;
use Lsr\LgDomain\Repository\TimelineRepository;
use Lsr\LgDomain\Timeline\GameEvent;
use Lsr\LgDomain\Timeline\HitCompleteness;
use Lsr\Orm\Exceptions\ModelNotFoundException;
use Lsr\Roadrunner\Tasks\TaskProducer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Redis;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Tests\Support\DisposableDatabase;
use Tests\Support\InProcessClient;
use Tests\Support\RecordingLogger;

/**
 * A result file imports whatever its numbers and whatever the console PC's clock says: a value no column holds is cut
 * to the column's limit, and a result that is final waits for its game-over time by LAC's clock only.
 */
final class ImportLimitsTest extends TestCase
{
    use DisposableDatabase;

    private const int SYSTEM_ID = 1;
    private const string GAME = __DIR__ . '/../Golden/games/evo5-0504006-0615_archive-2-solo-dubstep.game';
    private const string FILE = '0615.game';
    private const string PATH = 'agent://' . self::SYSTEM_ID . '/' . self::FILE;
    private const string RUN = 'limits-run';

    private IssuedToken $agent;
    private object $precache;
    private int $seq = 0;
    /** @var list<string> */
    private array $codes = [];

    protected function setUp(): void {
        try {
            System::get(self::SYSTEM_ID);
        } catch (ModelNotFoundException) {
            self::fail('System ' . self::SYSTEM_ID . ' is missing: run `php bin/console install` on the test database.');
        }
        $registry = App::getServiceByType(DeviceRegistry::class);
        self::assertInstanceOf(DeviceRegistry::class, $registry);
        $this->agent = $registry->register(DeviceType::AGENT, 'timeline test', self::SYSTEM_ID);
        Info::set('evo5-game-started', null);
        DB::delete(LiveEventArchive::TABLE, ['system_id = %i', self::SYSTEM_ID]);
        $this->clearLive();

        // There is no RoadRunner job queue in a test run: precache through the Redis list the cron mode uses.
        $container = App::getContainer();
        $redis = App::getServiceByType(Redis::class);
        $printService = App::getServiceByType(ResultPrintService::class);
        $taskProducer = App::getServiceByType(TaskProducer::class);
        self::assertInstanceOf(Redis::class, $redis);
        self::assertInstanceOf(ResultPrintService::class, $printService);
        self::assertInstanceOf(TaskProducer::class, $taskProducer);
        $this->precache = App::getService('resultPrecache');
        $container->removeService('resultPrecache');
        $container->addService('resultPrecache', new ResultsPrecacheService($redis, $printService, $taskProducer, 'cron'));

        $this->send(['type' => 'hello', 'v' => 0, 'system' => '1', 'run' => self::RUN]);
    }

    protected function tearDown(): void {
        // Before the games go: with the switch on they are in the unified tables
        foreach ($this->codes as $code) {
            DB::delete('games', ['code = %s', $code]);
        }
        $this->unified(false);
        $container = App::getContainer();
        $container->removeService('resultPrecache');
        $container->addService('resultPrecache', $this->precache);
        $timelines = App::getServiceByType(TimelineRepository::class);
        self::assertInstanceOf(TimelineRepository::class, $timelines);
        foreach ($this->codes as $code) {
            $timelines->remove($code);
            GameFactory::getByCode($code)?->delete();
        }
        DB::delete(LiveEventArchive::TABLE, ['system_id = %i', self::SYSTEM_ID]);
        DB::delete(ResultFileImportStateRepository::TABLE, ['path_hash = %s', sha1(self::PATH)]);
        DB::delete('devices', ['id_device = %i', $this->agent->device->id]);
        App::getServiceByType(Redis::class)?->del('lac:agent:' . $this->agent->device->id . ':connection');
        $this->clearLive();
        Info::set('evo5-game-started', null);
    }

    #[Test]
    #[DataProvider('worlds')]
    public function numbers_no_column_holds_are_cut_and_the_game_is_stored(bool $unified): void {
        $this->requireDisposableDatabase();
        $this->unified($unified);
        // Every number the console writes about the timing, the lives, the scoring, the players and the teams.
        $content = preg_replace_callback(
            '/^(TIMING|STYLEX|SCORING|PACKX|PACKY|PACKZ|TEAMX)\{([^}]*)}/m',
            static function (array $line): string {
                $fields = explode(',', $line[2]);
                foreach ($fields as $i => $field) {
                    // The first field of a player's or team's line says whose it is.
                    // Of the timing only the countdown and the length: a huge time after the game would keep it from ending.
                    $filled = match ($line[1]) {
                        'TIMING'            => $i < 2,
                        'SCORING', 'STYLEX' => true,
                        default             => $i > 0,
                    };
                    if ($filled && is_numeric(trim($field))) {
                        $fields[$i] = str_starts_with(trim($field), '-') ? '-99999999999' : '99999999999';
                    }
                }
                return $line[1] . '{' . implode(',', $fields) . '}';
            },
            (string) file_get_contents(self::GAME),
        );
        self::assertIsString($content);

        $result = $this->upload($content);

        self::assertSame('imported', $result['status'] ?? null, json_encode($result, JSON_THROW_ON_ERROR));
        $mode = DB::getConnection()->connection->query('SELECT @@SESSION.sql_mode')->fetchSingle();
        self::assertStringContainsString('STRICT_TRANS_TABLES', (string) $mode, 'the strict mode is back');
    }

    /** @return iterable<string, array{bool}> */
    public static function worlds(): iterable {
        yield 'legacy tables' => [false];
        yield 'unified tables' => [true];
    }

    #[Test]
    public function the_second_try_saves_the_content_of_the_first_though_the_file_changed(): void {
        $this->requireDisposableDatabase();
        $path = (string) tempnam(sys_get_temp_dir(), 'lac') . '.game';
        file_put_contents($path, preg_replace('/^(SCORING\{)[^,}]*/m', '${1}99999999999', (string) file_get_contents(self::GAME)));
        $factory = App::getServiceByType(ResultFileVersionFactory::class);
        $repository = App::getServiceByType(ResultFileImportStateRepository::class);
        $bus = App::getServiceByType(CommandBus::class);
        $version = $factory->fromFile($path);
        $repository->saveSeen($version, 'evo5', ResultFileImportStatus::QUEUED, new DateTimeImmutable());
        $connection = DB::getConnection()->connection;
        $listeners = $connection->onEvent;
        // The console writes over the file between the two tries.
        $connection->onEvent[] = static function (Event $event) use ($path): void {
            if ($event->result instanceof DriverException) {
                file_put_contents($path, 'x');
            }
        };
        try {
            $result = $bus->dispatch(ImportResultFileCommand::fromQueuedFile(QueuedResultFileImport::fromVersion($version, 'evo5', null)));
        } finally {
            $connection->onEvent = $listeners;
            unlink($path);
        }

        self::assertSame(ResultFileImportStatus::IMPORTED, $result->status, (string) $result->error);
        self::assertIsString($result->gameCode);
        $this->codes[] = $result->gameCode;
        DB::delete(ResultFileImportStateRepository::TABLE, ['path_hash = %s', $version->pathHash]);
    }

    #[Test]
    public function a_save_that_fails_for_another_reason_is_not_tried_again(): void {
        $this->requireDisposableDatabase();
        $connection = DB::getConnection()->connection;
        $connection->nativeQuery("CREATE TRIGGER limits_refuse BEFORE INSERT ON evo5_players FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'");
        $listeners = $connection->onEvent;
        $refused = 0;
        $connection->onEvent[] = static function (Event $event) use (&$refused): void {
            // One refused row of a player for each try of the save.
            $refused += (int) ($event->result instanceof DriverException);
        };
        try {
            $result = $this->upload((string) file_get_contents(self::GAME));
        } finally {
            $connection->onEvent = $listeners;
            $connection->nativeQuery('DROP TRIGGER limits_refuse');
        }

        self::assertNotSame('imported', $result['status'] ?? null);
        self::assertSame(1, $refused);
    }

    #[Test]
    public function a_console_clock_minutes_ahead_does_not_delay_the_import_by_as_much(): void {
        $now = time();
        // The game ends by the console's clock five minutes from now: it is over, the clock is wrong.
        $content = (string) file_get_contents(self::GAME);
        self::assertSame(1, preg_match('/^TIMING\{[^}]*?,\s*(\d{14})}#/m', $content, $end));
        $shift = $now + 300 - (int) strtotime($end[1]);
        $content = (string) preg_replace_callback(
            '/\b20\d{12}\b/',
            static fn (array $time): string => date('YmdHis', (int) strtotime($time[0]) + $shift),
            $content,
        );

        self::assertNotSame('imported', $this->upload($content)['status'] ?? null);

        $row = DB::select(ResultFileImportStateRepository::TABLE, '*')->where('path_hash = %s', sha1(self::PATH))->fetch(cache: false);
        self::assertNotNull($row);
        self::assertInstanceOf(DateTimeInterface::class, $row->retry_at);
        self::assertLessThan($now + 60, $row->retry_at->getTimestamp(), 'read again after the game-over time, not after the clocks meet');

        DB::update(ResultFileImportStateRepository::TABLE, ['retry_at%dt' => new DateTimeImmutable('-1 second')], ['path_hash = %s', sha1(self::PATH)]);
        $this->importAgain($content);

        $code = DB::select(ResultFileImportStateRepository::TABLE, 'last_game_code')->where('path_hash = %s', sha1(self::PATH))->fetchSingle(cache: false);
        self::assertIsString($code);
        $this->codes[] = $code;
        self::assertNotNull(GameFactory::getByCode($code));
    }

    private function unified(bool $on): void {
        $container = App::getContainer();
        $holders = [
            UnifiedGamesSwitch::class,
            ImportResultFileCommandHandler::class,
            ResultFileImporter::class,
            ResultFileImportFinalizer::class,
            ResultFileRewriteCheck::class,
            GameTimelines::class,
            LiveEventIntake::class,
            AgentMessageHandler::class,
            AgentResultUploader::class,
            CommandBusResultImportDispatcher::class,
            CommandBus::class,
            AgentEndpoint::class,
        ];
        foreach ($holders as $type) {
            foreach ($container->findByType($type) as $name) {
                $container->removeService($name);
            }
        }
        $container->addService('game.unifiedSwitch', new UnifiedGamesSwitch($on));
    }

    /** @return array<mixed> */
    private function upload(string $content): array {
        $response = InProcessClient::send(
            'POST',
            '/api/agent/v0/results?process=sync',
            $content,
            ['X-Device-Token' => $this->agent->token, 'X-Result-File' => self::FILE, 'X-Result-Hash' => hash('sha256', $content), 'Content-Type' => 'application/octet-stream'],
        );
        $result = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        if (is_string($result['game'] ?? null)) {
            $this->codes[] = $result['game'];
        }

        return $result;
    }

    /** The same content imported once more, as an operator forces it. */
    private function importAgain(string $content): void {
        $factory = App::getServiceByType(ResultFileVersionFactory::class);
        $bus = App::getServiceByType(CommandBus::class);
        self::assertInstanceOf(ResultFileVersionFactory::class, $factory);
        self::assertInstanceOf(CommandBus::class, $bus);
        $state = DB::select(ResultFileImportStateRepository::TABLE, '*')->where('path_hash = %s', sha1(self::PATH))->fetch(cache: false);
        self::assertNotNull($state);
        $version = $factory->fromMetadata(self::PATH, (int) $state->seen_mtime, strlen($content), hash('sha256', $content));
        $result = $bus->dispatch(new ImportResultFileCommand(
            path: $version->path,
            pathHash: $version->pathHash,
            system: 'evo5',
            mtime: $version->mtime,
            size: $version->size,
            contentHash: $version->contentHash,
            version: $version->version,
            content: $content,
            force: true,
        ));
        self::assertSame('imported', $result->event, (string) $result->error);
    }

    private function gameCode(): ?string {
        $code = DB::query('SELECT [game_code] FROM %n WHERE [game_code] IS NOT NULL LIMIT 1', LiveEventArchive::TABLE)->fetchSingle();

        return is_string($code) ? $code : null;
    }

    private function kept(): int {
        return (int) DB::query('SELECT COUNT(*) FROM %n', LiveEventArchive::TABLE)->fetchSingle();
    }

    private function timelines(string $later, RecordingLogger $logger): GameTimelines {
        $repository = App::getServiceByType(TimelineRepository::class);
        $systems = App::getServiceByType(LiveSystemDirectory::class);
        $locks = App::getServiceByType(LockFactory::class);
        self::assertInstanceOf(TimelineRepository::class, $repository);
        self::assertInstanceOf(LiveSystemDirectory::class, $systems);
        self::assertInstanceOf(LockFactory::class, $locks);

        return new GameTimelines(new LiveEventArchive(), $repository, $systems, $locks, new MockClock((new MockClock())->now()->modify($later)), $logger);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function stored(string $code): array {
        $repository = App::getServiceByType(TimelineRepository::class);
        self::assertInstanceOf(TimelineRepository::class, $repository);

        return array_map(static fn (GameEvent $event): array => $event->toRow(), $repository->find($code)?->events ?? []);
    }

    private static function completeness(string $code): ?HitCompleteness {
        $repository = App::getServiceByType(TimelineRepository::class);
        self::assertInstanceOf(TimelineRepository::class, $repository);

        return $repository->completeness($code);
    }

    /**
     * A message of the agent, observed at the console's local time.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function event(string $event, array $data, string $time, string $gameStart = '2018-01-15T15:41:39'): array {
        $zoned = ($event === 'power' || $event === 'pods' || $event === 'lives') ? '+01:00' : '';

        return [
            'type'      => 'liveEvent',
            'seq'       => ++$this->seq,
            'at'        => (new DateTimeImmutable('2018-01-15T' . $time . '+01:00'))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.000\Z'),
            'gameSeq'   => 1,
            'game'      => self::FILE,
            'gameStart' => $gameStart,
            'event'     => $event,
            'data'      => ['at' => '2018-01-15T' . $time . $zoned] + $data,
        ];
    }

    /** @return array<string, mixed> */
    private function phase(string $phase, string $time): array {
        return $this->event('phase', ['phase' => $phase], $time);
    }

    /** @return array<string, mixed> */
    private function hit(string $time, int $shooter, int $target, bool $late = false, string $gameStart = '2018-01-15T15:41:39', int $gameSeq = 1): array {
        return ['gameSeq' => $gameSeq] + $this->event('hit', ['shooter' => $shooter, 'target' => $target] + ($late ? ['late' => true] : []), $time, $gameStart);
    }

    /** @return array<string, mixed> */
    private function power(string $time, int $vest, string $power, bool $on): array {
        return $this->event('power', ['vest' => $vest, 'power' => $power, 'on' => $on, 'pod' => 59], $time);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function lives(string $time, array $data): array {
        return $this->event('lives', $data, $time);
    }

    /** @return array<string, mixed> */
    private function pods(string $time): array {
        return $this->event('pods', ['pods' => [['unit' => 59, 'name' => 'Mine', 'profile' => 'Mine', 'hits' => 3, 'powers' => [['power' => 'shield', 'strength' => 25]]]]], $time);
    }

    /**
     * @param array<string, mixed> ...$messages
     */
    private function send(array ...$messages): ResponseInterface {
        return InProcessClient::send(
            'POST',
            '/api/agent/v0/messages',
            implode('', array_map(static fn (array $message): string => json_encode($message, JSON_THROW_ON_ERROR) . "\n", $messages)),
            ['X-Device-Token' => $this->agent->token, 'Content-Type' => 'application/x-ndjson'],
        );
    }

    private function clearLive(): void {
        $redis = App::getServiceByType(Redis::class);
        self::assertInstanceOf(Redis::class, $redis);
        $keys = $redis->keys('lac:live:' . self::SYSTEM_ID . ':*');
        if (is_array($keys) && $keys !== []) {
            $redis->del($keys);
        }
    }
}
