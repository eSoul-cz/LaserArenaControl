<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Info;
use App\Install\Install;
use Lsr\Db\DB;
use RuntimeException;

/**
 * The legacy game tables of an installation that has existed for years: made from the definitions it was created with and
 * brought up to date by the modifications only, as the installer does. What a definition has gained since without a
 * modification (the players' `kd`) is not there, and nothing may count on it.
 */
final class OldSchema
{
    private const string FIXTURE = __DIR__ . '/../Fixtures/OldSchema/legacy-games.sql';
    private const array TABLES = [
        'evo5_hits', 'evo5_players', 'evo5_teams', 'evo5_games', 'evo6_hits', 'evo6_players', 'evo6_teams', 'evo6_games',
    ];

    public static function create(): void {
        self::rebuild(true);
    }

    /** The tables as a new installation has them, for the tests that follow. */
    public static function restore(): void {
        self::rebuild(false);
    }

    private static function rebuild(bool $old): void {
        $native = DB::getConnection()->connection;
        $native->nativeQuery('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach (self::TABLES as $table) {
                DB::query('DROP TABLE IF EXISTS %n', $table);
            }
            if ($old) {
                foreach (explode(";\n", (string) file_get_contents(self::FIXTURE)) as $statement) {
                    if (str_contains($statement, 'CREATE TABLE')) {
                        $native->nativeQuery($statement);
                    }
                }
            }
        } finally {
            $native->nativeQuery('SET FOREIGN_KEY_CHECKS = 1');
        }
        // The installer runs the modifications of a table it does not record as up to date
        Info::set('db_version', array_diff_key((array) Info::get('db_version', [], false), array_flip(self::TABLES)));
        if ( ! Install::install()) {
            throw new RuntimeException('The installation on the ' . ($old ? 'old' : 'new') . ' game tables failed');
        }
    }
}
