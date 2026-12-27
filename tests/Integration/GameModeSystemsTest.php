<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\GameModels\Factory\GameModeFactory;
use App\GameModels\Game\GameModes\AbstractMode;
use Lsr\Caching\Cache;
use Lsr\Db\DB;
use Lsr\Lg\Results\Enums\GameModeType;
use Lsr\Orm\ModelRepository;
use Nette\Caching\Cache as NetteCache;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\DisposableDatabase;

/**
 * The systems of a game mode: arenas store them as `evo5;evo6`, the application writes them as `evo5,evo6`.
 */
final class GameModeSystemsTest extends TestCase
{
    use DisposableDatabase;

    /** @return iterable<string, array{string}> */
    public static function separators(): iterable {
        yield 'as the arenas store it' => [';'];
        yield 'as the application writes it' => [','];
    }

    #[Test]
    public function a_single_system_with_a_separator_left_over_finds_that_systems_mode(): void {
        $this->requireDisposableDatabase();
        DB::insert(AbstractMode::TABLE, ['name' => 'Team deathmatch', 'systems' => 'evo5;', 'type' => 'TEAM']);
        $id = DB::getInsertId();
        try {
            ModelRepository::clearInstances();
            self::assertStringContainsString('Evo5', GameModeFactory::findByName('Team deathmatch', GameModeType::TEAM)::class);
        } finally {
            DB::delete(AbstractMode::TABLE, ['[id_mode] = %i', $id]);
        }
    }

    #[Test]
    #[DataProvider('separators')]
    public function a_mode_of_two_systems_is_allowed_in_both_and_looked_up_for_the_games_system(string $separator): void {
        $this->requireDisposableDatabase();
        // A test database may know only one of the two systems
        $added = null;
        if (DB::select('systems', '[id_system]')->where('[type] = %s', 'evo6')->fetchSingle(false) === null) {
            DB::insert('systems', ['name' => 'Evo6', 'type' => 'evo6']);
            $added = DB::getInsertId();
        }
        $cache = App::getServiceByType(Cache::class);
        assert($cache instanceof Cache);
        $cache->clean([NetteCache::All => true]);
        DB::insert(AbstractMode::TABLE, ['name' => 'Team deathmatch', 'systems' => 'evo5' . $separator . 'evo6', 'type' => 'TEAM']);
        $id = DB::getInsertId();
        try {
            ModelRepository::clearInstances();
            $mode = GameModeFactory::getById($id, ['system' => 'evo6']);
            self::assertNotNull($mode);
            $allowed = array_unique(array_map(static fn ($system): string => $system->type->value, $mode->allowedSystems));
            sort($allowed);
            self::assertSame(['evo5', 'evo6'], $allowed);
            self::assertStringContainsString(
                'Evo6',
                GameModeFactory::findByName('Team deathmatch', GameModeType::TEAM, 'evo6')::class,
            );
        } finally {
            DB::delete(AbstractMode::TABLE, ['[id_mode] = %i', $id]);
            if ($added !== null) {
                DB::delete('systems', ['[id_system] = %i', $added]);
            }
            $cache->clean([NetteCache::All => true]);
        }
    }
}
