<?php

declare(strict_types=1);

namespace App\Install;

use App\Competition\Models\Player as TournamentPlayer;
use App\Competition\Models\Team as TournamentTeam;
use Dibi\Exception;
use Lsr\Db\DB;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Runs before the tables are upgraded. The unified games get keys to the teams and players of tournaments, and a game
 * migrated before they did can name one that is gone: adding the key would fail, and with it the installation and the
 * start. Takes such links off, as the key does for entrants deleted later. Does nothing once the key is there.
 */
final class ClearDeadEntrantLinks implements InstallInterface
{
    use InstallPrints;

    /** Table of the unified games, its column, the table of the entrants and their id */
    private const array LINKS = [
        ['game_teams', 'tournament_team_id', TournamentTeam::TABLE, 'id_team'],
        ['game_players', 'tournament_player_id', TournamentPlayer::TABLE, 'id_player'],
    ];

    public static function install(bool $fresh = false, ?OutputInterface $output = null): bool {
        if ($fresh) {
            // Every table is dropped and created empty
            return true;
        }
        try {
            foreach (self::LINKS as [$table, $column, $entrants, $id]) {
                if ( ! self::waitsForKey($table, $column, $entrants)) {
                    continue;
                }
                self::printInfo('Unlinking ' . $table . ' from tournament entrants that are gone', $output);
                DB::query(
                    'UPDATE %n [link] SET %n = NULL
                     WHERE %n IS NOT NULL AND NOT EXISTS (SELECT 1 FROM %n [entrant] WHERE %n = %n)',
                    $table,
                    'link.' . $column,
                    'link.' . $column,
                    $entrants,
                    'entrant.' . $id,
                    'link.' . $column,
                );
            }
        } catch (Exception $e) {
            self::printException($e, $output);
            return false;
        }

        return true;
    }

    /** Whether both tables are there and the column has no foreign key yet. */
    private static function waitsForKey(string $table, string $column, string $entrants): bool {
        $tables = DB::query(
            'SELECT COUNT(*) FROM [INFORMATION_SCHEMA.TABLES] WHERE [TABLE_SCHEMA] = DATABASE() AND [TABLE_NAME] IN %in',
            [$table, $entrants],
        )->fetchSingle();
        $keys = DB::query(
            'SELECT COUNT(*) FROM [INFORMATION_SCHEMA.KEY_COLUMN_USAGE]
             WHERE [TABLE_SCHEMA] = DATABASE() AND [TABLE_NAME] = %s AND [COLUMN_NAME] = %s AND [REFERENCED_TABLE_NAME] IS NOT NULL',
            $table,
            $column,
        )->fetchSingle();

        return (int) $tables === 2 && (int) $keys === 0;
    }
}
