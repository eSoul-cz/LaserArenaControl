<?php

declare(strict_types=1);

namespace App\Game\Application\Cutover;

use Closure;
use Dibi\Exception;
use Lsr\Db\Connection;
use Lsr\LgDomain\Db\QueryRows;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\Legacy\LegacyRow;

/**
 * Fingerprints of what going back to the old version would lose, so that {@see self::changes()} can say exactly which
 * entries that are. They are taken twice:
 *
 * - the staff's data and the legacy games as the copy of the old database brought them, when the application first
 *   starts on it ({@see self::captureCopy()}): what is entered before the move is lost by going back too;
 * - the games of the unified tables, when `games:cutover` verified them ({@see self::capture()}).
 *
 * Every table of the database has a place here: compared ({@see self::SOURCES}, {@see self::GAME_COLUMNS}) or named in
 * {@see self::NOT_COMPARED} with the reason. A test fails for a table that has none.
 */
final readonly class CutoverBaseline
{
    public const string TABLE = 'unified_cutover_rows';
    /** The games of the unified tables */
    public const string GAMES = 'games';
    /** The games of the legacy tables, which the old version writes while the switch is off */
    public const string OLD_GAMES = 'old_games';
    /**
     * The legacy mode numbers of the games, kept apart from {@see self::GAMES}: a number goes away with its mode by a
     * foreign key, which is no edit, while another number, or one for a game that had none, is one
     */
    private const string MODE_NUMBERS = 'mode_numbers';
    /** `page_info` key of a database whose copy was taken; a dump loaded over it takes the key with it */
    private const string COPY = 'unified_copy';
    /** `page_info` key of a database the new version used before anything remembered its copy */
    private const string EARLIER = 'unified_ran_before';

    /**
     * Staff data by source: table (alias `s`), key columns, the expression that names a row, columns the application
     * changes by itself.
     *
     * @var array<string, array{string, list<string>, string|null, list<string>}>
     */
    public const array SOURCES = [
        'game_groups'                       => ['game_groups', ['id_group'], '`s`.`name`', ['active']],
        'group_payments'                    => ['group_payments', ['id'], '`s`.`amount`', []],
        'price_groups'                      => ['price_groups', ['id_price'], '`s`.`name`', []],
        'tables'                            => ['tables', ['id_table'], '`s`.`name`', []],
        'print_styles'                      => ['print_styles', ['id_style'], '`s`.`name`', []],
        'print_styles_dates'                => ['print_styles_dates', ['id_style', 'date_from', 'date_to'], '`s`.`date_from`', []],
        'tips'                              => ['tips', ['id_tip'], '`s`.`text`', ['translations']],
        'settings'                          => ['page_info', ['key'], '`s`.`key`', []],
        'gate_types'                        => ['gate_types', ['id_gate'], '`s`.`name`', []],
        'gate_screens'                      => ['gate_screens', ['id_screen'], '`s`.`trigger_value`', []],
        'music'                             => ['music', ['id_music'], '`s`.`name`', []],
        'playlists'                         => ['playlists', ['id_playlist'], '`s`.`name`', []],
        'playlist_music'                    => ['playlist_music', ['id_playlist', 'id_music'], null, []],
        'game_modes'                        => ['game_modes', ['id_mode'], '`s`.`name`', []],
        'game_mode_names'                   => ['game_modes-names', ['id_mode', 'sysName'], '`s`.`sysName`', []],
        'game_mode_variation_names'         => ['game_modes_variations', ['id_variation'], '`s`.`name`', []],
        'game_modes_variations'             => ['game_modes_variations_values', ['id_variation', 'id_mode', 'value'], '`s`.`value`', []],
        'mode_forks'                        => ['mode_forks', ['id'], '`s`.`mode_code`', []],
        'players'                           => ['players', ['id_user'], '`s`.`nickname`', ['rank']],
        'player_connections'                => ['player_connected_accounts', ['id_connection'], '`s`.`identifier`', []],
        'rosters'                           => ['rosters', ['id'], '`s`.`name`', []],
        'roster_members'                    => ['roster_members', ['id'], '`s`.`name`', []],
        'session_groups'                    => ['session_groups', ['id'], '`s`.`name`', []],
        'session_group_reservations'        => ['session_group_reservations', ['reservation_id'], '`s`.`reservation_id`', []],
        // What the application changes by itself: a team is fixed by its first game, a loaded game leaves the line
        'session_teams'                     => [
            'session_teams',
            ['id'],
            "CONCAT(`s`.`name`, ' (', (SELECT `g`.`name` FROM `session_groups` `g` WHERE `g`.`id` = `s`.`group_id`), ')')",
            ['fixed_at'],
        ],
        'session_payments'                  => [
            'session_payments',
            ['id'],
            "(SELECT CONCAT(`m`.`name`, ' (', `g`.`name`, ')') FROM `roster_members` `m`
              LEFT JOIN `session_groups` `g` ON `g`.`id` = `m`.`session_group_id` WHERE `m`.`id` = `s`.`member_id`)",
            [],
        ],
        'session_queue'                     => [
            'session_queue',
            ['id'],
            "CONCAT_WS(' ', (SELECT `g`.`name` FROM `session_groups` `g` WHERE `g`.`id` = `s`.`group_id`),
                       LEFT(`s`.`created_at`, 16))",
            ['sort', 'loaded_code', 'loaded_system'],
        ],
        'leagues'                           => ['leagues', ['id_league'], '`s`.`name`', []],
        'tournaments'                       => ['tournaments', ['id_tournament'], '`s`.`name`', []],
        'tournament_groups'                 => ['tournament_groups', ['id_group'], '`s`.`name`', []],
        // The points are counted from the matches, and typed by hand: a change of either is told
        'tournament_teams'                  => ['tournament_teams', ['id_team'], '`s`.`name`', ['updated_at']],
        'tournament_players'                => ['tournament_players', ['id_player'], '`s`.`nickname`', ['skill', 'updated_at']],
        'tournament_games'                  => ['tournament_games', ['id_game'], '`s`.`start`', []],
        'tournament_game_teams'             => [
            'tournament_game_teams',
            ['id_game_team'],
            "(SELECT CONCAT_WS(' ', `g`.`start`, `t`.`name`) FROM `tournament_games` `g`
              LEFT JOIN `tournament_teams` `t` ON `t`.`id_team` = `s`.`id_team` WHERE `g`.`id_game` = `s`.`id_game`)",
            [],
        ],
        'tournament_game_players'           => [
            'tournament_game_players',
            ['id_game', 'key'],
            "(SELECT CONCAT_WS(' ', `g`.`start`, `p`.`nickname`) FROM `tournament_games` `g`
              LEFT JOIN `tournament_players` `p` ON `p`.`id_player` = `s`.`id_player` WHERE `g`.`id_game` = `s`.`id_game`)",
            [],
        ],
        'tournament_progressions'           => ['tournament_progressions', ['id_progression'], null, []],
        'tournament_multi_progressions'     => ['tournament_multi_progressions', ['id_progression'], null, []],
        'tournament_multi_progressions_from' => ['tournament_multi_progressions_from', ['id_progression', 'id_group'], null, []],
        'systems'                           => ['systems', ['id_system'], '`s`.`name`', []],
        'vests'                             => ['system_vests', ['id_vest'], '`s`.`vest_num`', ['updated_at']],
        'agents'                            => ['devices', ['id_device'], '`s`.`name`', ['last_seen_at', 'active_agent_system']],
        'pack_service'                      => ['pack_service', ['id'], '`s`.`note`', []],
    ];

    /**
     * The tables of a game of the unified schema: the columns staff can change (compared per game), and the others,
     * which the old version has from the result files or the SQL file of the way back, which only say where a row
     * belongs, or which a foreign key empties when what they point to is deleted (music, table, account): a deletion on
     * both sides is no edit of the game. The mode number is compared apart ({@see self::MODE_NUMBERS}). Of `meta` only the results typed for a tournament match are
     * compared.
     */
    public const array GAME_COLUMNS = [
        'games'             => [
            'compared' => ['group_id', 'game_type', 'mode_name', 'mode_code', 'meta'],
            'other'    => [
                'id', 'system', 'arena_id', 'code', 'start', 'end', 'file_time', 'import_time', 'synced_at', 'results_file',
                'file_number', 'timing_before', 'timing_game_length', 'timing_after', 'respawn', 'lives', 'ammo',
                'allow_friendly_fire', 'visited', 'photos_secret', 'photos_public', 'music_id', 'not_ranked',
            ],
        ],
        'game_players'      => [
            'compared' => ['name', 'score', 'skill', 'vest', 'position'],
            'other'    => [
                'id', 'system', 'game_id', 'team_id', 'user_id', 'tournament_player_id', 'roster_member_id', 'shots', 'accuracy',
                'hits', 'deaths', 'hits_other', 'hits_own', 'deaths_other', 'deaths_own',
            ],
        ],
        'game_teams'        => [
            'compared' => ['name', 'score', 'bonus', 'position'],
            'other'    => ['id', 'game_id', 'tournament_team_id', 'color'],
        ],
        'game_legacy_modes' => ['compared' => ['mode_id'], 'other' => ['game_id']],
        'table_games'       => ['compared' => [], 'other' => ['code', 'id_table']],
    ];

    /**
     * Tables that are not compared, by why: `files` the old version reads them from the result files again, `old` the old
     * database has them and they are compared by game ({@see self::OLD_GAMES}), `own` the application writes them and
     * the old version needs none of it. The others are lost by going back, though nobody typed them; the way back names
     * those that hold anything.
     */
    public const array NOT_COMPARED = [
        'evo5_games'                 => 'old',
        'evo5_players'               => 'old',
        'evo5_teams'                 => 'old',
        'evo5_hits'                  => 'old',
        'evo6_games'                 => 'old',
        'evo6_players'               => 'old',
        'evo6_teams'                 => 'old',
        'evo6_hits'                  => 'old',
        'game_hits'                  => 'files',
        'game_player_stats_evo5'     => 'files',
        'game_player_stats_evo6'     => 'files',
        'game_settings_evo5'         => 'files',
        'game_settings_evo6'         => 'files',
        'result_file_imports'        => 'files',
        'game_legacy_ids'            => 'own',
        'game_snapshots'             => 'own',
        'mode_load_snapshots'        => 'own',
        'session_group_state'        => 'own',
        'session_people'             => 'own',
        'session_distinct'           => 'own',
        'session_team_people'        => 'own',
        'session_team_games'         => 'own',
        'session_loads'              => 'own',
        'session_undo'               => 'own',
        'session_divide_undo'        => 'own',
        'session_merge_undo'         => 'own',
        'session_tablets'            => 'own',
        'session_join_links'         => 'own',
        'session_join_entries'       => 'own',
        'session_group_sync'         => 'own',
        'session_person_names'       => 'own',
        'mode_catalogue'             => 'own',
        'arena_pods'                 => 'own',
        'game_mode_codes'            => 'own',
        'console_release_styles'     => 'own',
        'console_style_backups'      => 'own',
        'print_templates'            => 'own',
        'mvEvo5RegressionData'       => 'own',
        'mvEvo6RegressionData'       => 'own',
        'unified_cutover'            => 'own',
        'unified_cutover_rows'       => 'own',
        'live_events'                => 'live',
        'game_events'                => 'live',
        'game_timelines'             => 'live',
        'pack_batteries'             => 'packs',
        'pack_console'               => 'packs',
        'pack_games'                 => 'packs',
        'game_highlights'            => 'highlights',
        'prepared_games'             => 'prepared',
        'liga_outbox'                => 'outbox',
    ];

    /** The settings in `page_info` staff set; the others are written by the application itself */
    private const array SETTINGS = [
        'table_column_count', 'table_row_count', 'tournament_game_mode', 'lac_theme', 'timer-offset', 'timer_show',
        'timer_on_inactive_screen', 'default_print_template', 'liga_api_url', 'liga_api_key', 'liga_arena_id', 'lmx_ip',
        'gates_ips', 'pack_battery_levels',
    ];

    private const array LEGACY_SYSTEMS = [System::Evo5, System::Evo6];

    public function __construct(private Connection $db) {
    }

    /**
     * What the way back calls each source.
     *
     * @return array<string, Closure(): string>
     */
    public static function labels(): array {
        return [
            'game_groups'                        => static fn (): string => lang('Skupiny a jejich platby', context: 'cutover'),
            'group_payments'                     => static fn (): string => lang('Platby skupin', context: 'cutover'),
            'price_groups'                       => static fn (): string => lang('Cenové kategorie', context: 'cutover'),
            'tables'                             => static fn (): string => lang('Stoly', context: 'cutover'),
            'print_styles'                       => static fn (): string => lang('Styly tisku', context: 'cutover'),
            'print_styles_dates'                 => static fn (): string => lang('Termíny stylů tisku', context: 'cutover'),
            'tips'                               => static fn (): string => lang('Tipy', context: 'cutover'),
            'settings'                           => static fn (): string => lang('Nastavení', context: 'cutover'),
            'gate_types'                         => static fn (): string => lang('Brány', context: 'cutover'),
            'gate_screens'                       => static fn (): string => lang('Obrazovky na bránách', context: 'cutover'),
            'music'                              => static fn (): string => lang('Hudba', context: 'cutover'),
            'playlists'                          => static fn (): string => lang('Playlisty', context: 'cutover'),
            'playlist_music'                     => static fn (): string => lang('Skladby v playlistech', context: 'cutover'),
            'game_modes'                         => static fn (): string => lang('Herní módy', context: 'cutover'),
            'game_mode_names'                    => static fn (): string => lang('Názvy herních módů', context: 'cutover'),
            'game_mode_variation_names'          => static fn (): string => lang('Variace herních módů', context: 'cutover'),
            'game_modes_variations'              => static fn (): string => lang('Varianty herních módů', context: 'cutover'),
            'mode_forks'                         => static fn (): string => lang('Vlastní úpravy módů', context: 'cutover'),
            'players'                            => static fn (): string => lang('Registrovaní hráči', context: 'cutover'),
            'player_connections'                 => static fn (): string => lang('Propojené účty hráčů', context: 'cutover'),
            'rosters'                            => static fn (): string => lang('Soupisky', context: 'cutover'),
            'roster_members'                     => static fn (): string => lang('Lidé ve skupinách', context: 'cutover'),
            'session_groups'                     => static fn (): string => lang('Skupiny sezení', context: 'cutover'),
            'session_group_reservations'         => static fn (): string => lang('Rezervace skupin', context: 'cutover'),
            'session_teams'                      => static fn (): string => lang('Týmy ve skupinách', context: 'cutover'),
            'session_payments'                   => static fn (): string => lang('Zaplacené hry ve skupinách', context: 'cutover'),
            'session_queue'                      => static fn (): string => lang('Připravené hry skupin', context: 'cutover'),
            'leagues'                            => static fn (): string => lang('Ligy', context: 'cutover'),
            'tournaments'                        => static fn (): string => lang('Turnaje', context: 'cutover'),
            'tournament_groups'                  => static fn (): string => lang('Turnajové skupiny', context: 'cutover'),
            'tournament_teams'                   => static fn (): string => lang('Turnajové týmy a jejich body', context: 'cutover'),
            'tournament_players'                 => static fn (): string => lang('Turnajoví hráči', context: 'cutover'),
            'tournament_games'                   => static fn (): string => lang('Turnajové zápasy a jejich párování s hrami', context: 'cutover'),
            'tournament_game_teams'              => static fn (): string => lang('Výsledky týmů v turnajových zápasech', context: 'cutover'),
            'tournament_game_players'            => static fn (): string => lang('Výsledky hráčů v turnajových zápasech', context: 'cutover'),
            'tournament_progressions'            => static fn (): string => lang('Postupy v turnajích', context: 'cutover'),
            'tournament_multi_progressions'      => static fn (): string => lang('Hromadné postupy v turnajích', context: 'cutover'),
            'tournament_multi_progressions_from' => static fn (): string => lang('Skupiny hromadných postupů', context: 'cutover'),
            'systems'                            => static fn (): string => lang('Herní systémy', context: 'cutover'),
            'vests'                              => static fn (): string => lang('Stavy vest', context: 'cutover'),
            'agents'                             => static fn (): string => lang('PC agenti (stará verze je nepoužívá)', context: 'cutover'),
            'pack_service'                       => static fn (): string => lang('Servisní záznamy vest', context: 'cutover'),
        ];
    }

    /**
     * What nobody typed and going back loses all the same, of the kinds this database holds.
     *
     * @return list<Closure(): string>
     * @throws Exception
     */
    public function lost(): array {
        $labels = [
            'live'       => static fn (): string => lang('živé události a záznamy her z agenta', context: 'cutover'),
            'packs'      => static fn (): string => lang('údaje vest z konzole', context: 'cutover'),
            'highlights' => static fn (): string => lang('zajímavosti z her', context: 'cutover'),
            'prepared'   => static fn (): string => lang('připravené hry', context: 'cutover'),
            'outbox'     => static fn (): string => lang('neodeslané změny pro LaserLigu', context: 'cutover'),
        ];
        $lost = [];
        foreach (self::NOT_COMPARED as $table => $kind) {
            if (isset($labels[$kind]) && ! isset($lost[$kind]) && QueryRows::fetch($this->db, 'SELECT 1 FROM %n LIMIT 1', $table) !== []) {
                $lost[$kind] = $labels[$kind];
            }
        }

        return array_values($lost);
    }

    /**
     * To be asked before the installer changes the schema: unified tables without a remembered copy mean the new version
     * ran on this database already, so what the old database holds cannot be told.
     *
     * @throws Exception
     */
    public function noteEarlierUse(): void {
        $tables = QueryRows::fetch(
            $this->db,
            "SELECT [table_name] FROM [information_schema.tables]
             WHERE [table_schema] = DATABASE() AND [table_name] IN ('games', 'page_info')",
        );
        if (count($tables) === 2 && ! $this->copied()) {
            $this->db->query('REPLACE INTO [page_info] ([key], [value]) VALUES (%s, %s)', self::EARLIER, '1');
        }
    }

    /**
     * @throws Exception
     */
    public function ranBefore(): bool {
        return QueryRows::fetch($this->db, 'SELECT 1 FROM [page_info] WHERE [key] = %s', self::EARLIER) !== [];
    }

    /**
     * Takes the staff's data and the legacy games of a copy of the old database, once: before anyone works with it.
     *
     * @throws Exception
     */
    public function captureCopy(): void {
        if ($this->copied() || ! $this->hasLegacyGames()) {
            return;
        }
        $this->db->query('DELETE FROM %n WHERE [source] NOT IN %in', self::TABLE, [self::GAMES, self::MODE_NUMBERS]);
        $columns = $this->columns();
        $this->fillSources(self::TABLE, $columns);
        $this->fillOldGames(self::TABLE);
        $this->db->query('REPLACE INTO [page_info] ([key], [value]) VALUES (%s, %s)', self::COPY, bin2hex(random_bytes(8)));
    }

    /**
     * Takes the verified games; the rest too in a database whose copy was never taken.
     *
     * @throws Exception
     */
    public function capture(): void {
        $columns = $this->columns();
        if ($this->copied()) {
            $this->db->query('DELETE FROM %n WHERE [source] IN %in', self::TABLE, [self::GAMES, self::MODE_NUMBERS]);
        } else {
            $this->db->query('DELETE FROM %n', self::TABLE);
            $this->fillSources(self::TABLE, $columns);
            $this->fillOldGames(self::TABLE);
        }
        $this->fillGames(self::TABLE);
    }

    /**
     * Of these tournament matches, the ones that are still as they were taken. Ask before the move repoints them: a
     * match somebody changed has to stay listed, so it is not taken again.
     *
     * @param list<int> $matches
     *
     * @return list<int>
     * @throws Exception
     */
    public function unchangedMatches(array $matches): array {
        if ($matches === [] || ! $this->copied()) {
            return [];
        }
        $this->db->query('CREATE TEMPORARY TABLE [cutover_now] LIKE %n', self::TABLE);
        try {
            $this->fillSource('cutover_now', 'tournament_games', $this->columns(), $matches);

            return array_map(
                static fn (LegacyRow $row): int => $row->int('row_key'),
                QueryRows::fetch(
                    $this->db,
                    'SELECT [n.row_key] FROM [cutover_now] [n]
                     JOIN %n [b] ON [b.source] = [n.source] AND [b.row_key] = [n.row_key] AND [b.hash] = [n.hash]',
                    self::TABLE,
                ),
            );
        } finally {
            $this->db->query('DROP TEMPORARY TABLE [cutover_now]');
        }
    }

    /**
     * Takes these tournament matches again: the move itself points them from a left-out second copy to the kept game.
     *
     * @param list<int> $matches
     *
     * @throws Exception
     */
    public function adoptMatches(array $matches): void {
        if ($matches === [] || ! $this->copied()) {
            return;
        }
        $this->db->query(
            'DELETE FROM %n WHERE [source] = %s AND [row_key] IN %in',
            self::TABLE,
            'tournament_games',
            array_map(strval(...), $matches),
        );
        $this->fillSource(self::TABLE, 'tournament_games', $this->columns(), $matches);
    }

    /**
     * Takes what was made of an old group that became a session group as known: the old version has it, so going back
     * loses nothing staff would have to enter again. Once for a group, right when it is taken over.
     *
     * @throws Exception
     */
    public function adoptGroup(int $groupId): void {
        $columns = $this->columns();
        $this->fillSource(self::TABLE, 'session_groups', $columns, [$groupId]);
        foreach (
            [
                'roster_members'   => 'SELECT [id] FROM [roster_members] WHERE [session_group_id] = %i',
                'session_payments' => 'SELECT [p.id] AS [id] FROM [session_payments] [p]
                                       JOIN [roster_members] [m] ON [m.id] = [p.member_id] WHERE [m.session_group_id] = %i',
            ] as $source => $query
        ) {
            $ids = array_map(static fn (LegacyRow $row): int => $row->int('id'), QueryRows::fetch($this->db, $query, $groupId));
            if ($ids !== []) {
                $this->fillSource(self::TABLE, $source, $columns, $ids);
            }
        }
    }

    /**
     * What differs from the stored fingerprints, by source. Sources without a difference are left out.
     *
     * @return array<string, array{new: list<string>, changed: list<string>, deleted: list<string>}> Names (or keys) of
     *         the rows
     * @throws Exception
     */
    public function changes(): array {
        return $this->compare(function (string $target): void {
            $this->fillSources($target, $this->columns());
            $this->fillOldGames($target);
            $this->fillGames($target);
        }, '1 = 1');
    }

    /**
     * Verified games the unified tables hold differently now: what a repeated move would overwrite.
     *
     * @return list<string> Codes
     * @throws Exception
     */
    public function editedGames(): array {
        $changes = $this->compare(
            fn (string $target) => $this->fillGames($target),
            "`source` IN ('" . self::GAMES . "', '" . self::MODE_NUMBERS . "')",
        )[self::GAMES] ?? null;

        return $changes === null ? [] : [...$changes['changed'], ...$changes['deleted']];
    }

    /**
     * @param Closure(string): void $fill      Writes the present state into the table it is given
     * @param literal-string        $condition Which stored rows the fill covers
     *
     * @return array<string, array{new: list<string>, changed: list<string>, deleted: list<string>}>
     * @throws Exception
     */
    private function compare(Closure $fill, string $condition): array {
        $this->db->query('CREATE TEMPORARY TABLE [cutover_now] LIKE %n', self::TABLE);
        try {
            $fill('cutover_now');
            $changes = [];
            $queries = [
                'new'     => 'SELECT [n.source], COALESCE([n.label], [n.row_key]) AS [name] FROM [cutover_now] [n]
                              LEFT JOIN %n [b] ON [b.source] = [n.source] AND [b.row_key] = [n.row_key]
                              WHERE [b.row_key] IS NULL ORDER BY [n.source], [n.row_key]',
                'changed' => 'SELECT [n.source], COALESCE([n.label], [n.row_key]) AS [name] FROM [cutover_now] [n]
                              JOIN %n [b] ON [b.source] = [n.source] AND [b.row_key] = [n.row_key]
                              WHERE [b.hash] <> [n.hash] ORDER BY [n.source], [n.row_key]',
                'deleted' => 'SELECT [b.source], COALESCE([b.label], [b.row_key]) AS [name]
                              FROM (SELECT * FROM %n WHERE ' . $condition . ') [b]
                              LEFT JOIN [cutover_now] [n] ON [b.source] = [n.source] AND [b.row_key] = [n.row_key]
                              WHERE [n.row_key] IS NULL ORDER BY [b.source], [b.row_key]',
            ];
            foreach ($queries as $kind => $sql) {
                foreach (QueryRows::fetch($this->db, $sql, self::TABLE) as $row) {
                    $source = $row->string('source');
                    $changes[$source] ??= ['new' => [], 'changed' => [], 'deleted' => []];
                    $changes[$source][$kind][] = $row->string('name');
                }
            }

            return self::withModeNumbers($changes);
        } finally {
            $this->db->query('DROP TEMPORARY TABLE [cutover_now]');
        }
    }

    /**
     * A changed number, or one given to a game that was verified without any, is a change of that game.
     *
     * @param array<string, array{new: list<string>, changed: list<string>, deleted: list<string>}> $changes
     *
     * @return array<string, array{new: list<string>, changed: list<string>, deleted: list<string>}>
     */
    private static function withModeNumbers(array $changes): array {
        $numbers = $changes[self::MODE_NUMBERS] ?? null;
        unset($changes[self::MODE_NUMBERS]);
        if ($numbers === null) {
            return $changes;
        }
        $games = $changes[self::GAMES] ?? ['new' => [], 'changed' => [], 'deleted' => []];
        $edited = [...$numbers['changed'], ...array_diff($numbers['new'], $games['new'])];
        if ($edited !== []) {
            $games['changed'] = array_values(array_unique([...$games['changed'], ...$edited]));
            $changes[self::GAMES] = $games;
        }

        return $changes;
    }

    /**
     * @throws Exception
     */
    private function copied(): bool {
        return QueryRows::fetch($this->db, 'SELECT 1 FROM [page_info] WHERE [key] = %s', self::COPY) !== [];
    }

    /**
     * @throws Exception
     */
    private function hasLegacyGames(): bool {
        foreach (self::LEGACY_SYSTEMS as $system) {
            if (QueryRows::fetch($this->db, 'SELECT 1 FROM %n LIMIT 1', $system->value . '_games') !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, list<string>> Columns of each table of the database
     * @throws Exception
     */
    private function columns(): array {
        $columns = [];
        foreach (
            QueryRows::fetch(
                $this->db,
                'SELECT [table_name] AS [t], [column_name] AS [c] FROM [information_schema.columns]
                 WHERE [table_schema] = DATABASE() ORDER BY [ordinal_position]',
            ) as $row
        ) {
            $columns[$row->string('t')][] = $row->string('c');
        }

        return $columns;
    }

    /**
     * @param array<string, list<string>> $columns
     *
     * @throws Exception
     */
    private function fillSources(string $target, array $columns): void {
        foreach (array_keys(self::SOURCES) as $source) {
            $this->fillSource($target, $source, $columns);
        }
    }

    /**
     * @param array<string, list<string>> $columns
     * @param list<int>|null              $only    Only these rows, by the first key column
     *
     * @throws Exception
     */
    private function fillSource(string $target, string $source, array $columns, ?array $only = null): void {
        [$table, $keys, $label, $ignored] = self::SOURCES[$source];
        if ( ! isset($columns[$table])) {
            return;
        }
        $values = array_map(
            static fn (string $column): string => 'COALESCE(`s`.' . self::quote($column) . ", '~')",
            array_values(array_diff($columns[$table], $ignored)),
        );
        $key = implode(', ', array_map(static fn (string $column): string => '`s`.' . self::quote($column), $keys));
        $name = $label === null ? 'NULL' : 'LEFT(' . $label . ', 190)';
        $where = [];
        $arguments = [];
        if ($source === 'settings') {
            $where[] = '`s`.`key` IN %in';
            $arguments[] = self::SETTINGS;
        }
        if ($only !== null) {
            $where[] = '`s`.' . self::quote($keys[0]) . ' IN %in';
            $arguments[] = $only;
        }
        $this->db->query(
            'INSERT INTO %n ([source], [row_key], [label], [hash])
             SELECT %s, LEFT(CONCAT_WS(%s, ' . $key . '), 100), ' . $name . ", MD5(CONCAT_WS('|', " . implode(', ', $values) . ')) FROM %n `s`'
            . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where)),
            $target,
            $source,
            ':',
            $table,
            ...$arguments,
        );
    }

    /**
     * @throws Exception
     */
    private function fillGames(string $target): void {
        $this->db->query(
            "INSERT INTO %n ([source], [row_key], [label], [hash])
             SELECT %s, [g.id], [g.code], MD5(CONCAT_WS('|', COALESCE([g.group_id], '~'), [g.game_type],
                    COALESCE([g.mode_name], '~'), COALESCE([g.mode_code], '~'), COALESCE([p.players], '~'),
                    COALESCE([tm.teams], '~'), COALESCE(JSON_EXTRACT([g.meta], '$.legacy.hand.match'), '~')))
             FROM [games] [g]
             LEFT JOIN (
                 SELECT [game_id], MD5(GROUP_CONCAT(CONCAT_WS(',', [name], [score], [skill], [vest], COALESCE([position], '~')) ORDER BY [id] SEPARATOR ';')) AS [players]
                 FROM [game_players] GROUP BY [game_id]
             ) [p] ON [p.game_id] = [g.id]
             LEFT JOIN (
                 SELECT [game_id], MD5(GROUP_CONCAT(CONCAT_WS(',', COALESCE([name], '~'), [score], COALESCE([bonus], '~'), COALESCE([position], '~')) ORDER BY [id] SEPARATOR ';')) AS [teams]
                 FROM [game_teams] GROUP BY [game_id]
             ) [tm] ON [tm.game_id] = [g.id]",
            $target,
            self::GAMES,
        );
        $this->db->query(
            'INSERT INTO %n ([source], [row_key], [label], [hash])
             SELECT %s, [g.id], [g.code], MD5([m.mode_id]) FROM [games] [g] JOIN [game_legacy_modes] [m] ON [m.game_id] = [g.id]',
            $target,
            self::MODE_NUMBERS,
        );
    }

    /**
     * The legacy games by what staff change of one with the old version. Accounts, music, table and the mode number are
     * left out: their foreign keys empty them when what they point to is deleted.
     *
     * @throws Exception
     */
    private function fillOldGames(string $target): void {
        foreach (self::LEGACY_SYSTEMS as $system) {
            $this->db->query(
                "INSERT INTO %n ([source], [row_key], [label], [hash])
                 SELECT %s, CONCAT(%s, [g.id_game]), COALESCE([g.code], [g.id_game]),
                        MD5(CONCAT_WS('|', COALESCE([g.id_group], '~'), [g.game_type],
                        COALESCE([g.mode_name], '~'), COALESCE([p.players], '~'), COALESCE([tm.teams], '~')))
                 FROM %n [g]
                 LEFT JOIN (
                     SELECT [id_game], MD5(GROUP_CONCAT(CONCAT_WS(',', [name], [score], [skill], [vest], [position]) ORDER BY [id_player] SEPARATOR ';')) AS [players]
                     FROM %n GROUP BY [id_game]
                 ) [p] ON [p.id_game] = [g.id_game]
                 LEFT JOIN (
                     SELECT [id_game], MD5(GROUP_CONCAT(CONCAT_WS(',', [name], [score], COALESCE([bonus], '~'), [position]) ORDER BY [id_team] SEPARATOR ';')) AS [teams]
                     FROM %n GROUP BY [id_game]
                 ) [tm] ON [tm.id_game] = [g.id_game]",
                $target,
                self::OLD_GAMES,
                $system->value . ':',
                $system->value . '_games',
                $system->value . '_players',
                $system->value . '_teams',
            );
        }
    }

    private static function quote(string $column): string {
        return '`' . str_replace('`', '``', $column) . '`';
    }
}
