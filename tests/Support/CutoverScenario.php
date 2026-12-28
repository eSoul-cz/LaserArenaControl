<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Cli\Commands\Games\CutoverCommand;
use App\Cli\Commands\Games\WayBackCommand;
use App\Core\App;
use App\CQRS\CommandHandlers\ClearGroupsCommandHandler;
use App\Cron\ResultsImportJob;
use App\Game\Application\Cutover\CutoverState;
use App\Game\Application\Cutover\UnverifiedSwitchPage;
use App\Game\Application\GameWriteLock;
use App\Game\Application\UnifiedGamesSwitch;
use App\Game\Infrastructure\DibiLigaState;
use App\GameModels\Game\Lasermaxx\Game as LaserMaxxGame;
use App\Install\Install;
use App\Services\GameSaver;
use App\Services\LaserLiga\Outbox\OutboxDelivery;
use App\Services\LaserLiga\StoredGameSender;
use DateTimeImmutable;
use Lsr\Caching\Cache;
use Lsr\Db\DB;
use Lsr\Lg\Results\AbstractResultsParser;
use Nette\Caching\Cache as NetteCache;
use PHPUnit\Framework\Attributes\AfterClass;
use PHPUnit\Framework\Attributes\BeforeClass;
use Redis;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * An arena before its move: two golden games stored by today's import, a mode mapping file, and the ways a test takes to
 * `games:cutover` and `games:way-back`. Runs on a `_test` database only.
 */
trait CutoverScenario
{
    use KeepsArenaModeMapping;

    use DisposableDatabase;

    private const string FIXTURES = __DIR__ . '/../Golden/games/';
    private const array MOVED = [
        'evo5' => 'evo5-0504006-0615_archive-2-solo-dubstep.game',
        'evo6' => 'evo6-0602022-fs-0115-04-t-survival-bm.game',
    ];
    /** Played after the cutover */
    private const string PLAYED = 'evo5-0504010-0030_archive-1-team-deathmach.game';

    private string $dir = '';

    /** The move is tested on the tables of an old installation, which is what it runs on */
    #[BeforeClass]
    public static function oldGameTables(): void {
        if (str_ends_with((string) DB::query('SELECT DATABASE()')->fetchSingle(), '_test')) {
            OldSchema::create();
        }
    }

    #[AfterClass]
    public static function newGameTables(): void {
        if (str_ends_with((string) DB::query('SELECT DATABASE()')->fetchSingle(), '_test')) {
            OldSchema::restore();
        }
    }

    protected function setUp(): void {
        $this->requireDisposableDatabase();
        $this->keepSettings();
        $this->clean();
        $this->dir = sys_get_temp_dir() . '/lac-cutover-' . uniqid('', true);
        mkdir($this->dir);
        file_put_contents($this->dir . '/modes.json', '{"byTitle": {"a title no game has": ["tdm", null]}}');
        foreach (self::MOVED as $system => $file) {
            self::assertTrue(GameSaver::save($this->parse($system, $file)));
        }
        // The process remembers nothing of the database of another test
        $this->switchGames(false);
    }

    protected function tearDown(): void {
        $this->scenarioTearDown();
    }

    private function scenarioTearDown(): void {
        if ($this->dir === '') {
            return;
        }
        array_map(unlink(...), glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
        $this->clean();
        $this->restoreSettings();
        $this->switchGames(false);
    }

    /** @param array<string, mixed> $options */
    private function cutover(array $options = []): CommandTester {
        $tester = new CommandTester(App::getServiceByType(CutoverCommand::class) ?? self::fail('No command'));
        $tester->execute(
            $options + [
                '--mode-mapping'         => $this->dir . '/modes.json',
                '--accept-unmapped'      => true,
                '--without-result-files' => true,
            ],
        );

        return $tester;
    }

    /**
     * A `games:way-back` run that succeeded; its SQL file is {@see self::wayBackFile()}.
     *
     * @param array<string, mixed> $options
     */
    private function wayBack(array $options = []): CommandTester {
        $tester = new CommandTester(App::getServiceByType(WayBackCommand::class) ?? self::fail('No command'));
        $tester->execute($options + ['--output' => $this->wayBackFile(), '--lang' => 'en']);
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());

        return $tester;
    }

    private function wayBackFile(): string {
        return $this->dir . '/way-back.sql';
    }

    /** The statements of the way back, run as on the old database. */
    private function runWayBackSql(): void {
        foreach (explode(";\n", (string) file_get_contents($this->wayBackFile())) as $statement) {
            if (preg_match('/^(INSERT|UPDATE) /m', $statement, $match, PREG_OFFSET_CAPTURE) === 1) {
                DB::getConnection()->connection->nativeQuery(substr($statement, $match[0][1]));
            }
        }
    }

    /** The application started again with the switch as given, after its installer ran. */
    private function restart(bool $on): void {
        $this->switchGames($on);
        self::assertTrue(Install::install(false, new BufferedOutput()));
        $this->switchGames($on);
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
