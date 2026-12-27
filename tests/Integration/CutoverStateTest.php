<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Cli\Commands\Games\CutoverCommand;
use App\Cli\Commands\Games\DeduplicateCommand;
use App\Cli\Commands\Regression\UpdateRegressionModelsCommand;
use App\Core\App;
use App\CQRS\CommandHandlers\ImportResultFileCommandHandler;
use App\CQRS\Commands\ImportResultFileCommand;
use App\DataObjects\Import\ResultFileImportStatus;
use App\Game\Application\Cutover\ArenaModeMapping;
use App\Game\Application\Cutover\CutoverBaseline;
use App\Game\Application\Cutover\CutoverPreflight;
use App\Game\Application\Cutover\CutoverState;
use App\Game\Application\Cutover\ResultFiles;
use App\Game\Application\GameMigration;
use App\Game\Application\GameMigrationOptions;
use App\Game\Infrastructure\MigrationLock;
use App\Services\ResultFileImportStateRepository;
use App\Services\ResultFileVersionFactory;
use Closure;
use DateTimeImmutable;
use Lsr\Db\DB;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\DeathOwnTable;
use Lsr\LgDomain\Migration\NoLegacyModeMapping;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Redis;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
use Tests\Support\CutoverScenario;

/**
 * When a moved database stays verified, when it stops being so, and how a repeated `games:cutover` gets it verified
 * again. Runs on a `_test` database only.
 */
final class CutoverStateTest extends TestCase
{
    use CutoverScenario;

    #[Test]
    public function second_copies_are_not_deleted_from_the_old_tables_of_a_moved_database(): void {
        self::assertSame(Command::SUCCESS, $this->cutover()->getStatusCode());
        // A database that holds a game twice, as some old ones do
        DB::getConnection()->connection->nativeQuery('ALTER TABLE evo6_games DROP INDEX `start`');
        try {
            $this->copyLegacyGame('evo6', 'SECOND1');
            foreach ([true, false] as $switch) {
                $this->switchGames($switch);
                $tester = $this->run_(DeduplicateCommand::class, 'games:deduplicate');

                self::assertNotSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
                self::assertSame(2, $this->count_('evo6_games'));
            }
        } finally {
            DB::delete('evo6_games', ['[code] = %s', 'SECOND1']);
            DB::getConnection()->connection->nativeQuery('ALTER TABLE evo6_games ADD UNIQUE KEY `start` (`start`)');
        }
        self::assertTrue(new CutoverState(DB::getConnection())->verified());
    }

    /** @return iterable<string, array{Closure(): void, string, mixed}> */
    public static function oldVersionEdits(): iterable {
        yield 'mode' => [
            static function (): void {
                DB::query('UPDATE [evo5_games] SET [mode_name] = %s, [id_mode] = NULL', 'Changed by hand');
            },
            "SELECT [mode_name] FROM [games] WHERE [system] = 'evo5'",
            'Changed by hand',
        ];
        yield 'score' => [
            static function (): void {
                DB::query('UPDATE [evo5_players] SET [score] = 12345');
            },
            "SELECT MAX([score]) FROM [game_players] WHERE [system] = 'evo5'",
            12345,
        ];
        yield 'group' => [
            static function (): void {
                DB::insert('game_groups', ['id_group' => 77, 'name' => 'Set by the old version', 'created_at' => new DateTimeImmutable()]);
                DB::query('UPDATE [evo5_games] SET [id_group] = 77');
            },
            "SELECT [group_id] FROM [games] WHERE [system] = 'evo5'",
            77,
        ];
        yield 'file read again' => [
            static function (): void {
                // The same file, the same time: only what another parser reads of it differs
                DB::query('UPDATE [evo5_players] SET [shots] = 4321');
            },
            "SELECT MAX([shots]) FROM [game_players] WHERE [system] = 'evo5'",
            4321,
        ];
    }

    /** @param Closure(): void $edit */
    #[Test]
    #[DataProvider('oldVersionEdits')]
    public function what_the_old_version_changes_while_the_switch_is_off_is_moved_again(Closure $edit, string $query, mixed $expected): void {
        try {
            self::assertSame(Command::SUCCESS, $this->cutover()->getStatusCode());
            $this->restart(true);
            self::assertTrue(new CutoverState(DB::getConnection())->verified());

            $this->restart(false);
            $edit();
            $this->restart(true);

            self::assertFalse(new CutoverState(DB::getConnection())->verified());
            $again = $this->cutover();
            self::assertSame(Command::SUCCESS, $again->getStatusCode(), $again->getDisplay());
            self::assertEquals($expected, DB::query($query)->fetchSingle(false));
            self::assertTrue(new CutoverState(DB::getConnection())->verified());
        } finally {
            DB::delete('game_groups', ['[id_group] = %i', 77]);
        }
    }

    #[Test]
    public function what_the_new_version_deletes_beside_the_games_keeps_the_database_verified(): void {
        DB::insert('game_groups', ['id_group' => 78, 'name' => 'Deleted later', 'created_at' => new DateTimeImmutable()]);
        DB::query('UPDATE [evo5_games] SET [id_group] = 78');
        self::assertSame(Command::SUCCESS, $this->cutover()->getStatusCode());
        $this->restart(true);
        // The foreign key takes the group off the old row too
        DB::delete('game_groups', ['[id_group] = %i', 78]);

        $this->restart(false);
        $this->restart(true);

        self::assertTrue(new CutoverState(DB::getConnection())->verified());
    }

    #[Test]
    public function a_song_and_a_mode_deleted_with_the_switch_off_do_not_block_the_next_move(): void {
        DB::insert('music', ['id_music' => 81, 'name' => 'Deleted later']);
        DB::insert('game_modes', ['id_mode' => 81, 'name' => 'Ours', 'systems' => 'evo5']);
        DB::query('UPDATE [evo5_games] SET [id_music] = 81, [id_mode] = 81');
        try {
            self::assertSame(Command::SUCCESS, $this->cutover()->getStatusCode());
            $this->restart(true);
            $this->restart(false);
            DB::delete('music', ['[id_music] = %i', 81]);
            DB::delete('game_modes', ['[id_mode] = %i', 81]);
            $this->restart(true);

            $again = $this->cutover();

            self::assertSame(Command::SUCCESS, $again->getStatusCode(), $again->getDisplay());
        } finally {
            DB::delete('music', ['[id_music] = %i', 81]);
            DB::delete('game_modes', ['[id_mode] = %i', 81]);
        }
    }

    #[Test]
    public function a_repeated_move_does_not_overwrite_a_game_edited_in_the_new_version(): void {
        self::assertSame(Command::SUCCESS, $this->cutover()->getStatusCode());
        $this->restart(true);
        DB::query('UPDATE [game_players] SET [score] = 999 WHERE [system] = %s', 'evo5');
        $this->restart(false);
        DB::query('UPDATE [evo5_players] SET [score] = 111');
        $this->restart(true);

        $again = $this->cutover();

        self::assertSame(2, $again->getStatusCode(), $again->getDisplay());
        self::assertEquals(999, DB::query('SELECT MAX([score]) FROM [game_players] WHERE [system] = %s', 'evo5')->fetchSingle(false));
        self::assertFalse(new CutoverState(DB::getConnection())->verified());
    }

    /** The short lock of the scan can run out in a long step: a scan of the running application may have taken it. */
    #[Test]
    public function a_move_that_loses_the_lock_of_the_scan_stops_unverified(): void {
        $locks = new LockFactory(new class implements PersistingStoreInterface {
            private int $saved = 0;

            public function save(Key $key): void {
                if (++$this->saved > 1) {
                    throw new LockConflictedException();
                }
            }

            public function delete(Key $key): void {
            }

            public function exists(Key $key): bool {
                return false;
            }

            public function putOffExpiration(Key $key, float $ttl): void {
            }
        });
        $command = App::getContainer()->createInstance(CutoverCommand::class, ['locks' => $locks]);
        assert($command instanceof CutoverCommand);
        $tester = new CommandTester($command);

        $exit = $tester->execute(
            ['--mode-mapping' => $this->dir . '/modes.json', '--accept-unmapped' => true, '--without-result-files' => true, '--lang' => 'en'],
        );

        self::assertSame(2, $exit, $tester->getDisplay());
        self::assertNull(new CutoverState(DB::getConnection())->record());
    }

    /** @return iterable<string, array{bool, string, int}> Whether the old game had a number, what is done to it, the exit */
    public static function numberChanges(): iterable {
        yield 'another number chosen' => [true, 'UPDATE [game_legacy_modes] SET [mode_id] = %i WHERE [game_id] = %i', 2];
        yield 'a number given to a game without one' => [false, 'INSERT INTO [game_legacy_modes] ([mode_id], [game_id]) VALUES (%i, %i)', 2];
        // What the foreign key does when the mode is deleted
        yield 'the number gone with its mode' => [true, 'DELETE FROM [game_legacy_modes] WHERE %i > 0 AND [game_id] = %i', 0];
    }

    #[Test]
    #[DataProvider('numberChanges')]
    public function a_repeated_move_keeps_a_mode_number_the_staff_chose(bool $numbered, string $change, int $expected): void {
        [$first, $second] = DB::query('SELECT [id_mode] FROM [game_modes] ORDER BY [id_mode] LIMIT 2')->fetchPairs();
        DB::query('UPDATE [evo5_games] SET [id_mode] = %in', $numbered ? [$first] : [null]);
        self::assertSame(Command::SUCCESS, $this->cutover()->getStatusCode());
        $this->restart(true);
        $game = DB::query('SELECT [id] FROM [games] WHERE [system] = %s', 'evo5')->fetchSingle(false);
        DB::query($change, (int) $second, (int) $game);
        $number = DB::query('SELECT [mode_id] FROM [game_legacy_modes] WHERE [game_id] = %i', $game)->fetchSingle(false);
        $this->restart(false);
        DB::query('UPDATE [evo5_players] SET [score] = 111');
        $this->restart(true);

        $again = $this->cutover();

        self::assertSame($expected, $again->getStatusCode(), $again->getDisplay());
        if ($expected !== Command::SUCCESS) {
            self::assertSame($number, DB::query('SELECT [mode_id] FROM [game_legacy_modes] WHERE [game_id] = %i', $game)->fetchSingle(false));
        }
    }

    /** @return iterable<string, array{string}> */
    public static function changedInputs(): iterable {
        yield 'mode mapping' => ['mapping'];
        yield 'deathOwn table' => ['deathOwn'];
    }

    #[Test]
    #[DataProvider('changedInputs')]
    public function games_moved_with_another_mapping_or_death_own_table_are_moved_again(string $input): void {
        // An old writer stored hitOwn as deathOwn: only the table knows the value
        DB::query('UPDATE [evo5_games] SET [scoring_death_own] = [scoring_hit_own]');
        $title = (string) DB::query('SELECT [mode_name] FROM [evo5_games]')->fetchSingle(false);
        $start = (string) DB::query('SELECT DATE_FORMAT([start], %s) FROM [evo5_games]', '%Y-%m-%d')->fetchSingle(false);
        $deathOwn = [['system' => 'evo5', 'mode' => $title, 'value' => -7, 'from' => $start, 'to' => $start]];
        file_put_contents($this->dir . '/death-own.json', json_encode($deathOwn, JSON_THROW_ON_ERROR));
        // A run that stopped had moved the games with other inputs
        $this->moveAsAStoppedRun(
            new GameMigrationOptions(
                new NoLegacyModeMapping(),
                write: true,
                deathOwn: DeathOwnTable::fromArray([['system' => 'evo5', 'mode' => $title, 'value' => -3]]),
            ),
        );
        if ($input === 'mapping') {
            file_put_contents($this->dir . '/modes.json', json_encode(['byTitle' => [$title => ['tdm', null]]], JSON_THROW_ON_ERROR));
        }

        $cutover = $this->cutover(['--death-own' => $this->dir . '/death-own.json']);

        self::assertSame(Command::SUCCESS, $cutover->getStatusCode(), $cutover->getDisplay());
        self::assertEquals(-7, DB::query("SELECT [s.scoring_death_own] FROM [game_settings_evo5] [s]")->fetchSingle(false));
        if ($input === 'mapping') {
            self::assertSame('tdm', DB::query("SELECT [mode_code] FROM [games] WHERE [system] = 'evo5'")->fetchSingle(false));
        }
    }

    #[Test]
    public function a_database_loaded_under_a_running_process_is_not_taken_for_a_new_one(): void {
        DB::delete('evo5_games', ['1 = 1']);
        DB::delete('evo6_games', ['1 = 1']);
        $state = new CutoverState(DB::getConnection());
        $state->assertVerified();

        // A dump of an arena loaded into the database
        DB::insert('evo5_games', ['code' => 'LOADED1', 'start' => new DateTimeImmutable()]);

        $this->expectExceptionMessage('games:cutover');
        $state->assertVerified();
    }

    /**
     * The checksum is of what is stored: MariaDB's CHECKSUM TABLE takes in whatever a virtual column left in the
     * table's buffer, so that reading a row changed it, and the move said somebody had written into the old tables.
     * A new installation has such a column (`kd` of the players), an old one does not.
     */
    #[Test]
    public function a_virtual_column_is_no_part_of_the_checksum_of_the_old_tables(): void {
        $state = new CutoverState(DB::getConnection());
        $before = $state->content();
        $native = DB::getConnection()->connection;
        $native->nativeQuery('ALTER TABLE evo6_players ADD `kd` decimal(11,4) GENERATED ALWAYS AS (`hits` / `deaths`) VIRTUAL');
        try {
            DB::query('SELECT [id_player], [kd] FROM [evo6_players] FOR UPDATE')->fetchAll();

            self::assertSame($before, $state->content());
        } finally {
            $native->nativeQuery('ALTER TABLE evo6_players DROP COLUMN `kd`');
        }
    }

    #[Test]
    public function the_mapping_kept_for_the_import_is_the_one_the_games_were_moved_with(): void {
        $moved = (string) file_get_contents($this->dir . '/modes.json');
        $redis = App::getServiceByType(Redis::class);
        self::assertInstanceOf(Redis::class, $redis);
        $lock = new class extends Redis {
            public ?Closure $beforeLock = null;

            public function set(string $key, mixed $value, mixed $options = null): Redis | string | bool {
                if ($key === 'games-migrate:lock' && $this->beforeLock !== null) {
                    [$first, $this->beforeLock] = [$this->beforeLock, null];
                    $first();
                }

                return parent::set($key, $value, $options);
            }
        };
        $lock->connect($redis->getHost(), $redis->getPort());
        // Somebody saves the file again after it was checked
        $lock->beforeLock = fn () => file_put_contents($this->dir . '/modes.json', '{"byTitle": {"another title": ["tdm", null]}}');
        $command = App::getContainer()->createInstance(CutoverCommand::class, ['lock' => new MigrationLock($lock)]);
        assert($command instanceof CutoverCommand);
        $tester = new CommandTester($command);

        $exit = $tester->execute(
            ['--mode-mapping' => $this->dir . '/modes.json', '--accept-unmapped' => true, '--without-result-files' => true, '--lang' => 'en'],
        );

        self::assertSame(Command::SUCCESS, $exit, $tester->getDisplay());
        self::assertSame($moved, file_get_contents(CutoverPreflight::MAPPING));
    }

    #[Test]
    public function a_run_that_waited_for_another_does_not_move_again(): void {
        $redis = App::getServiceByType(Redis::class);
        self::assertInstanceOf(Redis::class, $redis);
        $lock = new class extends Redis {
            public ?Closure $beforeLock = null;

            public function set(string $key, mixed $value, mixed $options = null): Redis | string | bool {
                if ($key === 'games-migrate:lock' && $this->beforeLock !== null) {
                    [$first, $this->beforeLock] = [$this->beforeLock, null];
                    $first();
                }

                return parent::set($key, $value, $options);
            }
        };
        $lock->connect($redis->getHost(), $redis->getPort());
        // The other run finishes between this one's look at the record and its taking of the lock
        $lock->beforeLock = fn () => self::assertSame(Command::SUCCESS, $this->cutover()->getStatusCode());
        $command = App::getContainer()->createInstance(CutoverCommand::class, ['lock' => new MigrationLock($lock)]);
        assert($command instanceof CutoverCommand);
        $tester = new CommandTester($command);

        $exit = $tester->execute(
            ['--mode-mapping' => $this->dir . '/modes.json', '--accept-unmapped' => true, '--without-result-files' => true, '--lang' => 'en'],
        );

        self::assertSame(Command::SUCCESS, $exit, $tester->getDisplay());
        self::assertStringContainsString('already', $tester->getDisplay());
    }

    #[Test]
    public function a_queued_import_waits_for_the_move_without_using_an_attempt(): void {
        $file = $this->dir . '/0001.game';
        copy(self::FIXTURES . self::PLAYED, $file);
        $version = new ResultFileVersionFactory()->fromFile($file);
        $repository = App::getServiceByType(ResultFileImportStateRepository::class);
        self::assertNotNull($repository);
        DB::delete(ResultFileImportStateRepository::TABLE, ['[path_hash] = %s', $version->pathHash]);
        $repository->saveSeen($version, 'evo5', ResultFileImportStatus::QUEUED, new DateTimeImmutable());
        $this->switchGames(true);
        $handler = App::getContainer()->createInstance(ImportResultFileCommandHandler::class);
        assert($handler instanceof ImportResultFileCommandHandler);

        try {
            $result = $handler->handle(
                new ImportResultFileCommand(
                    path: $version->path,
                    pathHash: $version->pathHash,
                    system: 'evo5',
                    mtime: $version->mtime,
                    size: $version->size,
                    contentHash: $version->contentHash,
                    version: $version->version,
                ),
            );

            self::assertSame(ResultFileImportStatus::SKIPPED, $result->status, (string) $result->error);
            $state = $repository->findByPathHash($version->pathHash);
            self::assertNotNull($state);
            self::assertSame(0, $state->attempts);
            self::assertSame(ResultFileImportStatus::QUEUED, $state->status);
        } finally {
            DB::delete(ResultFileImportStateRepository::TABLE, ['[path_hash] = %s', $version->pathHash]);
        }
    }

    #[Test]
    public function the_regression_models_are_not_trained_on_a_part_of_the_games(): void {
        $this->switchGames(true);

        $tester = $this->run_(UpdateRegressionModelsCommand::class, 'regression:update');

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('games:cutover', $tester->getDisplay());
        self::assertStringNotContainsString('model', str_replace('regression models', '', $tester->getDisplay()));
    }

    #[Test]
    public function a_refused_move_leaves_the_proposed_mapping_to_fill_in(): void {
        DB::query('UPDATE [evo5_games] SET [mode_name] = %s, [id_mode] = NULL', 'Something of our own');
        DB::query('UPDATE [evo6_games] SET [mode_name] = %s, [id_mode] = NULL', 'Something of our own');
        @unlink(CutoverPreflight::MAPPING);
        $command = App::getServiceByType(CutoverCommand::class);
        self::assertNotNull($command);
        $tester = new CommandTester($command);

        self::assertSame(2, $tester->execute(['--without-result-files' => true]), $tester->getDisplay());

        self::assertFileExists(CutoverPreflight::MAPPING);
        $proposal = json_decode((string) file_get_contents(CutoverPreflight::MAPPING), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($proposal);
        self::assertArrayHasKey('byTitle', $proposal);
    }

    #[Test]
    public function a_deathmatch_named_solo_is_proposed_as_a_solo_one(): void {
        DB::query("UPDATE [evo5_games] SET [mode_name] = 'DM solo', [id_mode] = NULL, [game_type] = 'TEAM'");

        $proposal = new ArenaModeMapping(DB::getConnection())->propose();

        self::assertSame(['dm', null], $proposal['byTitle']['DM solo'] ?? null);
    }

    #[Test]
    public function the_result_folder_of_a_system_is_known_by_its_type(): void {
        DB::insert('systems', ['name' => 'Big arena', 'type' => 'evo6', 'results_dir' => $this->dir, 'active' => 1]);
        $id = DB::getInsertId();
        try {
            $folders = new ResultFiles(DB::getConnection())->folders();

            self::assertSame(System::Evo6, $folders[realpath($this->dir) . '/']['system'] ?? null);
        } finally {
            DB::delete('systems', ['[id_system] = %i', $id]);
        }
    }

    #[Test]
    public function an_unreadable_result_folder_does_not_stop_a_move_without_result_files(): void {
        $folder = $this->dir . '/closed';
        mkdir($folder, 0o000);
        if (is_readable($folder)) {
            rmdir($folder);
            self::markTestSkipped('The user of the tests reads every folder.');
        }
        DB::insert('systems', ['name' => 'Closed', 'type' => 'evo5', 'results_dir' => $folder, 'active' => 1]);
        $id = DB::getInsertId();
        try {
            self::assertSame(2, $this->cutover(['--check' => true, '--without-result-files' => false])->getStatusCode());
            $check = $this->cutover(['--check' => true]);
            self::assertSame(Command::SUCCESS, $check->getStatusCode(), $check->getDisplay());
        } finally {
            DB::delete('systems', ['[id_system] = %i', $id]);
            rmdir($folder);
        }
    }

    #[Test]
    public function the_copy_of_the_staffs_data_is_taken_once(): void {
        $this->restart(false);
        DB::insert('game_groups', ['id_group' => 79, 'name' => 'Entered before the move', 'created_at' => new DateTimeImmutable()]);
        try {
            self::assertSame(Command::SUCCESS, $this->cutover()->getStatusCode());
            $changes = App::getServiceByType(CutoverBaseline::class)?->changes();

            self::assertSame(['Entered before the move'], $changes['game_groups']['new'] ?? null);
        } finally {
            DB::delete('game_groups', ['[id_group] = %i', 79]);
        }
    }

    /** `import_time` is the application's local time; the database's clock is UTC in the containers. */
    #[Test]
    public function an_import_is_running_only_shortly_after_it_on_the_applications_clock(): void {
        DB::query('UPDATE [evo5_games] SET [import_time] = %dt', new DateTimeImmutable('-10 minutes'));
        $later = $this->cutover(['--check' => true]);
        self::assertSame(Command::SUCCESS, $later->getStatusCode(), $later->getDisplay());

        DB::query('UPDATE [evo5_games] SET [import_time] = %dt', new DateTimeImmutable('-1 minute'));
        self::assertSame(2, $this->cutover(['--check' => true])->getStatusCode());
    }

    #[Test]
    public function reading_the_result_files_keeps_the_lock_of_the_move_alive(): void {
        copy(self::FIXTURES . self::PLAYED, $this->dir . '/0001.game');
        copy(self::FIXTURES . self::PLAYED, $this->dir . '/0002.game');
        DB::insert('systems', ['name' => 'Heartbeat', 'type' => 'evo5', 'results_dir' => $this->dir, 'active' => 1]);
        $id = DB::getInsertId();
        try {
            $beats = 0;
            $found = new ResultFiles(DB::getConnection())->deathOwn(function () use (&$beats): void {
                $beats++;
            });

            self::assertGreaterThanOrEqual(2, $found['files']);
            self::assertGreaterThanOrEqual($found['files'], $beats);
        } finally {
            DB::delete('systems', ['[id_system] = %i', $id]);
        }
    }

    #[Test]
    public function the_installer_cannot_outlast_the_lock_of_the_move(): void {
        $redis = App::getServiceByType(Redis::class);
        self::assertInstanceOf(Redis::class, $redis);
        $lock = new class extends Redis {
            /** @var list<int> How long each renewal of the lock was for */
            public array $renewals = [];

            public function eval(string $script, array $args = [], int $num_keys = 0): mixed {
                if (isset($args[2])) {
                    $this->renewals[] = (int) $args[2];
                }

                return parent::eval($script, $args, $num_keys);
            }
        };
        $lock->connect($redis->getHost(), $redis->getPort());
        $command = App::getContainer()->createInstance(CutoverCommand::class, ['lock' => new MigrationLock($lock)]);
        assert($command instanceof CutoverCommand);

        $exit = new CommandTester($command)->execute(
            ['--mode-mapping' => $this->dir . '/modes.json', '--accept-unmapped' => true, '--without-result-files' => true],
        );

        self::assertSame(Command::SUCCESS, $exit);
        // Long while the installer runs, short again after it
        self::assertNotSame([], $lock->renewals);
        self::assertGreaterThanOrEqual(1800, $lock->renewals[0]);
        self::assertContains(MigrationLock::TTL, $lock->renewals);
    }

    /** A second row of the stored game under another code, as the old application left some. */
    private function copyLegacyGame(string $system, string $code): void {
        $columns = [];
        foreach (DB::query('SHOW COLUMNS FROM %n', $system . '_games')->fetchAll() as $column) {
            $name = (string) $column->Field;
            if ($name !== 'id_game' && $name !== 'code' && ! str_contains((string) $column->Extra, 'GENERATED')) {
                $columns[] = '`' . $name . '`';
            }
        }
        $list = implode(', ', $columns);
        DB::getConnection()->connection->nativeQuery(
            "INSERT INTO {$system}_games (`code`, {$list}) SELECT '{$code}', {$list} FROM {$system}_games LIMIT 1",
        );
    }

    private function moveAsAStoppedRun(GameMigrationOptions $options): void {
        $migration = App::getServiceByType(GameMigration::class);
        self::assertNotNull($migration);
        foreach ([System::Evo5, System::Evo6] as $system) {
            $migration->backfill($migration->source($system), $options);
        }
    }

    /** @param class-string<Command> $class */
    private function run_(string $class, string $name): ApplicationTester {
        $command = App::getContainer()->createInstance($class);
        assert($command instanceof Command);
        $application = new Application();
        $application->setAutoExit(false);
        $application->addCommand($command);
        $tester = new ApplicationTester($application);
        $tester->run(['command' => $name]);

        return $tester;
    }
}
