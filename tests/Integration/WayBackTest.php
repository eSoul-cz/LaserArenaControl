<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Cli\Commands\Games\ImportGameCommand;
use App\Cli\Commands\Games\WayBackCommand;
use App\Core\App;
use App\Game\Application\Cutover\CutoverBaseline;
use App\Game\Application\Cutover\CutoverState;
use App\Game\Application\UnifiedImport;
use App\Services\FeatureConfig;
use App\Services\GameSaver;
use App\Services\LaserLiga\LigaApi;
use DateTimeImmutable;
use Dibi\Connection;
use Lsr\Db\DB;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Spiral\RoadRunner\Metrics\Metrics;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Support\CutoverScenario;
use Tests\Support\LigaStub;

/**
 * What `games:way-back` gives the old version and what it tells staff to enter again. Runs on a `_test` database only.
 */
final class WayBackTest extends TestCase
{
    use CutoverScenario;

    private const array FIXTURE_TABLES = [
        'tournament_game_teams', 'tournament_games', 'tournament_teams', 'tournaments', 'price_groups', 'session_groups', 'game_groups',
    ];

    #[Test]
    public function nothing_is_listed_when_nobody_entered_anything(): void {
        // The new version looked at the copy before the games were moved
        $this->restart(false);
        $this->moveAndSwitchOn();

        $back = $this->wayBack();

        self::assertStringContainsString('Nobody has entered or changed anything', $back->getDisplay());
        // A database that has every game gets none twice
        $games = $this->count_('evo5_games') + $this->count_('evo6_games');
        $this->runWayBackSql();
        self::assertSame($games, $this->count_('evo5_games') + $this->count_('evo6_games'));
    }

    #[Test]
    public function people_teams_payments_and_prepared_games_of_the_new_groups_are_listed(): void {
        $this->moveAndSwitchOn();
        $now = new DateTimeImmutable('2026-12-05 14:30:00');
        $this->insert('game_groups', ['id_group' => 901, 'name' => 'Oslava']);
        $this->insert('session_groups', ['id' => 901, 'name' => 'Oslava', 'active' => 1, 'created_at' => $now]);
        $this->insert('roster_members', ['id' => 901, 'session_group_id' => 901, 'name' => 'Kuba']);
        $this->insert('session_people', ['member_id' => 901, 'group_id' => 901, 'added_at' => $now]);
        $this->insert('session_teams', ['group_id' => 901, 'name' => 'Draci', 'color' => 1]);
        $this->insert('session_payments', ['member_id' => 901, 'paid_at' => $now]);
        $this->insert('session_queue', ['group_id' => 901, 'origin' => 'people', 'sides' => '[]', 'created_at' => $now]);

        $output = $this->wayBack()->getDisplay();

        // The person, their team, what they paid and the game prepared for the group
        foreach (['Kuba', 'Draci (Oslava)', 'Kuba (Oslava)', 'Oslava 2026-12-05 14:30'] as $entry) {
            self::assertStringContainsString($entry, $output);
        }
    }

    #[Test]
    public function tournament_results_pairings_and_points_entered_by_hand_are_listed(): void {
        $this->insert('tournaments', ['id_tournament' => 901, 'name' => 'Cup', 'start' => new DateTimeImmutable('2026-12-01 10:00:00')]);
        $this->insert('tournament_teams', ['id_team' => 901, 'id_tournament' => 901, 'name' => 'Red Devils']);
        $this->insert('tournament_teams', ['id_team' => 902, 'id_tournament' => 901, 'name' => 'Blue Sharks']);
        $this->insert('tournament_games', ['id_game' => 901, 'id_tournament' => 901, 'start' => new DateTimeImmutable('2026-12-02 11:00:00')]);
        $this->insert('tournament_games', ['id_game' => 902, 'id_tournament' => 901, 'start' => new DateTimeImmutable('2026-12-03 12:00:00')]);
        $this->insert('tournament_game_teams', ['id_game_team' => 901, 'id_game' => 901, 'key' => 0, 'id_team' => 901]);
        $this->moveAndSwitchOn();

        // A result typed for a match without a game, a match paired by hand, and points typed for a team
        DB::query('UPDATE [tournament_game_teams] SET [score] = 1500, [points] = 3 WHERE [id_game_team] = 901');
        DB::query('UPDATE [tournament_games] SET [code] = %s WHERE [id_game] = 902', $this->movedCode('evo5'));
        DB::query('UPDATE [tournament_teams] SET [points] = 42 WHERE [id_team] = 902');
        $output = $this->wayBack()->getDisplay();

        self::assertStringContainsString('2026-12-02 11:00:00 Red Devils', $output);
        self::assertStringContainsString('2026-12-03 12:00:00', $output);
        self::assertStringContainsString('Blue Sharks', $output);
    }

    #[Test]
    public function a_match_the_move_itself_points_to_the_kept_copy_is_not_listed(): void {
        $this->insert('tournaments', ['id_tournament' => 901, 'name' => 'Cup', 'start' => new DateTimeImmutable('2026-12-01 10:00:00')]);
        $this->insert('tournament_games', ['id_game' => 901, 'id_tournament' => 901, 'start' => new DateTimeImmutable('2026-12-02 11:00:00'), 'code' => 'SECOND1']);
        // Old databases hold games twice: their index of the start is not unique
        $native = DB::getConnection()->connection;
        $native->nativeQuery('ALTER TABLE evo6_games DROP INDEX `start`, ADD INDEX `start` (`start`)');
        try {
            $this->copyGame('evo6', 'SECOND1');
            $this->moveAndSwitchOn();

            $output = $this->wayBack()->getDisplay();

            self::assertSame($this->movedCode('evo6'), DB::query('SELECT [code] FROM [tournament_games] WHERE [id_game] = 901')->fetchSingle(false));
            self::assertStringContainsString('Nobody has entered or changed anything', $output);
        } finally {
            DB::delete('evo6_games', ['1 = 1']);
            $native->nativeQuery('ALTER TABLE evo6_games DROP INDEX `start`, ADD UNIQUE INDEX `start` (`start`)');
        }
    }

    #[Test]
    public function a_match_entered_again_between_the_copy_and_the_move_stays_listed_when_the_move_repoints_it(): void {
        $this->insert('tournaments', ['id_tournament' => 901, 'name' => 'Cup', 'start' => new DateTimeImmutable('2026-12-01 10:00:00')]);
        $this->insert('tournament_games', ['id_game' => 901, 'id_tournament' => 901, 'start' => new DateTimeImmutable('2026-12-02 11:00:00'), 'code' => 'SECOND1']);
        $native = DB::getConnection()->connection;
        $native->nativeQuery('ALTER TABLE evo6_games DROP INDEX `start`, ADD INDEX `start` (`start`)');
        try {
            $this->copyGame('evo6', 'SECOND1');
            App::getServiceByType(CutoverBaseline::class)?->captureCopy();
            // Staff moved the match while the new version ran with the switch off
            DB::update('tournament_games', ['start' => new DateTimeImmutable('2026-12-02 12:30:00')], ['[id_game] = %i', 901]);
            $this->moveAndSwitchOn();

            $output = $this->wayBack()->getDisplay();

            self::assertStringContainsString('2026-12-02 12:30:00', $output);
        } finally {
            DB::delete('evo6_games', ['1 = 1']);
            $native->nativeQuery('ALTER TABLE evo6_games DROP INDEX `start`, ADD UNIQUE INDEX `start` (`start`)');
        }
    }

    #[Test]
    public function a_result_corrected_on_a_paired_match_lists_its_game(): void {
        $this->moveAndSwitchOn();
        $code = $this->movedCode('evo5');
        DB::query(
            "UPDATE [games] SET [meta] = JSON_MERGE_PATCH(COALESCE([meta], '{}'), %s) WHERE [code] = %s",
            '{"legacy":{"hand":{"match":{"901":{"score":50}}}}}',
            $code,
        );

        self::assertStringContainsString($code, $this->wayBack()->getDisplay());
    }

    #[Test]
    public function games_the_new_version_stored_before_the_move_are_written_for_the_old_database(): void {
        $this->restart(false);
        $played = $this->parse('evo5', self::PLAYED);
        self::assertTrue(GameSaver::save($played));
        $code = $played->code;
        $this->moveAndSwitchOn();

        $back = $this->wayBack();

        self::assertStringContainsString('Games since the database was copied: 1.', $back->getDisplay());
        // The old database does not have it
        DB::delete('evo5_games', ['[code] = %s', $code]);
        $this->runWayBackSql();
        $this->runWayBackSql();
        self::assertSame(1, $this->count_('evo5_games', 'code', $code));
    }

    /**
     * The new stack ran on the database with the switch off before there was anything to remember the copy with: which
     * games the old database holds cannot be told.
     */
    #[Test]
    public function the_old_database_gets_every_game_it_lacks_also_after_the_new_stack_ran_before_the_move(): void {
        $played = $this->parse('evo5', self::PLAYED);
        self::assertTrue(GameSaver::save($played));
        $code = $played->code;
        $this->moveAndSwitchOn();

        $back = $this->wayBack(['--since' => $played->start?->format('Y-m-d H:i')]);

        self::assertStringContainsString('before the move was prepared', $back->getDisplay());
        // Its file is not on the share: told, when the operator says since when
        self::assertStringContainsString((string) $code, $back->getDisplay());
        DB::delete('evo5_games', ['[code] = %s', $code]);
        $this->runWayBackSql();
        $this->runWayBackSql();
        self::assertSame(1, $this->count_('evo5_games', 'code', $code));
        self::assertSame(2, $this->count_('evo5_games'));
    }

    /** A game may be stored with the start of its countdown added, as an earlier version of the file gave it */
    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function going_back_by_the_switch_fills_the_old_tables_from_the_result_files(bool $shifted): void {
        $this->moveAndSwitchOn();
        $played = $this->parse('evo5', self::PLAYED);
        App::getServiceByType(UnifiedImport::class)?->store($played);
        $code = (string) $played->code;
        if ($shifted) {
            $before = $played->timing->before ?? 0;
            self::assertGreaterThan(0, $before);
            DB::query('UPDATE [games] SET [start] = [start] + INTERVAL %i SECOND WHERE [code] = %s', $before, $code);
        }
        $file = DB::query('SELECT [results_file] FROM [games] WHERE [code] = %s', $code)->fetchSingle(false);
        copy(self::FIXTURES . self::PLAYED, $this->dir . '/' . pathinfo((string) $file, PATHINFO_FILENAME) . '.game');
        $this->insert('systems', ['id_system' => 901, 'name' => 'Console', 'type' => 'evo5', 'results_dir' => $this->dir, 'active' => 1]);

        self::assertSame(1, $this->switchBack()->getStatusCode(), 'refused while the switch is on');
        $this->restart(false);
        $back = $this->switchBack();

        self::assertSame(0, $back->getStatusCode(), $back->getDisplay());
        $id = DB::query('SELECT [id_game] FROM [evo5_games] WHERE [code] = %s', $code)->fetchSingle(false);
        self::assertGreaterThan(0, $this->count_('evo5_players', 'id_game', $id), $back->getDisplay());
        // What it says is what happened, also where no queue runs; a failed import would be read again later, and sent
        self::assertStringContainsString('Filled 1 games', $back->getDisplay());
        self::assertStringNotContainsString('Failed', $back->getDisplay());
        $statuses = DB::query('SELECT [status] FROM [result_file_imports] WHERE [path] LIKE %like~', realpath($this->dir))->fetchPairs();
        self::assertSame(['imported'], array_values(array_map(strval(...), $statuses)));
        self::assertSame(2, $this->count_('evo5_games'));
        $this->restart(true);
        self::assertFalse(new CutoverState(DB::getConnection())->verified());
    }

    /** With the switch off the application reads this database: what is in it beside the games is not lost. */
    #[Test]
    public function going_back_by_the_switch_does_not_say_that_nothing_was_entered(): void {
        $this->moveAndSwitchOn();
        $this->insert('game_groups', ['id_group' => 901, 'name' => 'Entered after the move', 'created_at' => new DateTimeImmutable()]);
        $this->restart(false);

        // In Czech, the language the texts are written in: it does not wait for the translations
        $output = $this->switchBack(['--lang' => 'cs'])->getDisplay();

        self::assertStringNotContainsString('Od převodu nikdo nic nezadal', $output);
        self::assertStringContainsString('zůstává v této databázi', $output);
    }

    /**
     * On, off again by the way back, play, on again: LaserLiga keeps what it got from the new version, no game is lost
     * or gets another code, and the games can be moved again.
     */
    #[Test]
    public function a_database_goes_the_circle_on_off_play_on(): void {
        $stub = LigaStub::start($this->createStub(Metrics::class));
        $features = App::getServiceByType(FeatureConfig::class);
        self::assertNotNull($features);
        $property = new ReflectionProperty(FeatureConfig::class, 'features');
        $previous = $property->getValue($features);
        $property->setValue($features, ['liga' => true] + $previous);
        $container = App::getContainer();
        foreach ($container->findByType(LigaApi::class) as $name) {
            $container->removeService($name);
            $container->addService($name, $stub->api);
        }
        try {
            $this->moveAndSwitchOn();
            // Played with the switch on, sent to LaserLiga
            $played = $this->parse('evo5', self::PLAYED);
            App::getServiceByType(UnifiedImport::class)?->store($played);
            $code = (string) $played->code;
            DB::query('UPDATE [games] SET [synced_at] = NOW() WHERE [code] = %s', $code);
            $file = DB::query('SELECT [results_file] FROM [games] WHERE [code] = %s', $code)->fetchSingle(false);
            copy(self::FIXTURES . self::PLAYED, $this->dir . '/' . pathinfo((string) $file, PATHINFO_FILENAME) . '.game');
            $this->insert('systems', ['id_system' => 901, 'name' => 'Console', 'type' => 'evo5', 'results_dir' => $this->dir, 'active' => 1]);
            $codes = $this->codes();
            // LaserLiga also got games of the move from the new version
            DB::query('UPDATE [games] SET [synced_at] = %dt', new DateTimeImmutable('2026-12-20 18:00:00'));

            // Off again, on this database
            $this->restart(false);
            $back = $this->switchBack();
            self::assertSame(0, $back->getStatusCode(), $back->getDisplay());
            self::assertSame([], array_filter($stub->requests(), static fn (array $request): bool => $request[1] === '/api/games'), 'nothing is sent over what LaserLiga has');
            self::assertEquals(1, DB::query('SELECT [sync] FROM [evo5_games] WHERE [code] = %s', $code)->fetchSingle(false));
            $property->setValue($features, $previous);

            // Played with the switch off, by the old code
            $old = $this->parse('evo5', 'evo5-0504006-0616_archive-3-team-tma.game');
            self::assertTrue(GameSaver::save($old));

            // And on again
            $this->restart(true);
            // In Czech, the language the texts are written in
            $again = $this->cutover(['--lang' => 'cs']);
            self::assertSame(0, $again->getStatusCode(), $again->getDisplay());
            // The marks the way back wrote are not a change of the old database, and the time a game was sent stays
            self::assertStringNotContainsString('lišilo od staré databáze', $again->getDisplay());
            self::assertSame(
                ['2026-12-20 18:00:00'],
                array_values(array_unique(array_map(strval(...), DB::query('SELECT CAST([synced_at] AS CHAR) FROM [games] WHERE [synced_at] IS NOT NULL')->fetchPairs()))),
            );
            self::assertTrue(new CutoverState(DB::getConnection())->verified());
            $codes[] = (string) $old->code;
            sort($codes);
            self::assertSame($codes, $this->codes());
            self::assertNotNull(DB::query('SELECT [synced_at] FROM [games] WHERE [code] = %s', $code)->fetchSingle(false));
        } finally {
            $property->setValue($features, $previous);
            $stub->stop();
        }
    }

    #[Test]
    public function what_the_old_version_changed_while_the_switch_was_off_is_listed(): void {
        $this->moveAndSwitchOn();
        $this->restart(false);
        DB::query('UPDATE [evo5_games] SET [mode_name] = %s', 'Changed by hand');
        $later = $this->parse('evo5', self::PLAYED);
        self::assertTrue(GameSaver::save($later));
        $this->restart(true);

        $output = $this->wayBack()->getDisplay();

        self::assertStringContainsString($this->movedCode('evo5'), $output);
        self::assertStringContainsString((string) $later->code, (string) file_get_contents($this->wayBackFile()));
    }

    #[Test]
    public function games_laserliga_got_are_marked_as_sent_in_the_old_database(): void {
        $this->moveAndSwitchOn();
        $played = $this->parse('evo5', self::PLAYED);
        App::getServiceByType(UnifiedImport::class)?->store($played);
        $moved = $this->movedCode('evo6');
        DB::query('UPDATE [games] SET [synced_at] = NOW() WHERE [code] IN %in', [$moved, (string) $played->code]);
        DB::query('UPDATE [evo6_games] SET [sync] = 0');
        $this->wayBack();

        $this->runWayBackSql();

        self::assertEquals(1, DB::query('SELECT [sync] FROM [evo6_games] WHERE [code] = %s', $moved)->fetchSingle(false));
        // The new game has no results yet: not marked, and named by its file when the report is asked for
        self::assertEquals(0, DB::query('SELECT [sync] FROM [evo5_games] WHERE [code] = %s', $played->code)->fetchSingle(false));
        $empty = $this->reportedGames();
        self::assertCount(1, $empty);
        self::assertStringContainsString((string) $played->code, $empty[0]);
        self::assertStringContainsString(pathinfo((string) $played->resultsFile, PATHINFO_FILENAME) . '.game', $empty[0]);

        // As the old import leaves a game it has read
        $id = (int) DB::query('SELECT [id_game] FROM [evo5_games] WHERE [code] = %s', $played->code)->fetchSingle(false);
        DB::query('UPDATE [evo5_games] SET [end] = %dt WHERE [id_game] = %i', new DateTimeImmutable(), $id);
        DB::insert('evo5_players', ['id_game' => $id, 'name' => 'Read from the file']);
        $this->runWayBackSql();

        self::assertEquals(1, DB::query('SELECT [sync] FROM [evo5_games] WHERE [code] = %s', $played->code)->fetchSingle(false));
        self::assertSame([], $this->reportedGames());
        self::assertEquals(0, DB::query('SELECT [sync] FROM [evo5_games] WHERE [code] = %s', $this->movedCode('evo5'))->fetchSingle(false));
    }

    #[Test]
    public function the_saved_report_names_every_entry(): void {
        $this->moveAndSwitchOn();
        for ($i = 1; $i <= 45; $i++) {
            $this->insert('price_groups', ['name' => sprintf('Price %02d', $i), 'price' => $i]);
        }

        $output = $this->wayBack()->getDisplay();

        self::assertStringNotContainsString('Price 45', $output);
        self::assertSame(1, preg_match('/^(\S+-way-back-)\{cs,en\}\.txt$/m', $output, $match), $output);
        self::assertStringContainsString('Price 45', (string) file_get_contents($match[1] . 'en.txt'));
    }

    #[Test]
    public function no_file_is_written_while_the_application_runs(): void {
        $this->moveAndSwitchOn();
        // A worker of the application holds a connection
        $worker = new Connection(['lazy' => false] + DB::getConnection()->connection->getConfig());
        try {
            $command = App::getServiceByType(WayBackCommand::class);
            self::assertNotNull($command);
            $refused = new CommandTester($command);

            self::assertSame(1, $refused->execute(['--output' => $this->wayBackFile(), '--lang' => 'en']));
            self::assertStringContainsString('docker compose stop web php', $refused->getDisplay());
            self::assertFileDoesNotExist($this->wayBackFile());

            $looked = new CommandTester($command);
            // In Czech, the language the texts are written in: it does not wait for the translations
            self::assertSame(0, $looked->execute(['--output' => $this->wayBackFile(), '--lang' => 'cs', '--while-running' => true]));
            self::assertStringContainsString('ještě běží', $looked->getDisplay());
            // Only a look: no file that would lack the games stored after this moment, and no steps to use it
            self::assertFileDoesNotExist($this->wayBackFile());
            self::assertStringNotContainsString('docker compose start', $looked->getDisplay());
        } finally {
            $worker->disconnect();
        }
    }

    #[Test]
    public function the_steps_copy_the_file_out_of_the_application(): void {
        $this->moveAndSwitchOn();

        $output = $this->wayBack()->getDisplay();

        self::assertStringContainsString("docker compose cp php:'" . realpath($this->wayBackFile()) . "' .", $output);
    }

    /**
     * The printed commands, run by a shell with a `docker` that answers as told: the old application may start only
     * after an import without a failed file and after the marks are back, and a failure has to be said.
     */
    #[Test]
    public function the_printed_import_and_start_stop_at_a_failure(): void {
        $this->moveAndSwitchOn();
        $output = $this->wayBack()->getDisplay();
        $import = self::printedCommand($output, 'docker compose stop php;');
        $start = self::printedCommand($output, 'docker compose exec -T db sh -c \'exec mysql', '&& docker compose start');
        self::assertStringContainsString("'" . basename($this->wayBackFile()) . "'", $start);
        // The operator puts the folder in place of the example
        $here = fn (string $command): string => (string) preg_replace("#< [^' ]*/(?=')#", '< ' . escapeshellarg(dirname($this->wayBackFile()) . '/'), $command);
        $import = $here($import);
        $start = $here($start);

        mkdir($this->dir . '/temp');
        file_put_contents($this->dir . '/docker', <<<'SH'
            #!/bin/bash
            echo "$2" >> calls
            case "$2" in
              run) exec bash -c "${@: -1}" ;;
              exec)
                cat > /dev/null
                if [[ "$*" == *"SET @report = 1"* ]]; then
                  echo check >> calls
                  [ -n "$FAKE_EMPTY" ] && echo "$FAKE_EMPTY"
                  exit "${FAKE_CHECK:-0}"
                fi
                exit "${FAKE_LOAD:-0}" ;;
            esac
            SH);
        // The old import exits with 0 also where files failed
        file_put_contents($this->dir . '/php', <<<'SH'
            #!/bin/bash
            [ -n "$FAKE_SUMMARY" ] && echo "$FAKE_SUMMARY"
            exit "${FAKE_EXIT:-0}"
            SH);
        // RoadRunner beside the import: its queue
        file_put_contents($this->dir . '/rr', "#!/bin/bash\necho rr >> calls\n");
        // Ready once RoadRunner has started, which the command does beside it
        file_put_contents($this->dir . '/curl', "#!/bin/bash\nfor i in \$(seq 200); do grep -qx rr calls && exit 0; sleep 0.05; done; exit 1\n");
        foreach (['docker', 'php', 'rr', 'curl'] as $stub) {
            chmod($this->dir . '/' . $stub, 0o755);
        }

        $clean = 'Imported: 2. Skipped: 0. Failed: 0. Stale: 0.';
        [$done, $empty, $failed] = self::printedEchoes($import, 3);
        $checked = "stop\nrun\nrr\nexec\ncheck\n";
        $stopped = "stop\nrun\nrr\n";
        $skipped = '2026-12-02 11:00:00  gabc  evo6 0002.game';
        foreach (
            [
                'no failed file'              => [['FAKE_SUMMARY' => $clean], $done, $checked],
                'a game without its results'  => [['FAKE_SUMMARY' => $clean, 'FAKE_EMPTY' => $skipped], $empty, $checked],
                'the check cannot be made'    => [['FAKE_SUMMARY' => $clean, 'FAKE_CHECK' => '1'], $failed, $checked],
                'a failed file'               => [['FAKE_SUMMARY' => 'Imported: 1. Skipped: 0. Failed: 1. Stale: 0.'], $failed, $stopped],
                'the import dies silently'    => [['FAKE_EXIT' => '255'], $failed, $stopped],
                'it says nothing'             => [[], $failed, $stopped],
                'it fails after its words'    => [['FAKE_SUMMARY' => $clean, 'FAKE_EXIT' => '1'], $failed, $stopped],
            ] as $case => [$environment, $expected, $calls]
        ) {
            @unlink($this->dir . '/calls');
            $lines = $this->shell($import, $environment);
            self::assertSame($expected, end($lines), $case);
            // The old application is stopped first; RoadRunner runs in the container of the import
            self::assertSame($calls, file_get_contents($this->dir . '/calls'), $case);
            self::assertSame(isset($environment['FAKE_EMPTY']), in_array($skipped, $lines, true), $case);
        }

        [$done, $failed] = self::printedEchoes($start, 2);
        foreach (['the marks are loaded' => ['0', $done, "exec\nstart\n"], 'the load fails' => ['1', $failed, "exec\n"]] as $case => [$exit, $expected, $calls]) {
            @unlink($this->dir . '/calls');
            $lines = $this->shell($start, ['FAKE_LOAD' => $exit]);
            self::assertSame($expected, end($lines), $case);
            self::assertSame($calls, file_get_contents($this->dir . '/calls'), $case);
        }
        array_map(unlink(...), glob($this->dir . '/temp/*') ?: []);
        rmdir($this->dir . '/temp');
    }

    private static function printedCommand(string $output, string $from, string $holds = ''): string {
        foreach (explode("\n", $output) as $line) {
            $at = strpos($line, $from);
            if ($at !== false && str_contains($line, $holds)) {
                return rtrim(substr($line, $at));
            }
        }
        self::fail('No printed command ' . $from . ' in: ' . $output);
    }

    /** @return list<string> What the command can say at its end, in the order of the command */
    private static function printedEchoes(string $command, int $count): array {
        self::assertSame($count, preg_match_all("/echo '([^']*)'/", $command, $echoes), $command);

        return $echoes[1];
    }

    /**
     * The statements of the way back run with the report asked for, as step 5 does.
     *
     * @return list<string> The games it names
     */
    private function reportedGames(): array {
        $native = DB::getConnection()->connection;
        $native->nativeQuery('SET @report = 1');
        $named = [];
        foreach (explode(";\n", (string) file_get_contents($this->wayBackFile())) as $statement) {
            if (preg_match('/^SELECT /m', $statement, $match, PREG_OFFSET_CAPTURE) === 1) {
                foreach ($native->query(substr($statement, $match[0][1]))->fetchAll() as $row) {
                    $named[] = (string) current($row->toArray());
                }
            }
        }
        $native->nativeQuery('SET @report = NULL');

        return $named;
    }

    /**
     * @param array<string, string> $environment
     *
     * @return list<string> The lines the command printed
     */
    private function shell(string $command, array $environment): array {
        $process = proc_open(
            ['bash', '-c', $command],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->dir,
            ['PATH' => $this->dir . ':' . getenv('PATH')] + $environment,
        );
        self::assertIsResource($process);
        $lines = explode("\n", trim((string) stream_get_contents($pipes[1])));
        stream_get_contents($pipes[2]);
        proc_close($process);

        return $lines;
    }

    #[Test]
    public function every_table_and_every_column_of_a_game_has_a_place_in_the_way_back(): void {
        $columns = [];
        $rows = DB::query(
            "SELECT [c.table_name] AS [t], [c.column_name] AS [c] FROM [information_schema.columns] [c]
             JOIN [information_schema.tables] [s] ON [s.table_schema] = [c.table_schema] AND [s.table_name] = [c.table_name]
             WHERE [c.table_schema] = DATABASE() AND [s.table_type] = 'BASE TABLE'",
        )->fetchAll();
        foreach ($rows as $row) {
            $columns[(string) $row->t][] = (string) $row->c;
        }
        $compared = array_map(static fn (array $source): string => $source[0], CutoverBaseline::SOURCES);
        $placed = [...array_values($compared), ...array_keys(CutoverBaseline::GAME_COLUMNS), ...array_keys(CutoverBaseline::NOT_COMPARED)];

        self::assertSame([], array_values(array_diff(array_keys($columns), $placed)), 'Tables with no place');
        foreach (CutoverBaseline::GAME_COLUMNS as $table => ['compared' => $hashed, 'other' => $other]) {
            self::assertSame([], array_values(array_diff($columns[$table], $hashed, $other)), 'Columns of ' . $table);
        }
        self::assertSame(
            [],
            array_diff(array_keys(CutoverBaseline::SOURCES), array_keys(CutoverBaseline::labels())),
            'Sources without a name in the list',
        );
    }

    protected function tearDown(): void {
        foreach (self::FIXTURE_TABLES as $table) {
            DB::delete($table, ['1 = 1']);
        }
        DB::delete('systems', ['[id_system] = %i', 901]);
        $this->scenarioTearDown();
    }

    /** @param array<string, mixed> $row */
    private function insert(string $table, array $row): void {
        DB::insert($table, $row);
    }

    /** @param array<string, mixed> $options */
    private function switchBack(array $options = []): CommandTester {
        $application = new Application();
        foreach ([WayBackCommand::class, ImportGameCommand::class] as $class) {
            $command = App::getContainer()->createInstance($class);
            assert($command instanceof Command);
            $application->addCommand($command);
        }
        $tester = new CommandTester($application->find('games:way-back'));
        $tester->execute($options + ['--switch-off' => true, '--output' => $this->wayBackFile(), '--lang' => 'en']);

        return $tester;
    }

    /** @return list<string> Codes of the games of the unified tables, each as often as it is stored */
    private function codes(): array {
        $codes = array_map(static fn ($row): string => (string) $row->code, array_values(DB::query('SELECT [code] FROM [games]')->fetchAll()));
        sort($codes);

        return $codes;
    }

    /** The stored game once more under another code, with its teams and players. */
    private function copyGame(string $system, string $code): void {
        $original = (int) DB::query('SELECT [id_game] FROM %n', $system . '_games')->fetchSingle(false);
        $copy = $this->copyRows($system . '_games', 'id_game', $original, ['code' => "'" . $code . "'"]);
        $this->copyRows($system . '_teams', 'id_game', $original, ['id_game' => (string) $copy]);
        $team = '(SELECT `n`.`id_team` FROM ' . $system . '_teams `n` JOIN ' . $system . '_teams `o` ON `o`.`color` = `n`.`color` '
            . 'WHERE `n`.`id_game` = ' . $copy . ' AND `o`.`id_team` = `s`.`id_team`)';
        $this->copyRows($system . '_players', 'id_game', $original, ['id_game' => (string) $copy, 'id_team' => $team]);
    }

    /**
     * @param array<string, string> $values SQL of the columns that differ in the copies
     *
     * @return int Id of the last copy
     */
    private function copyRows(string $table, string $column, int $value, array $values): int {
        $columns = $selected = [];
        foreach (DB::query('SHOW COLUMNS FROM %n', $table)->fetchAll() as $row) {
            if ((string) $row->Extra === '' || isset($values[(string) $row->Field])) {
                if ((string) $row->Key === 'PRI') {
                    continue;
                }
                $columns[] = '`' . $row->Field . '`';
                $selected[] = $values[(string) $row->Field] ?? '`s`.`' . $row->Field . '`';
            }
        }
        DB::getConnection()->connection->nativeQuery(
            'INSERT INTO ' . $table . ' (' . implode(', ', $columns) . ') SELECT ' . implode(', ', $selected)
            . ' FROM ' . $table . ' `s` WHERE `s`.`' . $column . '` = ' . $value,
        );

        return (int) DB::getInsertId();
    }

    private function moveAndSwitchOn(): void {
        $cutover = $this->cutover();
        self::assertSame(0, $cutover->getStatusCode(), $cutover->getDisplay());
        $this->restart(true);
    }

    private function movedCode(string $system): string {
        return (string) DB::query('SELECT [code] FROM %n ORDER BY [id_game] LIMIT 1', $system . '_games')->fetchSingle(false);
    }
}
