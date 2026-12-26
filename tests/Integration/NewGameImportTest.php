<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\GameModels\Factory\GameFactory;
use Lsr\Core\App;
use Lsr\Db\DB;
use Lsr\Orm\ModelRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Serializer;
use Tests\Support\Pages\PageProbe;
use Tests\Support\Pages\UsesPageWorld;

/**
 * `?game=<code>` (the "+" of the Games list): the stored game the new game forms import, with a registered player, a
 * group and a table. The Latte page wrote it with the application's serializer (`|json`), so the form's fields must read
 * as that did, of the legacy tables and, in the second run, of the unified ones.
 *
 * Needs a throwaway database without games, Redis and the built frontend; run with `composer test:integration`.
 */
final class NewGameImportTest extends TestCase
{
    use UsesPageWorld;

    /** What the form reads of a game and of its players (`GameImport`, `ImportedPlayer`). */
    private const array GAME = ['code', 'playerCount', 'mode', 'players', 'teams', 'music', 'group', 'table', 'playlist'];
    private const array PLAYER = ['name', 'vest', 'color', 'skill', 'vip', 'birthday', 'code'];

    private static function games(): array {
        return [
            'evo5-team' => 'evo5-0504013-0953_archive-3-team-tma',
            'evo5-solo' => 'evo5-0504013-0954_archive-3-solo-survival',
            'evo6-team' => 'evo6-0602022-fs-0589-01-t-dm-13-bm',
            'evo6-solo' => 'evo6-0602022-fs-0174-02-s-dm-bm',
        ];
    }

    public static function stored(): iterable {
        foreach (array_keys(self::games()) as $name) {
            yield $name => [$name];
        }
    }

    /** @var array{system:string,code:string,group:int,table:int,user:int}|null What registered() added */
    private ?array $registered = null;

    protected function setUp(): void {
        if ( ! is_file(ROOT . 'dist/vite/.vite/manifest.json')) {
            self::markTestSkipped('The page needs the built frontend (pnpm build).');
        }
        $this->world();
    }

    protected function tearDown(): void {
        if ($this->registered !== null) {
            ['system' => $system, 'code' => $code, 'group' => $group, 'table' => $table, 'user' => $user] = $this->registered;
            DB::update($system . '_games', ['id_group' => null, 'id_table' => null], ['[code] = %s', $code]);
            DB::update($system . '_players', ['id_user' => null], ['[id_user] = %i', $user]);
            DB::delete('table_games', ['[code] = %s', $code]);
            DB::delete('players', ['[id_user] = %i', $user]);
            DB::delete('tables', ['[id_table] = %i', $table]);
            DB::delete('game_groups', ['[id_group] = %i', $group]);
            $this->registered = null;
        }
        ModelRepository::clearInstances();
    }

    #[Group('golden')]
    #[Test]
    #[DataProvider('stored')]
    public function a_stored_game_reaches_the_form_as_the_old_page_wrote_it(string $name): void {
        $code = $this->world()->code($name);
        $system = str_starts_with($name, 'evo6') ? 'evo6' : 'evo5';
        [$group, $table] = $this->registered($system, $code);

        $page = PageProbe::get('/?game=' . $code);
        self::assertSame(200, $page->status, $page->body);
        self::assertSame(1, preg_match('~type="application/json">(.*?)</script>~s', $page->body, $script));
        $game = json_decode($script[1], true, flags: JSON_THROW_ON_ERROR)['props']['game'];

        ModelRepository::clearInstances();
        /** @var Serializer $serializer */
        $serializer = App::getService('symfony.serializer');
        $before = json_decode($serializer->serialize(GameFactory::getByCode($code), 'json'), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame($this->read($before), $this->read($game));
        self::assertSame($code, $game['code']);
        self::assertNotEmpty($game['players']);
        self::assertContains('1-ABCDE', array_column($game['players'], 'code'));
        self::assertSame($group, $game['group']['id']);
        self::assertSame($table, $game['table']['id']);

        // The public page writes the same game into its form
        $public = PageProbe::get('/public?game=' . $code);
        self::assertSame(200, $public->status, $public->body);
        self::assertSame(1, preg_match('~const gameData = (.*);$~m', $public->body, $data));
        $shown = json_decode($data[1], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($this->lineup($before), $this->lineup($shown));
    }

    /**
     * @param array<string, mixed> $game
     *
     * @return array{string, array<array-key, string>} The code and the player of each vest
     */
    private function lineup(array $game): array {
        $players = array_column($game['players'], 'name', 'vest');
        ksort($players);
        return [$game['code'], $players];
    }

    /**
     * Gives the game a group, a table and a player of a registered user.
     *
     * @return array{int, int} The group and the table
     */
    private function registered(string $system, string $code): array {
        DB::insert('game_groups', ['name' => 'Imported group', 'active' => 1]);
        $group = DB::getInsertId();
        DB::insert('tables', ['name' => '7', 'grid_col' => 1, 'grid_row' => 1, 'id_group' => $group]);
        $table = DB::getInsertId();
        DB::insert('players', ['code' => '1-ABCDE', 'nickname' => 'Registered', 'email' => 'registered@example.test']);
        $user = DB::getInsertId();
        DB::update($system . '_games', ['id_group' => $group, 'id_table' => $table], ['[code] = %s', $code]);
        $game = DB::select($system . '_games', '[id_game]')->where('[code] = %s', $code)->fetchSingle(false);
        $player = DB::select($system . '_players', '[id_player]')->where('[id_game] = %i', $game)->fetchSingle(false);
        DB::update($system . '_players', ['id_user' => $user], ['[id_player] = %i', $player]);
        DB::insert('table_games', ['code' => $code, 'id_table' => $table]);
        $this->registered = ['system' => $system, 'code' => $code, 'group' => $group, 'table' => $table, 'user' => $user];
        ModelRepository::clearInstances();
        return [$group, $table];
    }

    /**
     * @param array<string, mixed> $game
     *
     * @return array<string, mixed>
     */
    private function read(array $game): array {
        $read = array_intersect_key($game, array_flip(self::GAME));
        $read['players'] = array_map(
            static fn (array $player): array => array_intersect_key($player, array_flip(self::PLAYER))
                + ['code' => $player['user']['code'] ?? null],
            $read['players'],
        );
        ksort($read);
        return $read;
    }
}
