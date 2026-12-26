<?php

declare(strict_types=1);

namespace App\Game\Application\Cutover;

use Dibi\Exception;
use Lsr\Db\Connection;
use Lsr\LgDomain\Db\QueryRows;

/**
 * A fingerprint of what staff enter, taken at the verification of the cutover. Going back to the old version drops all
 * of it; comparing with it says exactly which entries that are ({@see self::changes()}).
 */
final readonly class CutoverBaseline
{
    public const string TABLE = 'unified_cutover_rows';
    /** The games, compared by what staff can change of one: group, mode, table, music, players, teams */
    public const string GAMES = 'games';

    /**
     * Staff data by source: table, key columns, the column that names a row, columns the application changes by itself.
     *
     * @var array<string, array{string, list<string>, string|null, list<string>}>
     */
    private const array SOURCES = [
        'game_groups'            => ['game_groups', ['id_group'], 'name', ['active']],
        'price_groups'           => ['price_groups', ['id_price'], 'name', []],
        'tables'                 => ['tables', ['id_table'], 'name', []],
        'print_styles'           => ['print_styles', ['id_style'], 'name', []],
        'print_styles_dates'     => ['print_styles_dates', ['id_style', 'date_from', 'date_to'], 'date_from', []],
        'tips'                   => ['tips', ['id_tip'], 'text', ['translations']],
        'settings'               => ['page_info', ['key'], 'key', []],
        'gate_types'             => ['gate_types', ['id_gate'], 'name', []],
        'gate_screens'           => ['gate_screens', ['id_screen'], 'trigger_value', []],
        'music'                  => ['music', ['id_music'], 'name', []],
        'playlists'              => ['playlists', ['id_playlist'], 'name', []],
        'playlist_music'         => ['playlist_music', ['id_playlist', 'id_music'], null, []],
        'game_modes'             => ['game_modes', ['id_mode'], 'name', []],
        'game_modes_variations'  => ['game_modes_variations_values', ['id_variation', 'id_mode', 'value'], 'value', []],
        'players'                => ['players', ['id_user'], 'nickname', ['rank']],
        'leagues'                => ['leagues', ['id_league'], 'name', []],
        'tournaments'            => ['tournaments', ['id_tournament'], 'name', []],
        'tournament_teams'       => ['tournament_teams', ['id_team'], 'name', ['points', 'updated_at']],
        'tournament_players'     => ['tournament_players', ['id_player'], 'nickname', ['skill', 'updated_at']],
        'tournament_games'       => ['tournament_games', ['id_game'], 'start', ['code']],
        'systems'                => ['systems', ['id_system'], 'name', []],
        'vests'                  => ['system_vests', ['id_vest'], 'vest_num', ['updated_at']],
        'agents'                 => ['devices', ['id_device'], 'name', ['last_seen_at', 'active_agent_system']],
        'pack_service'           => ['pack_service', ['id'], 'note', []],
    ];
    /** The settings in `page_info` staff set; the others are written by the application itself */
    private const array SETTINGS = [
        'table_column_count', 'table_row_count', 'tournament_game_mode', 'lac_theme', 'timer-offset', 'timer_show',
        'timer_on_inactive_screen', 'default_print_template', 'liga_api_url', 'liga_api_key', 'liga_arena_id', 'lmx_ip',
        'gates_ips', 'pack_battery_levels',
    ];

    public function __construct(private Connection $db) {
    }

    /**
     * Replaces the stored fingerprint with the current data.
     *
     * @throws Exception
     */
    public function capture(): void {
        $this->db->query('DELETE FROM %n', self::TABLE);
        $this->fill(self::TABLE);
    }

    /**
     * What differs from the stored fingerprint, by source. Sources without a difference are left out.
     *
     * @return array<string, array{new: list<string>, changed: list<string>, deleted: list<string>}> Names (or keys) of
     *         the rows
     * @throws Exception
     */
    public function changes(): array {
        $this->db->query('CREATE TEMPORARY TABLE [cutover_now] LIKE %n', self::TABLE);
        try {
            $this->fill('cutover_now');
            $changes = [];
            $queries = [
                'new'     => 'SELECT [n.source], COALESCE([n.label], [n.row_key]) AS [name] FROM [cutover_now] [n]
                              LEFT JOIN %n [b] ON [b.source] = [n.source] AND [b.row_key] = [n.row_key]
                              WHERE [b.row_key] IS NULL ORDER BY [n.source], [n.row_key]',
                'changed' => 'SELECT [n.source], COALESCE([n.label], [n.row_key]) AS [name] FROM [cutover_now] [n]
                              JOIN %n [b] ON [b.source] = [n.source] AND [b.row_key] = [n.row_key]
                              WHERE [b.hash] <> [n.hash] ORDER BY [n.source], [n.row_key]',
                'deleted' => 'SELECT [b.source], COALESCE([b.label], [b.row_key]) AS [name] FROM %n [b]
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

            return $changes;
        } finally {
            $this->db->query('DROP TEMPORARY TABLE [cutover_now]');
        }
    }

    /**
     * @throws Exception
     */
    private function fill(string $target): void {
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

        foreach (self::SOURCES as $source => [$table, $keys, $label, $ignored]) {
            if ( ! isset($columns[$table])) {
                continue;
            }
            $values = array_map(
                static fn (string $column): string => 'COALESCE(' . self::quote($column) . ", '~')",
                array_values(array_diff($columns[$table], $ignored)),
            );
            $key = implode(', ', array_map(self::quote(...), $keys));
            $name = $label === null ? 'NULL' : 'LEFT(' . self::quote($label) . ', 190)';
            $this->db->query(
                'INSERT INTO %n ([source], [row_key], [label], [hash])
                 SELECT %s, LEFT(CONCAT_WS(%s, ' . $key . '), 100), ' . $name . ", MD5(CONCAT_WS('|', " . implode(', ', $values) . ')) FROM %n'
                . ($source === 'settings' ? ' WHERE [key] IN %in' : ''),
                $target,
                $source,
                ':',
                $table,
                ...($source === 'settings' ? [self::SETTINGS] : []),
            );
        }

        $this->db->query(
            "INSERT INTO %n ([source], [row_key], [label], [hash])
             SELECT %s, [g.id], [g.code], MD5(CONCAT_WS('|', COALESCE([g.group_id], '~'), [g.game_type],
                    COALESCE([g.mode_name], '~'), COALESCE([g.mode_code], '~'), COALESCE([g.music_id], '~'),
                    COALESCE([m.mode_id], '~'), COALESCE([t.id_table], '~'), COALESCE([p.players], '~'),
                    COALESCE([tm.teams], '~')))
             FROM [games] [g]
             LEFT JOIN [game_legacy_modes] [m] ON [m.game_id] = [g.id]
             LEFT JOIN [table_games] [t] ON [t.code] = [g.code]
             LEFT JOIN (
                 SELECT [game_id], MD5(GROUP_CONCAT(CONCAT_WS(',', [name], COALESCE([user_id], '~'), [score], [skill], [vest]) ORDER BY [id] SEPARATOR ';')) AS [players]
                 FROM [game_players] GROUP BY [game_id]
             ) [p] ON [p.game_id] = [g.id]
             LEFT JOIN (
                 SELECT [game_id], MD5(GROUP_CONCAT(CONCAT_WS(',', COALESCE([name], '~'), [score], COALESCE([bonus], '~')) ORDER BY [id] SEPARATOR ';')) AS [teams]
                 FROM [game_teams] GROUP BY [game_id]
             ) [tm] ON [tm.game_id] = [g.id]",
            $target,
            self::GAMES,
        );
    }

    private static function quote(string $column): string {
        return '`' . str_replace('`', '``', $column) . '`';
    }
}
