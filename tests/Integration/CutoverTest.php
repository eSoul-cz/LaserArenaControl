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
use App\CQRS\CommandHandlers\ClearGroupsCommandHandler;
use App\Game\Application\Cutover\CutoverState;
use App\Game\Application\Cutover\UnverifiedSwitchPage;
use App\Game\Application\GameWriteLock;
use App\Game\Application\UnifiedGamesSwitch;
use App\Game\Application\UnifiedImport;
use App\GameModels\Game\Lasermaxx\Game as LaserMaxxGame;
use App\Services\GameSaver;
use DateTimeImmutable;
use Lsr\Caching\Cache;
use Lsr\CQRS\CommandBus;
use Lsr\Db\DB;
use Lsr\Lg\Results\AbstractResultsParser;
use Nette\Caching\Cache as NetteCache;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Redis;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Support\DisposableDatabase;
use Tests\Support\InProcessClient;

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
            ClearGroupsCommandHandler::class, CommandBus::class,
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
