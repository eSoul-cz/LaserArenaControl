<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Info;
use App\Install\DbInstall;
use App\Install\DropLegacyGroupKey;
use App\Install\Install;
use DateTimeImmutable;
use Lsr\Caching\Cache;
use Lsr\Core\App;
use Lsr\Db\Connection;
use Lsr\Db\DB;
use Lsr\Serializer\Mapper;
use Nette\Caching\Storages\MemoryStorage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\DisposableDatabase;

/**
 * The installer runs on every start of an arena, so a repeated run must not change the schema. It cached the "no such
 * foreign key" answer of the run that created a key and added the key again on every later run.
 *
 * Needs the database installed (`bin/console install`) and Redis; run with `composer test:integration`. The tests change
 * the schema, so they run only on a test database ({@see DisposableDatabase}).
 */
final class DbInstallRepeatTest extends TestCase
{
    use DisposableDatabase;

    private Connection $connection;

    protected function setUp(): void {
        // The test bootstrap caches nothing; an arena does, and the bug needs a cache that keeps the answer.
        $this->connection = DB::getConnection();
        $mapper = App::getServiceByType(Mapper::class);
        self::assertInstanceOf(Mapper::class, $mapper);
        $config = App::getContainer()->getParameters()['db'];
        DB::init(new Connection(new Cache(new MemoryStorage()), $mapper, $config));
        $this->requireDisposableDatabase();
    }

    protected function tearDown(): void {
        // Left open, it counts as another application on the database, which `games:way-back` refuses to run beside
        DB::getConnection()->connection->disconnect();
        DB::init($this->connection);
    }

    #[Test]
    public function a_repeated_install_adds_a_missing_foreign_key_once(): void {
        foreach ($this->musicKeys() as $name) {
            DB::query('ALTER TABLE [games] DROP FOREIGN KEY %n', $name);
        }
        self::assertSame([], $this->musicKeys());

        self::assertTrue(DbInstall::install());
        self::assertTrue(DbInstall::install());

        self::assertCount(1, $this->musicKeys());
    }

    #[Test]
    public function the_group_key_of_an_older_installation_is_dropped_and_stays_dropped(): void {
        if ($this->keys('group_id') === []) {
            DB::query('ALTER TABLE [games] ADD FOREIGN KEY ([group_id]) REFERENCES [game_groups] ([id_group]) ON DELETE SET NULL');
        }
        self::assertCount(1, $this->keys('group_id'));

        self::assertTrue(DbInstall::install());
        self::assertTrue(DropLegacyGroupKey::install());
        self::assertTrue(DropLegacyGroupKey::install());
        self::assertTrue(DbInstall::install());

        self::assertSame([], $this->keys('group_id'));
    }

    #[Test]
    public function timelines_of_an_older_installation_are_keyed_by_the_game_code(): void {
        $this->requireDisposableDatabase('game_events', 'game_timelines');
        // Back to what lg-domain alpha.4 installed, with keys under names of their own, and no applied version
        foreach (['game_events', 'game_timelines'] as $table) {
            DB::query('DROP TABLE %n', $table);
        }
        DB::query("CREATE TABLE [game_events] ([game_id] int unsigned NOT NULL, [seq] int unsigned NOT NULL, [t_ms] int NOT NULL, [type] varchar(16) NOT NULL, [vest] smallint unsigned NULL, [target_vest] smallint unsigned NULL, [value] int NULL, [data] JSON NULL, PRIMARY KEY ([game_id], [seq]), CONSTRAINT [events_of_game] FOREIGN KEY ([game_id]) REFERENCES [games] ([id]) ON DELETE CASCADE)");
        DB::query('CREATE TABLE [game_timelines] ([game_id] int unsigned NOT NULL, [hits_observed] int unsigned NOT NULL, [hits_matched] int unsigned NOT NULL, [hits_expected] int unsigned NOT NULL, PRIMARY KEY ([game_id]), CONSTRAINT [timeline_of_game] FOREIGN KEY ([game_id]) REFERENCES [games] ([id]) ON DELETE CASCADE)');
        $versions = (array) Info::get('db_version', []);
        unset($versions['game_events'], $versions['game_timelines']);
        Info::set('db_version', $versions);

        self::assertTrue(Install::install());
        self::assertTrue(Install::install());

        foreach (['game_events', 'game_timelines'] as $table) {
            $columns = DB::query('SHOW COLUMNS FROM %n', $table)->fetchPairs('Field', 'Field');
            self::assertArrayHasKey('game_code', $columns, $table);
            self::assertArrayNotHasKey('game_id', $columns, $table);
            self::assertSame([], $this->keys('game_id', $table));
        }
    }

    #[Test]
    public function an_installation_of_lg_domain_alpha1_gets_the_roster_link_of_alpha2(): void {
        // LAC's tables of the session groups point to the library's, so they go first
        $tables = [
            'session_team_games', 'session_team_people', 'session_teams', 'session_distinct', 'session_payments', 'session_people', 'session_person_names',
            'session_queue', 'session_loads', 'session_undo', 'session_divide_undo', 'session_merge_undo', 'session_tablets', 'session_join_entries', 'session_join_links', 'session_group_state',
            'group_payments', 'session_group_reservations', 'roster_members', 'session_groups', 'rosters',
        ];
        $this->requireDisposableDatabase(...$tables);
        // Back to what alpha.1 installed: no roster tables, no roster link, no applied version of `game_players`.
        foreach ($this->keys('roster_member_id', 'game_players') as $name) {
            DB::query('ALTER TABLE [game_players] DROP FOREIGN KEY %n', $name);
        }
        DB::query('ALTER TABLE [game_players] DROP INDEX IF EXISTS [roster_member_id], DROP COLUMN [roster_member_id]');
        foreach ($tables as $table) {
            DB::query('DROP TABLE %n', $table);
        }
        $versions = (array) Info::get('db_version', []);
        unset($versions['game_players']);
        Info::set('db_version', $versions);
        DB::insert('games', ['code' => 'upgrade-alpha1', 'system' => 'evo5', 'start' => '2026-12-01 10:00:00']);
        $game = DB::getInsertId();
        DB::insert('game_players', ['game_id' => $game, 'system' => 'evo5', 'vest' => 1, 'name' => 'Kept']);

        try {
            self::assertTrue(DbInstall::install());
            self::assertTrue(DbInstall::install());

            self::assertCount(1, $this->keys('roster_member_id', 'game_players'));
            $player = DB::query('SELECT [name], [roster_member_id] FROM [game_players] WHERE [game_id] = %i', $game)->fetch(false);
            self::assertNotNull($player);
            self::assertSame('Kept', $player->name);
            self::assertNull($player->roster_member_id);
        } finally {
            DB::delete('games', ['[id] = %i', $game]);
        }
    }

    /** LaserLiga takes 50 characters in a nickname; an installation that held 20 gets the wider column once. */
    #[Test]
    public function the_nickname_of_an_older_installation_is_widened_and_keeps_its_players(): void {
        DB::delete('players', ['[code] = %s', '1-WIDE1']);
        DB::query('ALTER TABLE [players] CHANGE [nickname] [nickname] varchar(20) NOT NULL');
        $versions = (array) Info::get('db_version', []);
        $versions['players'] = '0.1';
        Info::set('db_version', $versions);
        DB::insert('players', ['code' => '1-WIDE1', 'nickname' => 'Twenty characters ok', 'email' => 'wide@example.test']);

        try {
            self::assertTrue(DbInstall::install());
            self::assertTrue(DbInstall::install());

            $column = DB::query('SHOW COLUMNS FROM [players] LIKE %s', 'nickname')->fetch(false);
            self::assertSame(['varchar(50)', 'NO'], [$column?->Type, $column?->Null]);
            self::assertSame('Twenty characters ok', DB::select('players', '[nickname]')->where('[code] = %s', '1-WIDE1')->fetchSingle(false));
        } finally {
            DB::delete('players', ['[code] = %s', '1-WIDE1']);
        }
    }

    /**
     * A new installation used to get no `tournament_groups.round` and a smallint `skill`. Rebuilding its players' table
     * divides the generated `kd` of a player who never died by zero, which strict mode refuses.
     */
    #[Test]
    public function an_installation_made_without_the_group_round_and_with_a_narrow_skill_is_repaired(): void {
        DB::query('ALTER TABLE [tournament_groups] DROP COLUMN [round]');
        DB::query(
            'ALTER TABLE [evo5_players] CHANGE [kd] [kd] decimal(11,4) GENERATED ALWAYS AS ([hits] / [deaths]) VIRTUAL, CHANGE [skill] [skill] smallint(5) NOT NULL DEFAULT 0',
        );
        $versions = (array) Info::get('db_version', []);
        $versions['tournament_groups'] = '0.0';
        $versions['evo5_players'] = '0.6.0';
        Info::set('db_version', $versions);
        DB::insert('evo5_games', ['code' => 'g-install-test']);
        $game = DB::getInsertId();
        DB::insert('evo5_players', ['id_game' => $game, 'name' => 'Never died', 'skill' => 123, 'hits' => 1, 'deaths' => 0]);
        $player = DB::getInsertId();

        try {
            self::assertTrue(DbInstall::install());
            self::assertTrue(DbInstall::install());

            self::assertNotNull(DB::query('SHOW COLUMNS FROM [tournament_groups] LIKE %s', 'round')->fetch());
            DB::update('evo5_players', ['skill' => 220404], ['[id_player] = %i', $player]);
            self::assertSame(220404, (int) DB::select('evo5_players', '[skill]')->where('[id_player] = %i', $player)->fetchSingle(false));
        } finally {
            DB::delete('evo5_games', ['[id_game] = %i', $game]);
        }
    }

    /** Games migrated before the unified tables had keys to the entrants can point to ones deleted since. */
    #[Test]
    public function an_install_takes_the_links_to_gone_entrants_off_the_games_before_it_adds_their_keys(): void {
        foreach (['game_teams' => 'tournament_team_id', 'game_players' => 'tournament_player_id'] as $table => $column) {
            foreach ($this->keys($column, $table) as $name) {
                DB::query('ALTER TABLE %n DROP FOREIGN KEY %n', $table, $name);
            }
        }
        DB::insert('tournaments', ['name' => 'Install test', 'start' => new DateTimeImmutable('2022-09-18 10:00:00')]);
        $tournament = DB::getInsertId();
        DB::insert('tournament_teams', ['id_tournament' => $tournament, 'name' => 'Install test']);
        $team = DB::getInsertId();
        DB::insert('tournament_players', ['id_tournament' => $tournament, 'nickname' => 'Install test']);
        $player = DB::getInsertId();
        DB::insert('games', ['system' => 'evo5', 'code' => 'g-install-test', 'start' => new DateTimeImmutable('2022-09-18 10:00:00')]);
        $game = DB::getInsertId();
        try {
            foreach ([[$team, 0, 10], [$team + 1000, 1, 20], [null, 2, 30]] as [$link, $color, $score]) {
                DB::insert('game_teams', ['game_id' => $game, 'tournament_team_id' => $link, 'color' => $color, 'score' => $score]);
            }
            foreach ([[$player, 1], [$player + 1000, 2], [null, 3]] as [$link, $vest]) {
                DB::insert('game_players', ['system' => 'evo5', 'game_id' => $game, 'tournament_player_id' => $link, 'vest' => $vest, 'name' => 'Vest ' . $vest]);
            }
            $rows = static fn (): array => [
                'teams'   => array_map(
                    static fn ($row): array => $row->toArray(),
                    DB::query('SELECT * FROM [game_teams] WHERE [game_id] = %i ORDER BY [color]', $game)->fetchAll(),
                ),
                'players' => array_map(
                    static fn ($row): array => $row->toArray(),
                    DB::query('SELECT * FROM [game_players] WHERE [game_id] = %i ORDER BY [vest]', $game)->fetchAll(),
                ),
            ];
            $expected = $rows();
            $expected['teams'][1]['tournament_team_id'] = null;
            $expected['players'][1]['tournament_player_id'] = null;

            foreach (['first install', 'second install'] as $run) {
                self::assertTrue(Install::install(), $run);

                self::assertEquals($expected, $rows(), $run);
                self::assertCount(1, $this->keys('tournament_team_id', 'game_teams'), $run);
                self::assertCount(1, $this->keys('tournament_player_id', 'game_players'), $run);
            }
        } finally {
            DB::delete('games', ['[id] = %i', $game]);
            DB::delete('tournaments', ['[id_tournament] = %i', $tournament]);
        }
    }

    /** @return list<string> The foreign keys of `games.music_id` */
    private function musicKeys(): array {
        return $this->keys('music_id');
    }

    /** @return list<string> The foreign keys of a column */
    private function keys(string $column, string $table = 'games'): array {
        $keys = [];
        $rows = DB::query(
            'SELECT [CONSTRAINT_NAME] AS [name] FROM [INFORMATION_SCHEMA.KEY_COLUMN_USAGE]
             WHERE [TABLE_SCHEMA] = DATABASE() AND [TABLE_NAME] = %s AND [COLUMN_NAME] = %s AND [REFERENCED_TABLE_NAME] IS NOT NULL',
            $table,
            $column,
        )->fetchAll();
        foreach ($rows as $row) {
            $keys[] = (string) $row->name;
        }

        return $keys;
    }
}
