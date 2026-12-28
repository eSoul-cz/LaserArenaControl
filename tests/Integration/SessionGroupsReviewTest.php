<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Cli\Commands\Groups\MigrateGroupsCommand;
use App\Core\Info;
use App\CQRS\CommandHandlers\ImportResultFileCommandHandler;
use App\CQRS\Commands\ClearGroupsCommand;
use App\CQRS\Commands\ImportResultFileCommand;
use App\DataObjects\Import\ResultFileImportStatus;
use App\Game\Application\Cutover\CutoverBaseline;
use App\Game\Application\Cutover\CutoverState;
use App\Game\Application\GameWriteLock;
use App\Game\Application\UnifiedGamesSwitch;
use App\Groups\Application\GroupChanges;
use App\Groups\Application\GroupError;
use App\Groups\Application\SessionGroupsSwitch;
use App\Groups\Http\Input;
use App\Groups\Infrastructure\GroupRepository;
use App\Models\GameGroup;
use App\Models\Group\PlayerPayInfoDto;
use App\Services\ResultFileImportStateRepository;
use App\Services\ResultFileVersionFactory;
use Closure;
use DateTimeImmutable;
use Dibi\Event;
use Dibi\Row;
use Lsr\Core\App;
use Lsr\CQRS\CommandBus;
use Lsr\Db\DB;
use Lsr\Orm\ModelRepository;
use PDO;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Support\SessionGroupApi;
use Tests\Support\SessionGroupConsole;
use Tests\Support\SessionGroupsOn;
use Tests\Support\SessionGroupWorld;
use Tests\Support\UnifiedGamesSandbox;

/**
 * What can go wrong around the session groups: two writes at once, games that are being played, the taking over of old
 * groups and the clearing up.
 */
final class SessionGroupsReviewTest extends TestCase
{
    use UnifiedGamesSandbox;
    use SessionGroupsOn;
    use SessionGroupApi;
    use SessionGroupConsole;

    private const string RESULT = ROOT . 'tests/Golden/games/evo5-0504006-0616_archive-3-team-tma.game';

    /** @var list<Closure(): void> */
    private array $undo = [];

    #[After]
    protected function undoChanges(): void {
        foreach (array_reverse($this->undo) as $undo) {
            $undo();
        }
        $this->undo = [];
        Info::set('evo5-game-loaded', null);
        Info::set('evo5-game-started', null);
    }

    #[Test]
    public function counted_games_of_one_person_under_two_spellings_stay_paid(): void {
        $group = $this->oldGroup(['HONZA' => new PlayerPayInfoDto('HONZA', 2, 2), 'Honza' => new PlayerPayInfoDto('Honza', 1, 1)]);
        $codes = [];
        foreach ([4 => 'Honza', 3 => 'HONZA', 2 => 'Honza', 1 => 'Honza'] as $days => $name) {
            $codes[] = SessionGroupWorld::game(
                $group,
                [['id' => null, 'name' => 'A', 'color' => 0, 'people' => [$name], 'ids' => []]],
                new DateTimeImmutable('-' . $days . ' days'),
            );
        }

        $detail = $this->ok('GET', '/groups/' . $group);

        self::assertCount(1, $detail['persons']);
        self::assertSame(array_slice($codes, 0, 3), array_column($detail['payments'], 'code'));
        self::assertSame(1, $detail['persons'][0]['owed']);
    }

    #[Test]
    public function two_people_of_one_running_game_are_not_merged(): void {
        $this->onConsole('loaded', 'aaa-100', [1 => [1 => 'Ela'], 2 => [2 => 'Eva']]);
        $group = $this->ok('POST', '/groups', ['fromGame' => 'evo5-loaded']);
        $people = array_column($group['persons'], 'id', 'name');

        [$status, $refused] = $this->api(
            'POST',
            '/groups/' . $group['id'] . '/people/' . $people['Ela'] . '/merge',
            ['into' => $people['Eva']],
        );

        self::assertSame([409, 'same-game'], [$status, $refused['values']['reason'] ?? null]);
        self::assertCount(2, $this->ok('GET', '/groups/' . $group['id'])['persons']);
    }

    #[Test]
    public function one_account_twice_in_one_request_does_not_fail(): void {
        $group = $this->ok('POST', '/groups', ['name' => 'Účty'])['id'];

        $detail = $this->ok('POST', '/groups/' . $group . '/people', [
            'people' => [['name' => 'Ela', 'code' => '0-AAAAA'], ['name' => 'Elka', 'code' => '0-AAAAA']],
        ]);
        self::assertSame(['Ela'], array_column($detail['persons'], 'name'));

        // Two vests are two people, the account is the first one's
        $vests = $this->ok('POST', '/groups', ['fromPlayers' => [
            ['name' => 'Ola', 'code' => '0-BBBBB', 'vest' => 1],
            ['name' => 'Ola', 'code' => '0-BBBBB', 'vest' => 2],
        ]]);
        self::assertSame(['0-BBBBB', null], array_column($vests['persons'], 'code'));
    }

    #[Test]
    public function a_team_that_is_playing_its_first_game_is_fixed(): void {
        $this->onConsole('started', 'bbb-200', [1 => [1 => 'Ada', 2 => 'Bob'], 2 => [3 => 'Cyril']]);
        $group = $this->ok('POST', '/groups', ['fromGame' => 'evo5-playing']);
        [$first, $second] = $group['teams'];
        self::assertSame([true, true], [$first['fixed'], $second['fixed']]);

        $after = $this->ok(
            'PATCH',
            '/groups/' . $group['id'] . '/people/' . $first['people'][1],
            ['teamId' => $second['id']],
        );

        $teams = array_column($after['teams'], null, 'id');
        self::assertTrue($teams[$first['id']]['retired']);
        self::assertSame($first['people'], $teams[$first['id']]['people']);
        self::assertSame($second['people'], $teams[$second['id']]['people']);
        $live = array_values(array_filter($after['teams'], static fn (array $team) => ! $team['retired']));
        self::assertSame([$first['id'], $second['id']], array_column($live, 'continues'));

        // A team of the running game that was never changed is kept too when it is removed
        $this->onConsole('started', 'bbb-201', [3 => [1 => 'Dan']]);
        $other = $this->ok('POST', '/groups', ['fromGame' => 'evo5-playing']);
        $deleted = $this->ok('DELETE', '/groups/' . $other['id'] . '/teams/' . $other['teams'][0]['id']);
        self::assertSame([true], array_column($deleted['teams'], 'retired'));
    }

    #[Test]
    public function divide_answers_with_teams_that_exist_afterwards(): void {
        $group = SessionGroupWorld::birthday(games: 1);
        $late = $this->ok('POST', '/groups/' . $group . '/people', ['people' => [['name' => 'Pozdní'], ['name' => 'Druhý']]]);
        self::assertCount(10, $late['persons']);

        $answer = $this->ok('POST', '/groups/' . $group . '/teams/divide', ['who' => 'free', 'size' => 5, 'fill' => true]);

        $live = array_column(
            array_filter($answer['group']['teams'], static fn (array $team) => ! $team['retired']),
            'id',
        );
        self::assertNotSame([], $answer['plan']['teams']);
        foreach ($answer['plan']['teams'] as $team) {
            self::assertContains($team['teamId'], $live);
        }
    }

    #[Test]
    public function a_division_is_taken_back_once_and_only_while_the_teams_are_as_it_left_them(): void {
        $code = SessionGroupWorld::game(
            null,
            [
                ['id' => null, 'name' => 'Draci', 'color' => 0, 'people' => ['Ela', 'Filip'], 'ids' => []],
                ['id' => null, 'name' => 'Rysi', 'color' => 1, 'people' => ['Iva', 'Jakub'], 'ids' => []],
            ],
            new DateTimeImmutable('-1 hour'),
        );
        $before = $this->ok('POST', '/groups', ['fromGame' => $code]);
        $group = '/groups/' . $before['id'];
        $shape = static fn (array $answer): array => array_map(
            static fn (array $team): array => [$team['id'], $team['name'], $team['retired'], $team['people']],
            $answer['teams'],
        );
        $division = ['who' => 'all', 'size' => 2, 'fill' => false, 'create' => true];

        $preview = $this->ok('POST', $group . '/teams/divide', [...$division, 'dryRun' => true]);
        $new = array_filter($preview['plan']['teams'], static fn (array $team) => $team['teamId'] === null);
        self::assertSame([2, 2], array_values(array_map(static fn (array $team) => count($team['people']), $new)));
        self::assertSame($shape($before), $shape($this->ok('GET', $group)));

        $divided = $this->ok('POST', $group . '/teams/divide', $division);
        self::assertNotSame($shape($before), $shape($divided['group']));
        $undone = $this->ok('POST', $group . '/teams/divide/undo', ['undo' => $divided['undo']]);
        self::assertSame($shape($before), $shape($undone));
        [$status, $again] = $this->api('POST', $group . '/teams/divide/undo', ['undo' => $divided['undo']]);
        self::assertSame([409, 'nothing-to-undo'], [$status, $again['values']['reason']]);

        // A team renamed since: the division stays
        $divided = $this->ok('POST', $group . '/teams/divide', $division);
        $live = array_values(array_filter($divided['group']['teams'], static fn (array $team) => ! $team['retired']));
        $renamed = $this->ok('PATCH', $group . '/teams/' . $live[0]['id'], ['name' => 'Vlci']);
        [$status, $late] = $this->api('POST', $group . '/teams/divide/undo', ['undo' => $divided['undo']]);
        self::assertSame([409, 'nothing-to-undo'], [$status, $late['values']['reason']]);
        self::assertSame($shape($renamed), $shape($this->ok('GET', $group)));
    }

    #[Test]
    public function reading_the_group_of_the_form_does_not_take_it_over(): void {
        $group = $this->oldGroup([]);

        [$status] = $this->api('GET', '/groups/' . $group . '?peek=1');
        self::assertSame(204, $status);
        self::assertNull(DB::select('session_group_state', '[group_id]')->where('[group_id] = %i', $group)->fetch(false));

        $this->ok('GET', '/groups/' . $group);
        self::assertSame($group, $this->ok('GET', '/groups/' . $group . '?peek=1')['id']);
    }

    #[Test]
    public function a_group_is_not_taken_over_while_a_game_is_being_written(): void {
        $group = $this->oldGroup([]);
        SessionGroupWorld::game(
            $group,
            [['id' => null, 'name' => 'A', 'color' => 0, 'people' => ['Ela'], 'ids' => []]],
            new DateTimeImmutable('-1 hour'),
        );
        $release = $this->holdGameWrites();

        [$status, $refused] = $this->api('GET', '/groups/' . $group);

        self::assertSame([409, 'busy'], [$status, $refused['values']['reason'] ?? null]);
        $release();
        self::assertSame(['Ela'], array_column($this->ok('GET', '/groups/' . $group)['persons'], 'name'));
    }

    #[Test]
    public function people_are_not_merged_while_a_game_is_being_written(): void {
        $group = $this->ok('POST', '/groups', ['name' => 'Zámek'])['id'];
        $people = array_column(
            $this->ok('POST', '/groups/' . $group . '/people', ['people' => [['name' => 'Ela'], ['name' => 'Ola']]])['persons'],
            'id',
            'name',
        );
        $this->holdGameWrites();

        [$status, $refused] = $this->api('POST', '/groups/' . $group . '/people/' . $people['Ela'] . '/merge', ['into' => $people['Ola']]);

        self::assertSame([409, 'busy'], [$status, $refused['values']['reason'] ?? null]);
    }

    #[Test]
    public function without_the_unified_games_the_old_clearing_up_keeps_its_time(): void {
        $cron = function (string $unified): ?string {
            $before = [getenv('LAC_SESSION_GROUPS'), getenv('LAC_UNIFIED_GAMES')];
            putenv('LAC_SESSION_GROUPS=true');
            // Set and empty: unset, `.env` or the variables of the web server would be read instead
            putenv('LAC_UNIFIED_GAMES=' . $unified);
            try {
                $config = require ROOT . 'config/di/environment.php';
            } finally {
                putenv($before[0] === false ? 'LAC_SESSION_GROUPS' : 'LAC_SESSION_GROUPS=' . $before[0]);
                putenv($before[1] === false ? 'LAC_UNIFIED_GAMES' : 'LAC_UNIFIED_GAMES=' . $before[1]);
            }

            return $config['scheduler']['jobs']['clearGroups']['cron'] ?? null;
        };

        self::assertNull($cron(''));
        self::assertSame('30 * * * *', $cron('true'));
    }

    #[Test]
    public function the_clearing_up_leaves_groups_somebody_works_with(): void {
        $renamed = $this->ok('POST', '/groups', ['name' => 'Prázdná'])['id'];
        $this->ok('PATCH', '/groups/' . $renamed, ['name' => 'Na zítra']);
        $this->onConsole('started', 'ccc-300', [1 => [1 => 'Ada']]);
        $playing = $this->ok('POST', '/groups', ['fromGame' => 'evo5-playing'])['id'];
        $loaded = $this->ok('POST', '/groups', ['name' => 'Nahraná'])['id'];
        $this->ok('POST', '/groups/' . $loaded . '/people', ['people' => [['name' => 'Ela']]]);
        $this->service(GroupRepository::class)->recordLoad('ddd-400', $loaded, [], []);
        $old = $this->ok('POST', '/groups', ['name' => 'Dávná'])['id'];
        $this->ok('POST', '/groups/' . $old . '/people', ['people' => [['name' => 'Ola']]]);
        $this->age([$renamed, $playing, $loaded, $old]);
        DB::getConnection()->query(
            'UPDATE [session_group_state] SET [last_activity_at] = %dt WHERE [group_id] = %i',
            new DateTimeImmutable(),
            $renamed,
        );

        $this->clearUp();

        self::assertSame([$renamed => 1, $playing => 1, $loaded => 1, $old => 0], $this->active([$renamed, $playing, $loaded, $old]));
    }

    #[Test]
    public function the_clearing_up_looks_again_before_it_deletes(): void {
        $empty = $this->ok('POST', '/groups', ['name' => 'Prázdná'])['id'];
        $this->age([$empty]);
        // Somebody adds a person after the clearing up read who is in the groups
        $this->after('UNION SELECT', function () use ($empty): void {
            SessionGroupWorld::add($empty, ['Ela']);
        });

        $this->clearUp();

        self::assertCount(1, $this->ok('GET', '/groups/' . $empty)['persons']);
    }

    #[Test]
    public function a_group_that_cannot_be_taken_over_does_not_stop_the_clearing_up(): void {
        $broken = $this->oldGroup([]);
        SessionGroupWorld::game(
            $broken,
            [['id' => null, 'name' => 'A', 'color' => 0, 'people' => ['Ela'], 'ids' => []]],
            new DateTimeImmutable('-3 days'),
        );
        $old = $this->ok('POST', '/groups', ['name' => 'Dávná'])['id'];
        $this->ok('POST', '/groups/' . $old . '/people', ['people' => [['name' => 'Ola']]]);
        $this->age([$broken, $old]);
        // The old group cannot be taken over now: another write holds the games
        $this->holdGameWrites();

        $this->clearUp();

        self::assertSame([$broken => 1, $old => 0], $this->active([$broken, $old]));
    }

    #[Test]
    public function old_groups_are_migrated_only_with_the_switch(): void {
        $group = $this->oldGroup([]);
        SessionGroupWorld::game(
            $group,
            [['id' => null, 'name' => 'A', 'color' => 0, 'people' => ['Ela'], 'ids' => []]],
            new DateTimeImmutable('-1 hour'),
        );
        $this->replace(SessionGroupsSwitch::class, new SessionGroupsSwitch(false, new UnifiedGamesSwitch(true)));
        $tester = new CommandTester(App::getContainer()->createInstance(MigrateGroupsCommand::class));

        self::assertSame(1, $tester->execute([]), $tester->getDisplay());
        self::assertNull(DB::select('session_groups', '*')->where('[id] = %i', $group)->fetch(false));
    }

    #[Test]
    public function a_failure_of_the_group_does_not_stop_the_import_of_the_game(): void {
        $this->onConsole('loaded', 'eee-500', [1 => [2 => 'Kuba'], 2 => [3 => 'Terka']]);
        $group = $this->ok('POST', '/groups', ['fromGame' => 'evo5-loaded'])['id'];
        // A record that cannot be read
        DB::update('session_loads', ['teams' => '5'], ['[group_id] = %i', $group]);
        Info::set('evo5-game-loaded', null);
        $games = (int) DB::select('games', 'COUNT(*)')->fetchSingle(false);

        $this->import($this->resultFile($group));

        self::assertSame($games + 1, (int) DB::select('games', 'COUNT(*)')->fetchSingle(false));
    }

    #[Test]
    public function an_account_is_not_dropped_when_a_name_means_the_same_person(): void {
        $group = $this->ok('POST', '/groups', ['name' => 'Účet'])['id'];
        $this->ok('POST', '/groups/' . $group . '/people', ['people' => [['name' => 'Ela']]]);

        $detail = $this->ok('POST', '/groups/' . $group . '/people', [
            'people'   => [['name' => 'ela', 'code' => '0-CCCCC']],
            'sameName' => 'same',
        ]);

        self::assertSame(['0-CCCCC'], array_column($detail['persons'], 'code'));
    }

    #[Test]
    public function a_game_that_is_another_groups_is_not_taken_from_it(): void {
        $first = $this->ok('POST', '/groups', ['name' => 'Domácí'])['id'];
        $ids = SessionGroupWorld::add($first, ['Ela']);
        $code = SessionGroupWorld::game(
            null,
            [['id' => null, 'name' => 'A', 'color' => 0, 'people' => ['Ela', 'Filip'], 'ids' => $ids]],
            new DateTimeImmutable('-1 hour'),
        );

        [$status, $refused] = $this->api('POST', '/groups', ['fromGame' => $code]);

        self::assertSame(
            [409, 'has-group', $first],
            [$status, $refused['values']['reason'] ?? null, $refused['values']['groupId'] ?? null],
        );
        self::assertCount(1, $this->ok('GET', '/groups/' . $first)['gamesPlayed']);
    }

    #[Test]
    public function two_windows_make_one_group_of_a_running_game(): void {
        $this->onConsole('loaded', 'fff-600', [1 => [1 => 'Ada']]);
        $other = $this->ok('POST', '/groups', ['name' => 'Druhé okno'])['id'];
        // The other window records the game after this one looked at it
        $this->after('session_loads', function () use ($other): void {
            $this->service(GroupRepository::class)->recordLoad('fff-600', $other, [], []);
        });

        [$status, $refused] = $this->api('POST', '/groups', ['fromGame' => 'evo5-loaded']);

        self::assertSame([409, 'has-group'], [$status, $refused['values']['reason'] ?? null]);
        self::assertSame($other, (int) DB::select('session_loads', '[group_id]')->where('[load_id] = %s', 'fff-600')->fetchSingle(false));
    }

    #[Test]
    public function a_merge_keeps_the_team_the_prepared_game_and_the_marks(): void {
        $group = SessionGroupWorld::birthday(games: 1);
        $before = $this->ok('GET', '/groups/' . $group);
        [$red, $green] = $before['teams'];
        $old = $red['people'][0];
        $added = $this->ok('POST', '/groups/' . $group . '/people', ['people' => [['name' => 'Nový'], ['name' => 'Jiný']]]);
        [$new, $other] = array_slice(array_column($added['persons'], 'id'), -2);
        DB::insert('session_distinct', ['member_id' => min($old, $other), 'other_id' => max($old, $other)]);
        DB::insert('session_queue', [
            'group_id'   => $group,
            'sort'       => 0,
            'origin'     => 'people',
            'sides'      => json_encode([
                ['color' => 0, 'teamId' => null, 'people' => [$old]],
                ['color' => 1, 'teamId' => null, 'people' => [$new]],
            ], JSON_THROW_ON_ERROR),
            'created_at' => new DateTimeImmutable(),
        ]);

        // `$old` has played, so it goes into `$new`, who is in no team
        $after = $this->ok('POST', '/groups/' . $group . '/people/' . $old . '/merge', ['into' => $new]);

        $teams = array_column($after['teams'], null, 'id');
        self::assertSame([$red['id'], $green['id']], array_keys($teams));
        self::assertFalse($teams[$red['id']]['retired']);
        self::assertContains($new, $teams[$red['id']]['people']);
        self::assertSame([$new], array_merge(...array_column($after['queue'][0]['sides'], 'people')));
        self::assertSame(
            [['member_id' => min($new, $other), 'other_id' => max($new, $other)]],
            array_map(
                static fn ($row) => ['member_id' => (int) $row->member_id, 'other_id' => (int) $row->other_id],
                DB::select('session_distinct', '*')->where('[member_id] IN %in', [$new, $other])->fetchAll(cache: false),
            ),
        );
    }

    #[Test]
    public function a_group_restored_in_the_settings_stays_and_other_windows_hear_of_it(): void {
        $group = $this->ok('POST', '/groups', ['name' => 'Obnovená'])['id'];
        SessionGroupWorld::add($group, ['Ela']);
        $old = $this->oldGroup([]);
        SessionGroupWorld::game(
            $old,
            [['id' => null, 'name' => 'A', 'color' => 0, 'people' => ['Ola'], 'ids' => []]],
            new DateTimeImmutable('-3 days'),
        );
        $this->ok('POST', '/groups/' . $group . '/archive');
        DB::update(GameGroup::TABLE, ['active' => 0], ['[id_group] = %i', $old]);
        $this->age([$group, $old]);
        $this->hub->published = [];

        foreach ([$group, $old] as $id) {
            ModelRepository::clearInstances();
            $this->ok('POST', '/gameGroups/' . $id, ['active' => 1]);
        }
        $this->clearUp();

        self::assertSame([$group => 1, $old => 1], $this->active([$group, $old]));
        self::assertContains($group, array_column(array_column($this->hub->published, 'data'), 'id'));
    }

    #[Test]
    public function the_way_back_names_the_payments_it_loses(): void {
        $group = $this->ok('POST', '/groups', ['name' => 'Placená'])['id'];
        [$ela] = SessionGroupWorld::add($group, ['Ela']);
        DB::insert('session_payments', ['member_id' => $ela, 'game_code' => null, 'paid_at' => new DateTimeImmutable()]);

        $changes = new CutoverBaseline(DB::getConnection())->changes();

        self::assertContains('Ela (Placená)', $changes['session_payments']['new'] ?? []);
    }

    #[Test]
    public function a_long_nickname_of_an_account_can_be_changed_without_sending_the_account(): void {
        $group = $this->ok('POST', '/groups', ['name' => 'Přezdívky'])['id'];
        $detail = $this->ok('POST', '/groups/' . $group . '/people', [
            'people' => [['name' => 'Velmi dlouhá přezdívka hráče', 'code' => '0-DDDDD'], ['name' => 'Ela']],
        ]);
        [$long, $short] = array_column($detail['persons'], 'id');

        $after = $this->ok('PATCH', '/groups/' . $group . '/people/' . $long, ['name' => 'Jiná dlouhá přezdívka hráče']);

        self::assertSame('Jiná dlouhá přezdívka hráče', $after['persons'][0]['name']);
        self::assertSame(422, $this->api('PATCH', '/groups/' . $group . '/people/' . $short, ['name' => 'Příliš dlouhé jméno hráče'])[0]);
    }

    #[Test]
    public function what_a_later_entry_of_one_request_says_about_a_new_person_is_kept(): void {
        $group = $this->ok('POST', '/groups', ['name' => 'Dvakrát'])['id'];

        $detail = $this->ok('POST', '/groups/' . $group . '/people', [
            'people' => [
                ['name' => 'Ela', 'code' => '0-EEEEE', 'stars' => 2],
                ['name' => 'Ela', 'code' => '0-EEEEE', 'preferredVest' => 8],
                ['name' => 'Ola'],
                ['name' => 'ola', 'stars' => 5],
            ],
            'sameName' => 'same',
        ]);

        self::assertSame([[2, 8], [5, null]], array_map(
            static fn (array $person) => [$person['stars'], $person['preferredVest']],
            $detail['persons'],
        ));
    }

    #[Test]
    public function a_number_that_does_not_fit_is_refused(): void {
        self::assertSame(7, new Input(['id' => '007'])->int('id'));

        $this->expectException(GroupError::class);

        new Input(['id' => '9223372036854775808'])->int('id');
    }

    #[Test]
    public function the_clearing_up_leaves_a_group_alone_when_the_consoles_cannot_be_read(): void {
        $group = $this->ok('POST', '/groups', ['name' => 'Nečitelná'])['id'];
        SessionGroupWorld::add($group, ['Ela']);
        $this->age([$group]);
        Info::set('evo5-game-loaded', null);
        Info::set('evo5-game-started', null);
        $connection = DB::getConnection()->connection;
        $events = $connection->onEvent;
        $connection->onEvent[] = static function (Event $event): void {
            if (str_contains($event->sql, 'evo5-game-')) {
                throw new RuntimeException('The state of the console cannot be read.');
            }
        };
        $this->undo[] = static function () use ($connection, $events): void {
            $connection->onEvent = $events;
        };

        $this->clearUp();

        self::assertSame([$group => 1], $this->active([$group]));
    }

    #[Test]
    public function a_group_is_taken_over_with_its_name_and_state_of_that_moment(): void {
        $group = $this->oldGroup([]);
        $read = $this->service(GroupRepository::class)->find($group);
        self::assertNotNull($read);
        // The old endpoint writes between the reading of the group and its taking over
        DB::update(GameGroup::TABLE, ['name' => 'Přejmenovaná', 'active' => 0], ['[id_group] = %i', $group]);
        ModelRepository::clearInstances();

        $this->service(GroupChanges::class)->adopt($read);

        $adopted = DB::select('session_groups', '[name], [active]')->where('[id] = %i', $group)->fetch(false);
        self::assertInstanceOf(Row::class, $adopted);
        self::assertSame(['Přejmenovaná', 0], [$adopted->name, (int) $adopted->active]);
        self::assertNotNull(
            DB::select('session_group_state', '[archived_at]')->where('[group_id] = %i', $group)->fetchSingle(false),
        );
    }

    #[Test]
    public function an_old_group_without_a_name_is_taken_over_under_its_date(): void {
        $group = $this->oldGroup([]);
        DB::update(GameGroup::TABLE, ['name' => '', 'created_at' => new DateTimeImmutable('2019-03-05 14:30:00')], ['[id_group] = %i', $group]);
        ModelRepository::clearInstances();
        $read = $this->service(GroupRepository::class)->find($group);
        self::assertNotNull($read);

        $this->service(GroupChanges::class)->adopt($read);

        foreach ([['session_groups', '[id]'], [GameGroup::TABLE, '[id_group]']] as [$table, $key]) {
            self::assertSame('Skupina 05.03.2019 14:30', DB::select($table, '[name]')->where($key . ' = %i', $group)->fetchSingle(false), $table);
        }
    }

    #[Test]
    public function a_running_game_that_is_paid_stays_ticked_and_is_not_paid_twice(): void {
        $this->onConsole('started', 'ggg-700', [1 => [1 => 'Ada'], 2 => [2 => 'Bob']]);
        $group = $this->ok('POST', '/groups', ['fromGame' => 'evo5-playing']);
        [$ada, $bob] = array_column($group['persons'], 'id');
        $path = '/groups/' . $group['id'] . '/payments';
        $cell = ['cells' => [['personId' => $ada, 'code' => 'evo5-playing', 'paid' => true]]];

        $this->ok('POST', $path, $cell);
        $twice = $this->ok('POST', $path, $cell);
        self::assertSame([['personId' => $ada, 'code' => 'evo5-playing']], $twice['payments']);

        $this->ok('POST', $path, ['game' => 'evo5-playing']);
        $all = $this->ok('POST', $path, ['game' => 'evo5-playing']);
        self::assertSame(
            [['personId' => $ada, 'code' => 'evo5-playing'], ['personId' => $bob, 'code' => 'evo5-playing']],
            $all['payments'],
        );

        $cell['cells'][0]['paid'] = false;
        self::assertSame([['personId' => $bob, 'code' => 'evo5-playing']], $this->ok('POST', $path, $cell)['payments']);
    }

    #[Test]
    public function the_same_undo_sent_twice_takes_back_once(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $path = '/groups/' . $group . '/payments';
        $this->ok('POST', $path, ['everybody' => 1]);
        $two = $this->ok('POST', $path, ['everybody' => 2]);

        $this->ok('POST', $path . '/undo', ['undo' => $two['undo']]);
        $after = $this->ok('POST', $path . '/undo', ['undo' => $two['undo']]);

        self::assertSame(array_fill(0, 8, 1), array_column($after['persons'], 'prepaid'));
    }

    #[Test]
    public function payments_saved_through_the_old_endpoint_reach_the_session_group(): void {
        $group = $this->oldGroup(['Ela' => new PlayerPayInfoDto('Ela', 3, 1)]);
        $codes = [];
        foreach ([3, 2, 1] as $days) {
            $codes[] = SessionGroupWorld::game(
                $group,
                [['id' => null, 'name' => 'A', 'color' => 0, 'people' => ['Ela'], 'ids' => []]],
                new DateTimeImmutable('-' . $days . ' days'),
            );
        }
        self::assertSame([$codes[0]], array_column($this->ok('GET', '/groups/' . $group)['payments'], 'code'));
        $save = function (array $paid) use ($group): void {
            ModelRepository::clearInstances();
            $payment = [];
            foreach ($paid as $name => $games) {
                $payment[$name] = ['playerName' => $name, 'gamesPlayed' => 3, 'gamesPaid' => $games];
            }
            $this->ok('POST', '/gameGroups/' . $group, ['meta' => ['payment' => $payment]]);
        };

        $save(['Ela' => 3, 'Host' => 1]);
        $save(['Ela' => 3, 'Host' => 1]);

        $detail = $this->ok('GET', '/groups/' . $group);
        $people = array_column($detail['persons'], 'id', 'name');
        self::assertSame(
            [...array_map(static fn (string $code) => [$people['Ela'], $code], $codes), [$people['Host'], null]],
            array_map(static fn (array $payment) => [$payment['personId'], $payment['code']], $detail['payments']),
        );

        $save(['Ela' => 2, 'Host' => 0]);

        self::assertSame(
            [$codes[0], $codes[1]],
            array_column($this->ok('GET', '/groups/' . $group)['payments'], 'code'),
        );
    }

    #[Test]
    public function payments_sent_with_bringing_a_group_back_are_counted(): void {
        $group = $this->oldGroup([]);
        SessionGroupWorld::game(
            $group,
            [['id' => null, 'name' => 'A', 'color' => 0, 'people' => ['Ela'], 'ids' => []]],
            new DateTimeImmutable('-3 days'),
        );
        DB::update(GameGroup::TABLE, ['active' => 0], ['[id_group] = %i', $group]);
        ModelRepository::clearInstances();

        $this->ok('POST', '/gameGroups/' . $group, [
            'active' => 1,
            'meta'   => ['payment' => ['Ela' => ['playerName' => 'Ela', 'gamesPlayed' => 1, 'gamesPaid' => 1]]],
        ]);

        self::assertCount(1, $this->ok('GET', '/groups/' . $group)['payments']);
    }

    /**
     * @param array<string,PlayerPayInfoDto> $payments
     *
     * @return int A group of the old drawer
     */
    private function oldGroup(array $payments): int {
        $group = new GameGroup();
        $group->name = 'Stará skupina';
        $group->setMeta(['payment' => $payments]);
        self::assertTrue($group->save());

        return (int) $group->id;
    }

    /**
     * @param list<int> $groups Made long ago and not touched since
     */
    private function age(array $groups): void {
        $long = new DateTimeImmutable('-30 hours');
        DB::getConnection()->query('UPDATE [session_group_state] SET [last_activity_at] = %dt WHERE [group_id] IN %in', $long, $groups);
        DB::getConnection()->query('UPDATE [game_groups] SET [created_at] = %dt WHERE [id_group] IN %in', $long, $groups);
    }

    private function clearUp(): void {
        ModelRepository::clearInstances();
        $this->service(CommandBus::class)->dispatch(new ClearGroupsCommand());
    }

    /**
     * @param list<int> $groups
     *
     * @return array<int,int> Whether each group is active
     */
    private function active(array $groups): array {
        $active = [];
        foreach ($groups as $id) {
            $value = DB::select(GameGroup::TABLE, '[active]')->where('[id_group] = %i', $id)->fetchSingle(false);
            self::assertNotNull($value, 'The group ' . $id . ' was deleted.');
            $active[$id] = (int) $value;
        }

        return $active;
    }

    /** Run `$then` once, after the first query that contains `$sql` */
    private function after(string $sql, Closure $then): void {
        $connection = DB::getConnection()->connection;
        $events = $connection->onEvent;
        $done = false;
        $connection->onEvent[] = static function (Event $event) use ($sql, $then, &$done): void {
            if ( ! $done && str_contains($event->sql, $sql)) {
                $done = true;
                $then();
            }
        };
        $this->undo[] = static function () use ($connection, $events): void {
            $connection->onEvent = $events;
        };
    }

    /**
     * @param class-string $type
     */
    private function replace(string $type, object $service): void {
        $container = App::getContainer();
        $name = $container->findByType($type)[0] ?? self::fail('No service ' . $type);
        $before = $container->getService($name);
        $container->removeService($name);
        $container->addService($name, $service);
        $this->undo[] = static function () use ($container, $name, $before): void {
            $container->removeService($name);
            $container->addService($name, $before);
        };
    }

    /**
     * Another process writes a game and does not finish.
     *
     * @return Closure(): void Lets it finish
     */
    private function holdGameWrites(): Closure {
        // Nobody waits for it here
        $this->replace(
            GameWriteLock::class,
            new GameWriteLock(DB::getConnection(), $this->service(CutoverState::class), 0),
        );
        // What was built with the lock that waits is built again
        self::switches(true);
        $other = new PDO(
            sprintf('mysql:host=%s;port=%s;dbname=%s', getenv('DB_HOST'), getenv('DB_PORT') ?: '3306', getenv('DB_NAME')),
            (string) getenv('DB_USER'),
            (string) getenv('DB_PASSWORD'),
        );
        $locked = $other->query("SELECT GET_LOCK(CONCAT(DATABASE(), ':unified-game-import'), 0)");
        self::assertNotFalse($locked);
        self::assertSame('1', (string) $locked->fetchColumn());
        $release = static function () use (&$other): void {
            $other?->query("SELECT RELEASE_LOCK(CONCAT(DATABASE(), ':unified-game-import'))");
            $other = null;
        };
        $this->undo[] = $release;

        return $release;
    }

    /**
     * The result file of the game loaded for the group, as the console writes the load's data back into it.
     */
    private function resultFile(int $groupId): string {
        [$hash] = explode('-', (string) DB::select('session_loads', '[load_id]')->where('[group_id] = %i', $groupId)->fetchSingle(false));
        preg_match('/^TIMING\{[^,]+,[^,]+,[^,]+,\s*(\d+)/m', (string) file_get_contents(self::RESULT), $match);
        $loadTime = (DateTimeImmutable::createFromFormat('YmdHis', $match[1] ?? '') ?: self::fail('No start'))->getTimestamp() - 60;
        DB::update('session_loads', ['load_id' => $hash . '-' . $loadTime], ['[group_id] = %i', $groupId]);
        $meta = json_encode(
            ['hash' => $hash, 'loadTime' => $loadTime, 'mode' => '3-TEAM-TMA', 'group' => $groupId],
            JSON_THROW_ON_ERROR,
        );
        $content = preg_replace(
            '/^GROUP\{[^}#]*\}#/m',
            'GROUP{,' . base64_encode((string) gzdeflate((string) gzdeflate($meta))) . '}#',
            (string) file_get_contents(self::RESULT),
        );
        $file = sys_get_temp_dir() . '/lac-review-' . bin2hex(random_bytes(6)) . '.game';
        file_put_contents($file, $content);
        $this->undo[] = static function () use ($file): void {
            @unlink($file);
        };

        return $file;
    }

    private function import(string $file): void {
        clearstatcache();
        ModelRepository::clearInstances();
        $version = new ResultFileVersionFactory()->fromFile($file);
        App::getContainer()->getByType(ResultFileImportStateRepository::class)
            ->saveSeen($version, 'evo5', ResultFileImportStatus::QUEUED, new DateTimeImmutable());
        $result = App::getContainer()->createInstance(ImportResultFileCommandHandler::class)->handle(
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
        self::assertSame(ResultFileImportStatus::IMPORTED, $result->status, $result->error ?? (string) $result->event);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return T
     */
    private function service(string $type): object {
        return App::getServiceByType($type) ?? self::fail('No service ' . $type);
    }
}
