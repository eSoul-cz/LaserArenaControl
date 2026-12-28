<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Info;
use Lsr\Caching\Cache;
use Lsr\Core\App;
use Lsr\Db\DB;
use Nette\Caching\Cache as NetteCache;

/**
 * The guard of tests that change the schema of the configured database: they run only on a database made for tests, never
 * on the `lac` database of an installation or of a development stack.
 */
trait DisposableDatabase
{
    /** @var array<string,string> The settings of the installation as the test found them, by key */
    private array $settings = [];

    /**
     * @param string ...$droppedTables Tables the test drops: it is skipped when one of them holds rows
     */
    private function requireDisposableDatabase(string ...$droppedTables): void {
        $database = (string) DB::query('SELECT DATABASE()')->fetchSingle();
        if ( ! str_ends_with($database, '_test')) {
            self::markTestSkipped(
                'The test changes the schema: it runs only on a database whose name ends with _test, not on "' . $database . '".',
            );
        }
        foreach ($droppedTables as $table) {
            if (DB::query('SHOW TABLES LIKE %s', $table)->fetch(false) === null) {
                continue;
            }
            if (DB::query('SELECT 1 FROM %n LIMIT 1', $table)->fetch(false) !== null) {
                self::markTestSkipped('The test drops the table "' . $table . '", which holds rows.');
            }
        }
    }

    /**
     * Remember the settings of the installation (`page_info`), for a test that deletes them and commits: the tests
     * after it read them, in whatever order they run.
     */
    private function keepSettings(): void {
        $this->settings = DB::select(Info::TABLE, '[key], [value]')->fetchPairs(cache: false);
    }

    private function restoreSettings(): void {
        DB::delete(Info::TABLE, ['1 = 1']);
        foreach ($this->settings as $key => $value) {
            DB::insert(Info::TABLE, ['key' => $key, 'value%bin' => $value]);
        }
        Info::clearStaticCache();
        $cache = App::getServiceByType(Cache::class);
        self::assertNotNull($cache);
        $cache->clean([NetteCache::All => true]);
    }
}
