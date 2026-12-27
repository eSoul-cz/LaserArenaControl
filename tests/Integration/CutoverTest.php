<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Cli\Commands\Games\AssignGameModesCommand;
use App\Cli\Commands\Games\ClearGroupsCommand;
use App\Cli\Commands\Games\CutoverCommand;
use App\Cli\Commands\Games\ImportGameCommand;
use App\Cli\Commands\Games\RecalculateSkillsGameCommand;
use App\Cli\Commands\Games\SyncGameCommand;
use App\Cli\Commands\Games\WayBackCommand;
use App\Core\App;
use App\Core\Info;
use App\CQRS\CommandHandlers\ClearGroupsCommandHandler;
use App\CQRS\Commands\ScanResultsDirectoryCommand;
use App\Cron\LigaOutboxJob;
use App\Cron\ResultsImportJob;
use App\DataObjects\Import\ResultsScanResult;
use App\Game\Application\Cutover\CutoverPreflight;
use App\Game\Application\Cutover\CutoverState;
use App\Game\Application\Cutover\UnverifiedSwitchPage;
use App\Game\Application\GameWriteLock;
use App\Game\Application\UnifiedGamesSwitch;
use App\Game\Application\UnifiedImport;
use App\Game\Infrastructure\DibiLigaState;
use App\GameModels\Game\Lasermaxx\Game as LaserMaxxGame;
use App\Services\GameSaver;
use App\Services\LaserLiga\Outbox\LaserLigaOutbox;
use App\Services\LaserLiga\Outbox\OutboxDelivery;
use App\Services\LaserLiga\Outbox\OutboxRepository;
use App\Services\LaserLiga\StoredGameSender;
use App\Services\ResultFileSettling;
use DateTimeImmutable;
use DateTimeInterface;
use Dibi\Row;
use Lsr\Caching\Cache;
use Lsr\Core\Config;
use Lsr\CQRS\CommandBus;
use Lsr\Db\DB;
use Lsr\Lg\Results\AbstractResultsParser;
use Lsr\Scheduler\SchedulerJobContext;
use Nette\Caching\Cache as NetteCache;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Redis;
use ReflectionProperty;
use Spiral\RoadRunner\Metrics\Metrics;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Support\DisposableDatabase;
use Tests\Support\InProcessClient;
use Tests\Support\LigaStub;
use Tests\Support\RecordingLogger;

/**
 * The move of an arena to the unified tables (`games:cutover`), the check the switch needs, and the way back
 * (`games:way-back`), on golden result files stored by today's import. Runs on a `_test` database only.
 */
final class CutoverTest extends TestCase
{
    use DisposableDatabase;

    private const string FIXTURES = __DIR__ . '/../Golden/games/';
    private const array MOVED = [
        'evo5' => 'evo5-0504006-0615_archive-2-solo-dubstep.game',
        'evo6' => 'evo6-0602022-fs-0115-04-t-survival-bm.game',
    ];
    /** Played after the cutover */
    private const string PLAYED = 'evo5-0504010-0030_archive-1-team-deathmach.game';

    private string $dir = '';

    protected function setUp(): void {
        $this->requireDisposableDatabase();
        $this->clean();
        $this->dir = sys_get_temp_dir() . '/lac-cutover-' . uniqid('', true);
        mkdir($this->dir);
        file_put_contents($this->dir . '/modes.json', '{"byTitle": {"a title no game has": ["tdm", null]}}');
        foreach (self::MOVED as $system => $file) {
            self::assertTrue(GameSaver::save($this->parse($system, $file)));
        }
    }

    protected function tearDown(): void {
        if ($this->dir === '') {
            return;
        }
        array_map(unlink(...), glob($this->dir . '/*') ?: []);
        if (is_file(CutoverPreflight::MAPPING)) {
            unlink(CutoverPreflight::MAPPING);
        }
        rmdir($this->dir);
        $this->clean();
        $this->switchGames(false);
    }

    #[Test]
    public function the_switch_needs_a_moved_database_and_going_back_keeps_the_codes(): void {
        $this->switchGames(true);
        self::assertSame(503, InProcessClient::send('GET', '/api/games')->getStatusCode());

        $cutover = $this->cutover();
        self::assertSame(Command::SUCCESS, $cutover->getStatusCode(), $cutover->getDisplay());
        // The import reads the default file, whatever file the games were moved with
        self::assertFileEquals($this->dir . '/modes.json', CutoverPreflight::MAPPING);
        $this->switchGames(true);
        self::assertSame(200, InProcessClient::send('GET', '/api/games')->getStatusCode());

        // A game of the new version, then going back to the old one
        $played = $this->parse('evo5', self::PLAYED);
        App::getServiceByType(UnifiedImport::class)?->store($played);
        $code = $played->code;
        $back = new CommandTester(App::getServiceByType(WayBackCommand::class) ?? self::fail('No command'));
        $sql = $this->dir . '/way-back.sql';
        self::assertSame(Command::SUCCESS, $back->execute(['--output' => $sql]), $back->getDisplay());
        foreach (explode(";\n", (string) file_get_contents($sql)) as $statement) {
            if (str_contains($statement, 'INSERT')) {
                DB::getConnection()->connection->nativeQuery(substr($statement, (int) strpos($statement, 'INSERT')));
            }
        }
        self::assertSame(1, $this->count_('evo5_games', 'code', $code), 'the game is in the old table');

        // The old version reads the result file again: the same game, under its code
        self::assertTrue(GameSaver::save($this->parse('evo5', self::PLAYED)));
        self::assertSame(2, $this->count_('evo5_games'));
        $id = DB::query('SELECT [id_game] FROM [evo5_games] WHERE [code] = %s', $code)->fetchSingle(false);
        self::assertGreaterThan(0, $this->count_('evo5_players', 'id_game', $id));

        // Games went into the old tables: turning the switch on again would not show them
        self::assertFalse(new CutoverState(DB::getConnection())->verified());
    }

    #[Test]
    public function a_database_the_new_version_played_in_is_refused(): void {
        self::assertSame(Command::SUCCESS, $this->cutover()->getStatusCode());
        App::getServiceByType(UnifiedImport::class)?->store($this->parse('evo5', self::PLAYED));
        // As a copy of the old database loaded over this one: its `page_info` has no record of a cutover
        DB::delete('page_info', ['[key] = %s', 'unified_cutover']);

        $again = $this->cutover();

        self::assertSame(2, $again->getStatusCode(), $again->getDisplay());
        self::assertNull(new CutoverState(DB::getConnection())->record());
        self::assertSame(3, $this->count_('games'));
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function writingCommands(): iterable {
        yield 'mode assignment' => ['games:game-modes', []];
        yield 'skills' => ['regression:skills', []];
        yield 'group clean-up' => ['games:clear-groups', []];
        yield 'synchronisation' => ['games:sync', []];
        yield 'import' => ['games:import', ['directory' => __DIR__ . '/../Golden/games/']];
    }

    /** @param array<string, string> $arguments */
    #[Test]
    #[DataProvider('writingCommands')]
    public function a_command_that_writes_the_new_tables_refuses_an_unverified_database(string $name, array $arguments): void {
        $this->switchGames(true);
        DB::insert('game_groups', ['name' => 'Empty in the new tables', 'created_at' => new DateTimeImmutable('-1 year')]);
        $group = DB::getInsertId();
        $command = App::getContainer()->createInstance(match ($name) {
            'games:game-modes'   => AssignGameModesCommand::class,
            'regression:skills'  => RecalculateSkillsGameCommand::class,
            'games:clear-groups' => ClearGroupsCommand::class,
            'games:sync'         => SyncGameCommand::class,
            default              => ImportGameCommand::class,
        });
        assert($command instanceof Command);
        $application = new Application();
        $application->setAutoExit(false);
        $application->addCommand($command);
        $tester = new ApplicationTester($application);

        try {
            $exit = $tester->run(['command' => $name] + $arguments);

            self::assertNotSame(Command::SUCCESS, $exit, $tester->getDisplay());
            self::assertStringContainsString('games:cutover', $tester->getDisplay());
            self::assertSame(1, $this->count_('game_groups', 'id_group', $group));
            self::assertSame(0, $this->count_('games'));
        } finally {
            DB::delete('game_groups', ['[id_group] = %i', $group]);
        }
    }

    #[Test]
    public function no_write_of_a_stored_game_passes_on_an_unverified_database(): void {
        $this->expectExceptionMessage('games:cutover');

        new GameWriteLock(DB::getConnection(), new CutoverState(DB::getConnection()))->write(static fn (): bool => true);
    }

    #[Test]
    public function the_outbox_keeps_its_rows_until_the_games_are_moved(): void {
        $config = App::getServiceByType(Config::class);
        $property = new ReflectionProperty(Config::class, 'config');
        $previous = $property->getValue($config);
        $values = $previous;
        $values['ENV']['LIGA_OUTBOX'] = 'true';
        $property->setValue($config, $values);
        $stub = LigaStub::start($this->createStub(Metrics::class));
        [$url, $key] = [$stub->api->url, $stub->api->apiKey];
        try {
            DB::delete(OutboxRepository::TABLE, ['1 = 1']);
            $this->switchGames(true);
            $outbox = App::getServiceByType(LaserLigaOutbox::class);
            self::assertNotNull($outbox);
            foreach (self::MOVED as $system => $file) {
                $outbox->enqueueMissingGame((string) DB::query('SELECT [code] FROM %n', $system . '_games')->fetchSingle(false));
            }
            $queued = $this->outboxRows();
            self::assertCount(2, $queued);

            // Through the scheduled job
            $logger = new RecordingLogger();
            $container = App::getContainer();
            $delivery = $container->createInstance(OutboxDelivery::class, ['logger' => $logger]);
            // The scheduler's metrics go to RoadRunner, which the tests do not run
            $job = $container->createInstance(LigaOutboxJob::class, ['delivery' => $delivery, 'metrics' => $this->createStub(Metrics::class)]);
            assert($job instanceof LigaOutboxJob);
            $context = new SchedulerJobContext('ligaOutbox', new DateTimeImmutable(), null);
            $job->run($context);

            self::assertSame($queued, $this->outboxRows(), 'No row dropped, no attempt counted');
            self::assertSame([], $stub->requests());
            self::assertCount(1, $logger->records);

            // By hand
            $command = $container->createInstance(SyncGameCommand::class);
            assert($command instanceof Command);
            $application = new Application();
            $application->setAutoExit(false);
            $application->addCommand($command);
            self::assertNotSame(Command::SUCCESS, new ApplicationTester($application)->run(['command' => 'games:sync']));
            self::assertSame($queued, $this->outboxRows());
            self::assertSame([], $stub->requests());

            // The same process delivers them once the games are moved
            self::assertSame(Command::SUCCESS, $this->cutover()->getStatusCode());
            // The installation saved the test environment's address; a scheduled run loads the saved one
            Info::set('liga_api_url', $url);
            Info::set('liga_api_key', $key);
            $job->run($context);

            self::assertSame([], $this->outboxRows());
            self::assertCount(2, array_filter($stub->requests(), static fn (array $request): bool => $request[1] === '/api/games'));
        } finally {
            $stub->stop();
            $property->setValue($config, $previous);
            DB::delete(OutboxRepository::TABLE, ['1 = 1']);
        }
    }

    #[Test]
    public function the_results_scan_waits_until_the_games_are_moved(): void {
        copy(self::FIXTURES . self::PLAYED, $this->dir . '/0001.game');
        touch($this->dir . '/0001.game', 1_700_000_000);
        $this->switchGames(true);
        $scanned = [];
        $bus = $this->createStub(CommandBus::class);
        $bus->method('dispatch')->willReturnCallback(static function (ScanResultsDirectoryCommand $command) use (&$scanned): ResultsScanResult {
            array_push($scanned, ...$command->files ?? []);
            return new ResultsScanResult(dir: $command->dir, seen: 0, queued: 0, unchanged: 0, invalid: 0);
        });
        $job = App::getContainer()->createInstance(ResultsImportJob::class, [
            'commandBus'  => $bus,
            'metrics'     => $this->createStub(Metrics::class),
            'settling'    => new ResultFileSettling(settleSeconds: 0, recheckSeconds: 0),
            'defaultDirs' => [$this->dir],
        ]);
        assert($job instanceof ResultsImportJob);
        $context = new SchedulerJobContext('resultsImport', new DateTimeImmutable(), null);
        $file = realpath($this->dir . '/0001.game');

        // A file is taken in the second run that sees it unchanged
        $job->run($context);
        $job->run($context);

        self::assertSame([], $scanned, 'A file imported now would fail, and count as an attempt');

        self::assertSame(Command::SUCCESS, $this->cutover()->getStatusCode());
        $job->run($context);
        $job->run($context);

        self::assertContains($file, $scanned);
    }

    /** @return list<array<string,mixed>> */
    private function outboxRows(): array {
        return array_map(
            static fn (Row $row): array => array_map(
                static fn (mixed $value): mixed => $value instanceof DateTimeInterface ? $value->format('c') : $value,
                $row->toArray(),
            ),
            array_values(DB::select(OutboxRepository::TABLE, '*')->orderBy('entity')->fetchAll(cache: false)),
        );
    }

    private function cutover(): CommandTester {
        $tester = new CommandTester(App::getServiceByType(CutoverCommand::class) ?? self::fail('No command'));
        $tester->execute([
            '--mode-mapping'         => $this->dir . '/modes.json',
            '--accept-unmapped'      => true,
            '--without-result-files' => true,
        ]);

        return $tester;
    }

    private function parse(string $system, string $file): LaserMaxxGame {
        $content = preg_replace('/^(GROUP\{[^,]*,)[^,}]*/m', '$1', (string) file_get_contents(self::FIXTURES . $file));
        self::assertIsString($content);
        $parser = App::getService('result.parser.' . $system);
        self::assertInstanceOf(AbstractResultsParser::class, $parser);
        $parser->setSource($file, $content, 1_766_000_000);
        $game = $parser->parse();
        self::assertInstanceOf(LaserMaxxGame::class, $game);
        // Not just imported: the cutover refuses to run while results are being imported
        $game->importTime = new DateTimeImmutable('2026-12-01 10:00:00');

        return $game;
    }

    /** The switch and the services that remember its database, made again. */
    private function switchGames(bool $on): void {
        $container = App::getContainer();
        $rebuilt = [
            UnifiedGamesSwitch::class, CutoverState::class, UnverifiedSwitchPage::class, GameWriteLock::class,
            ClearGroupsCommandHandler::class, CommandBus::class, LaserLigaOutbox::class, OutboxDelivery::class,
            StoredGameSender::class, DibiLigaState::class, ResultsImportJob::class,
        ];
        foreach ($rebuilt as $type) {
            foreach ($container->findByType($type) as $name) {
                $container->removeService($name);
            }
        }
        $container->addService('game.unifiedSwitch', new UnifiedGamesSwitch($on));
        $state = new CutoverState(DB::getConnection());
        $container->addService('game.cutoverState', $state);
        $container->addService('game.unverifiedSwitchPage', new UnverifiedSwitchPage($state));
    }

    private function count_(string $table, ?string $column = null, mixed $value = null): int {
        $query = DB::select($table, 'COUNT(*)');
        if ($column !== null) {
            $query->where('%n = %s', $column, $value);
        }

        return (int) $query->fetchSingle(false);
    }

    private function clean(): void {
        foreach (['evo5_games', 'evo6_games', 'games', 'game_legacy_ids', 'page_info', 'unified_cutover', 'unified_cutover_rows'] as $table) {
            DB::delete($table, ['1 = 1']);
        }
        $redis = App::getServiceByType(Redis::class);
        assert($redis instanceof Redis);
        $redis->del('games-migrate:lock');
        $cache = App::getServiceByType(Cache::class);
        assert($cache instanceof Cache);
        $cache->clean([NetteCache::All => true]);
    }
}
