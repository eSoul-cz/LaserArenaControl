<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Core\Info;
use App\Core\Telemetry\Telemetry;
use App\Game\Application\Cutover\CutoverPreflight;
use App\Game\Application\Cutover\CutoverState;
use App\Game\Application\Edit\HandModes;
use App\Game\Application\ParsedScores;
use App\Game\Application\StaffChoices;
use App\Game\Application\UnifiedImport;
use App\GameModels\Factory\GameModeFactory;
use App\GameModels\Game\GameModes\AbstractMode;
use App\GameModels\Game\Lasermaxx\Game as LaserMaxxGame;
use App\Install\Install;
use App\Models\MusicMode;
use App\Services\ResultFileImporter;
use Lsr\Db\DB;
use Lsr\Lg\Results\AbstractResultsParser;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\CutoverScenario;

/**
 * Faults the rehearsals of a move on the production images found. Runs on a `_test` database only.
 */
final class CutoverRehearsalTest extends TestCase
{
    use CutoverScenario;

    private const int MODE = 9101;
    private const string TITLE = 'ZZ-Survivors';

    #[Test]
    public function the_installer_reads_the_version_of_the_schema_from_the_database_not_from_a_cache(): void {
        self::assertTrue(Install::install(false, new BufferedOutput()));
        $current = (array) Info::get('db_version', []);
        self::assertArrayHasKey('result_file_imports', $current);
        // An older copy loaded into the database while the cache still holds the newer versions
        Info::set('db_version', ['result_file_imports' => '0.0'] + $current);
        $older = DB::query('SELECT [value] FROM [page_info] WHERE [key] = %s', 'db_version')->fetchSingle(false);
        Info::set('db_version', $current);
        DB::query('UPDATE [page_info] SET [value] = %s WHERE [key] = %s', $older, 'db_version');
        $this->dropImportColumns();
        try {
            self::assertTrue(Install::install(false, new BufferedOutput()));

            self::assertSame(['content', 'retry_at'], $this->importColumns());
        } finally {
            $this->addImportColumns();
        }
    }

    #[Test]
    public function a_database_that_lacks_a_column_the_application_reads_is_not_verified(): void {
        self::assertTrue(Install::install(false, new BufferedOutput()));
        // Recorded as applied, so the installer adds it no more
        $this->dropImportColumns();
        try {
            $cutover = $this->cutover();

            self::assertSame(2, $cutover->getStatusCode(), $cutover->getDisplay());
            self::assertStringContainsString('result_file_imports.retry_at', $cutover->getDisplay());
            // Loading the copy again would not add them: the advice leads to the old version and to the reason
            self::assertStringContainsString('logs/db-', $cutover->getDisplay());
            self::assertNull(new CutoverState(DB::getConnection())->record());
        } finally {
            $this->addImportColumns();
        }
    }

    /** The parser's lookup of a song is answered from a cache that may still hold a deleted one. */
    #[Test]
    public function a_file_that_names_a_deleted_song_is_imported_without_it(): void {
        DB::insert(MusicMode::TABLE, ['id_music' => 999, 'name' => 'Deleted']);
        $parsed = App::getService('result.parser.evo5');
        self::assertInstanceOf(AbstractResultsParser::class, $parsed);
        $parsed->setSource('0001.game', (string) file_get_contents(self::FIXTURES . self::PLAYED), 1_766_000_000);
        $game = $parsed->parse();
        self::assertInstanceOf(LaserMaxxGame::class, $game);
        $game->music = MusicMode::get(999);
        DB::delete(MusicMode::TABLE, ['[id_music] = %i', 999]);
        $parser = $this->createStub(AbstractResultsParser::class);
        $parser->method('parse')->willReturn($game);
        $importer = App::getServiceByType(ResultFileImporter::class);
        self::assertNotNull($importer);

        $read = $importer->parse($parser, 'evo5', $this->dir . '/0001.game', Telemetry::logger(LOG_DIR, 'test'));

        self::assertNull($read->music);
    }

    /**
     * A worker that started before the move reads the mapping the move wrote: an arena's own survival mode, mapped by its
     * number, gives the bonus at the import.
     */
    #[Test]
    public function a_worker_started_before_the_move_counts_the_bonus_of_an_own_survival_mode(): void {
        @unlink(CutoverPreflight::MAPPING);
        DB::insert(AbstractMode::TABLE, ['id_mode' => self::MODE, 'name' => 'Our survivors', 'type' => 'TEAM', 'systems' => 'evo5']);
        DB::insert('game_modes-names', ['id_mode' => self::MODE, 'sysName' => self::TITLE]);
        GameModeFactory::clearStaticCache();
        try {
            file_put_contents($this->dir . '/modes.json', '{"byId": {"' . self::MODE . '": ["survival-team", null]}}');
            $worker = $this->workerWithTheSwitchOn();
            $cutover = $this->cutover();
            self::assertSame(0, $cutover->getStatusCode(), $cutover->getDisplay());

            $parser = App::getService('result.parser.evo5');
            self::assertInstanceOf(AbstractResultsParser::class, $parser);
            $content = preg_replace('/^STYLE\{[^,}]*/m', 'STYLE{' . self::TITLE, (string) file_get_contents(self::FIXTURES . self::PLAYED));
            self::assertIsString($content);
            $parser->setSource('0001.game', $content, 1_766_000_000);
            $game = $parser->parse();
            self::assertInstanceOf(LaserMaxxGame::class, $game);
            $worker->store($game);

            $bonuses = DB::query(
                'SELECT DISTINCT [s.score_bonus] FROM [game_player_stats_evo5] [s] JOIN [game_players] [p] ON [p.id] = [s.player_id]
                 JOIN [games] [g] ON [g.id] = [p.game_id] WHERE [g.code] = %s',
                $game->code,
            )->fetchAll();
            self::assertSame([1000], array_map(static fn ($row): int => (int) $row->score_bonus, array_values($bonuses)));
        } finally {
            DB::delete('game_modes-names', ['id_mode = %i', self::MODE]);
            DB::delete(AbstractMode::TABLE, ['id_mode = %i', self::MODE]);
            GameModeFactory::clearStaticCache();
        }
    }

    /** The import of a process whose container was compiled with the switch on, before any mapping file existed. */
    private function workerWithTheSwitchOn(): UnifiedImport {
        $before = getenv('LAC_UNIFIED_GAMES');
        putenv('LAC_UNIFIED_GAMES=true');
        try {
            $config = require ROOT . 'config/di/environment.php';
        } finally {
            putenv($before === false ? 'LAC_UNIFIED_GAMES' : 'LAC_UNIFIED_GAMES=' . $before);
        }
        $path = $config['parameters']['modeSnapshot']['mappingFile'] ?? '';
        $this->switchGames(true);
        $container = App::getContainer();
        foreach ([HandModes::class, ParsedScores::class, StaffChoices::class, UnifiedImport::class] as $type) {
            foreach ($container->findByType($type) as $name) {
                $container->removeService($name);
            }
        }
        $container->addService('game.handModes', $container->createInstance(HandModes::class, ['logger' => App::getService('domainImport.logger'), 'mappingFile' => $path]));
        $import = $container->createInstance(UnifiedImport::class, ['logger' => App::getService('domainImport.logger'), 'mappingFile' => $path]);
        assert($import instanceof UnifiedImport);

        return $import;
    }

    private function dropImportColumns(): void {
        DB::getConnection()->connection->nativeQuery('ALTER TABLE result_file_imports DROP COLUMN retry_at, DROP COLUMN content');
    }

    private function addImportColumns(): void {
        DB::getConnection()->connection->nativeQuery(
            'ALTER TABLE result_file_imports ADD COLUMN IF NOT EXISTS retry_at datetime DEFAULT NULL, ADD COLUMN IF NOT EXISTS content mediumblob DEFAULT NULL',
        );
    }

    /** @return list<string> */
    private function importColumns(): array {
        $columns = array_map(
            static fn ($row): string => (string) $row->c,
            array_values(DB::query(
                "SELECT [column_name] AS [c] FROM [information_schema.columns] WHERE [table_schema] = DATABASE()
                 AND [table_name] = 'result_file_imports' AND [column_name] IN ('retry_at', 'content') ORDER BY [column_name]",
            )->fetchAll()),
        );

        return $columns;
    }
}
