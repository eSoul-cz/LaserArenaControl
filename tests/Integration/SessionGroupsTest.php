<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\CQRS\Commands\ClearGroupsCommand;
use App\Groups\Application\GroupAdoption;
use App\Groups\Infrastructure\GroupRepository;
use App\Models\GameGroup;
use App\Models\Group\PlayerPayInfoDto;
use DateTimeImmutable;
use DateTimeInterface;
use Dibi\Event;
use Lsr\Core\App;
use Lsr\CQRS\CommandBus;
use Lsr\Db\DB;
use Lsr\Orm\ModelRepository;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\InProcessClient;
use Tests\Support\SessionGroupApi;
use Tests\Support\SessionGroupsOn;
use Tests\Support\SessionGroupWorld;
use Tests\Support\UnifiedGamesSandbox;

/**
 * The session groups through their endpoints, on empty unified game tables.
 */
final class SessionGroupsTest extends TestCase
{
    use UnifiedGamesSandbox;
    use SessionGroupsOn;
    use SessionGroupApi;

    #[Test]
    public function people_of_one_name_are_one_person_unless_the_staff_says_otherwise(): void {
        $group = $this->api('POST', '/groups', ['name' => 'Narozeniny'])[1];
        $path = '/groups/' . $group['id'] . '/people';
        $honza = $this->api('POST', $path, ['people' => [['name' => 'Honza']]])[1]['persons'][0]['id'];

        [$status, $refused] = $this->api('POST', $path, ['people' => [['name' => ' honza ']]]);
        self::assertSame(409, $status);
        self::assertSame(['reason' => 'same-name', 'existing' => [$honza], 'suggestion' => 'honza 2', 'index' => 0], $refused['values']);
        self::assertCount(1, $this->api('GET', '/groups/' . $group['id'])[1]['persons']);

        self::assertCount(1, $this->api('POST', $path, ['people' => [['name' => 'HONZA']], 'sameName' => 'same'])[1]['persons']);
        $persons = $this->api('POST', $path, ['people' => [['name' => 'Honza']], 'sameName' => 'new'])[1]['persons'];
        self::assertSame(['Honza', 'Honza 2'], array_column($persons, 'displayName'));
        self::assertSame(422, $this->api('POST', $path, ['people' => [['name' => 'Příliš dlouhé jméno hráče']]])[0]);
    }

    #[Test]
    public function other_people_in_a_team_with_a_game_make_a_new_team_that_continues_it(): void {
        $groupId = SessionGroupWorld::birthday(games: 1);
        $before = $this->api('GET', '/groups/' . $groupId)[1];
        [$red, $green] = $before['teams'];
        self::assertTrue($red['fixed']);
        $moved = $red['people'][0];

        $after = $this->api('PATCH', '/groups/' . $groupId . '/people/' . $moved, ['teamId' => $green['id']])[1];

        $teams = array_column($after['teams'], null, 'id');
        self::assertTrue($teams[$red['id']]['retired']);
        self::assertTrue($teams[$green['id']]['retired']);
        self::assertSame($red['people'], $teams[$red['id']]['people']);
        $new = array_values(array_filter($after['teams'], static fn (array $team) => ! $team['retired']));
        self::assertSame([$red['id'], $green['id']], array_column($new, 'continues'));
        self::assertSame([array_slice($red['people'], 1), [...$green['people'], $moved]], array_column($new, 'people'));
        // The finished game stays with the teams that played it
        self::assertSame([$red['id'], $green['id']], array_column($after['gamesPlayed'][0]['sides'], 'teamId'));
        self::assertGreaterThan($before['revision'], $after['revision']);
        $events = array_map(
            static fn (array $event) => ['type' => $event['type'], 'data' => $event['data']],
            $this->hub->published,
        );
        self::assertContains(['type' => 'groups', 'data' => ['id' => $groupId, 'revision' => $after['revision']]], $events);
    }

    #[Test]
    public function a_group_made_from_a_game_has_its_people_and_sides_and_the_game(): void {
        $code = SessionGroupWorld::game(
            null,
            [
                ['id' => null, 'name' => 'Draci', 'color' => 0, 'people' => ['Ela', 'Filip'], 'ids' => []],
                ['id' => null, 'name' => 'Rysi', 'color' => 1, 'people' => ['Iva', 'Jakub'], 'ids' => []],
            ],
            new DateTimeImmutable('-1 hour'),
        );

        [$status, $group] = $this->api('POST', '/groups', ['fromGame' => $code]);

        self::assertSame(200, $status, (string) json_encode($group, JSON_UNESCAPED_UNICODE));
        self::assertSame(['Ela', 'Filip', 'Iva', 'Jakub'], array_column($group['persons'], 'name'));
        self::assertSame([1, 1, 1, 1], array_column($group['persons'], 'played'));
        self::assertSame(['Draci', 'Rysi'], array_column($group['teams'], 'name'));
        self::assertSame([true, true], array_column($group['teams'], 'fixed'));
        self::assertSame($code, $group['gamesPlayed'][0]['code']);
        self::assertSame(array_column($group['persons'], 'id'), array_column($group['gamesPlayed'][0]['players'], 'personId'));
        self::assertSame($group['id'], (int) DB::select('games', '[group_id]')->where('[code] = %s', $code)->fetchSingle(false));
        [$status, $refused] = $this->api('POST', '/groups', ['fromGame' => $code]);
        self::assertSame([409, 'has-group'], [$status, $refused['values']['reason']]);
    }

    #[Test]
    public function merging_two_people_moves_games_and_payments_and_refuses_two_who_played_together(): void {
        $groupId = SessionGroupWorld::birthday(games: 1);
        $persons = $this->api('GET', '/groups/' . $groupId)[1]['persons'];
        [$kuba, $terka] = [$persons[0]['id'], $persons[1]['id']];
        [$status, $refused] = $this->api('POST', '/groups/' . $groupId . '/people/' . $kuba . '/merge', ['into' => $terka]);
        self::assertSame([409, 'same-game'], [$status, $refused['values']['reason']]);

        $late = $this->api('POST', '/groups/' . $groupId . '/people', ['people' => [['name' => 'Kubáš']]])[1]['persons'][8]['id'];
        self::assertSame([$late], $this->person($groupId, $kuba)['similarTo']);
        $team = $this->api('POST', '/groups/' . $groupId . '/people', ['people' => [['name' => 'Terez'], ['name' => 'Tereza']]])[1];
        [$terez, $tereza] = array_slice(array_column($team['persons'], 'id'), -2);
        self::assertSame([$tereza], array_column($team['persons'], 'similarTo', 'id')[$terez]);
        // In one team they are certainly two
        $team = $this->api('POST', '/groups/' . $groupId . '/teams', ['people' => [$terez, $tereza]])[1];
        self::assertSame([], array_column($team['persons'], 'similarTo', 'id')[$terez]);
        DB::insert('session_payments', ['member_id' => $kuba, 'game_code' => null, 'paid_at' => new DateTimeImmutable()]);

        $after = $this->api('POST', '/groups/' . $groupId . '/people/' . $kuba . '/merge', ['into' => $late])[1];

        self::assertCount(10, $after['persons']);
        $merged = array_column($after['persons'], null, 'id')[$late];
        self::assertSame([1, 0], [$merged['played'], $merged['owed']]);
        self::assertNotNull($merged['teamId']);
        self::assertSame($late, $after['gamesPlayed'][0]['players'][0]['personId']);
    }

    #[Test]
    public function the_last_merge_is_taken_back_once_with_everything_it_moved(): void {
        $group = SessionGroupWorld::birthday(games: 2);
        $path = '/groups/' . $group;
        $people = $this->people($group);
        [$kuba, $terka] = [$people['Kuba'], $people['Terka']];
        $late = $this->api('POST', $path . '/people', ['people' => [['name' => 'Kubáš']]])[1]['persons'][8]['id'];
        $red = $this->ok('GET', $path)['teams'][0];
        $this->ok('PATCH', $path . '/people/' . $kuba, ['stars' => 3, 'preferredVest' => 4, 'code' => '1-AAAAA']);
        $this->ok('POST', $path . '/people/' . $kuba . '/distinct', ['from' => $terka]);
        $this->ok('POST', $path . '/queue', ['origin' => 'teams', 'sides' => [['color' => 0, 'teamId' => $red['id']]]]);
        $this->ok('POST', $path . '/payments', ['cells' => [['personId' => $kuba, 'code' => $this->ok('GET', $path)['gamesPlayed'][0]['code'], 'paid' => true]]]);
        DB::insert('session_payments', ['member_id' => $kuba, 'game_code' => null, 'paid_at' => new DateTimeImmutable()]);
        $before = $this->stored($group);

        $merged = $this->ok('POST', $path . '/people/' . $kuba . '/merge', ['into' => $late]);
        self::assertNotContains($kuba, array_column($merged['persons'], 'id'));

        [$status, $refused] = $this->api('POST', $path . '/merge/undo', ['undo' => 'somebody-elses']);
        self::assertSame([409, 'nothing-to-undo'], [$status, $refused['values']['reason']]);

        $back = $this->ok('POST', $path . '/merge/undo', ['undo' => $merged['undo']]);

        self::assertSame($before, $this->stored($group));
        self::assertContains($kuba, array_column($back['persons'], 'id'));
        [$status, $refused] = $this->api('POST', $path . '/merge/undo', ['undo' => $merged['undo']]);
        self::assertSame([409, 'nothing-to-undo'], [$status, $refused['values']['reason']]);
    }

    #[Test]
    public function a_merge_is_taken_back_after_the_team_it_made_has_played(): void {
        $group = SessionGroupWorld::birthday(games: 1);
        $path = '/groups/' . $group;
        $people = $this->people($group);
        $late = array_column($this->ok('POST', $path . '/people', ['people' => [['name' => 'Kubáš']]])['persons'], 'id', 'displayName')['Kubáš'];
        $merged = $this->ok('POST', $path . '/people/' . $people['Kuba'] . '/merge', ['into' => $late]);
        DB::getConnection()->query('UPDATE [session_teams] SET [fixed_at] = NOW() WHERE [group_id] = %i AND [fixed_at] IS NULL', $group);

        $back = $this->ok('POST', $path . '/merge/undo', ['undo' => $merged['undo']]);

        self::assertContains($people['Kuba'], array_column($back['persons'], 'id'));
    }

    #[Test]
    public function a_merge_is_not_taken_back_over_somebody_who_goes_by_that_name_now(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $path = '/groups/' . $group;
        $people = $this->people($group);
        $merged = $this->ok('POST', $path . '/people/' . $people['Kuba'] . '/merge', ['into' => $people['Terka']]);
        $this->ok('PATCH', $path . '/people/' . $people['Terka'], ['name' => 'Kuba']);

        self::assertSame(409, $this->api('POST', $path . '/merge/undo', ['undo' => $merged['undo']])[0]);
    }

    #[Test]
    public function only_the_last_merge_of_a_group_can_be_taken_back(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $path = '/groups/' . $group;
        $people = $this->people($group);

        $first = $this->ok('POST', $path . '/people/' . $people['Kuba'] . '/merge', ['into' => $people['Terka']]);
        $second = $this->ok('POST', $path . '/people/' . $people['Míša'] . '/merge', ['into' => $people['Šimon']]);

        self::assertSame(409, $this->api('POST', $path . '/merge/undo', ['undo' => $first['undo']])[0]);
        $names = array_keys(array_column($this->ok('POST', $path . '/merge/undo', ['undo' => $second['undo']])['persons'], 'id', 'displayName'));
        self::assertContains('Míša', $names);
        self::assertNotContains('Kuba', $names);
    }

    /**
     * What is stored about the people, teams, prepared games, payments and results of a group.
     *
     * @return array<string,list<array<string,mixed>>>
     */
    private function stored(int $group): array {
        $members = 'SELECT [id] FROM [roster_members] WHERE [session_group_id] = %i';
        $rows = [];
        foreach ([
            'members'    => ['SELECT * FROM [roster_members] WHERE [session_group_id] = %i ORDER BY [id]', $group],
            'people'     => ['SELECT * FROM [session_people] WHERE [group_id] = %i ORDER BY [member_id]', $group],
            'distinct'   => ['SELECT * FROM [session_distinct] WHERE [member_id] IN (' . $members . ') ORDER BY [member_id], [other_id]', $group],
            'payments'   => ['SELECT * FROM [session_payments] WHERE [member_id] IN (' . $members . ') ORDER BY [id]', $group],
            'teams'      => ['SELECT * FROM [session_teams] WHERE [group_id] = %i ORDER BY [id]', $group],
            'teamPeople' => [
                'SELECT [p.*] FROM [session_team_people] [p] JOIN [session_teams] [t] ON [t.id] = [p.team_id] WHERE [t.group_id] = %i ORDER BY [p.team_id], [p.member_id]',
                $group,
            ],
            'queue'      => ['SELECT * FROM [session_queue] WHERE [group_id] = %i ORDER BY [id]', $group],
            'results'    => ['SELECT [id], [roster_member_id] FROM [game_players] WHERE [roster_member_id] IN (' . $members . ') ORDER BY [id]', $group],
        ] as $name => $query) {
            $rows[$name] = array_map(
                static fn ($row): array => array_map(
                    static fn ($value) => $value instanceof DateTimeInterface ? $value->format('Y-m-d H:i:s') : $value,
                    $row->toArray(),
                ),
                DB::getConnection()->query(...$query)->fetchAll(),
            );
        }

        return $rows;
    }

    #[Test]
    public function a_merge_stays_while_a_team_it_made_has_other_people_than_it_left_there(): void {
        $group = SessionGroupWorld::birthday(games: 1);
        $path = '/groups/' . $group;
        $people = array_column($this->api('GET', $path)[1]['persons'], 'id', 'name');
        // Both teams played. Kuba's other entry is in the second one, so he leaves the first: a new team continues it
        $second = $this->api('GET', $path)[1]['teams'][1]['id'];
        $twin = $this->api('POST', $path . '/people', ['people' => [['name' => 'Kubáš', 'teamId' => $second]]])[1]['persons'][8]['id'];
        $merged = $this->api('POST', $path . '/people/' . $people['Kuba'] . '/merge', ['into' => $twin])[1];
        $made = array_find(
            $this->api('GET', $path)[1]['teams'],
            static fn (array $team) => ! $team['retired'] && in_array($people['Terka'], $team['people'], true),
        );
        $team = $made['id'];
        $refused = function () use ($group, $path, $merged): void {
            $now = $this->stored($group);
            [$status, $answer] = $this->api('POST', $path . '/merge/undo', ['undo' => $merged['undo']]);
            self::assertSame([409, 'changed'], [$status, $answer['values']['reason'] ?? null]);
            self::assertSame($now, $this->stored($group));
        };

        $this->api('PATCH', $path . '/people/' . $people['Terka'], ['teamId' => null]);
        $refused();
        $this->api('PATCH', $path . '/people/' . $people['Terka'], ['teamId' => $team]);
        $late = $late = $this->api('POST', $path . '/people', ['people' => [['name' => 'Posila', 'teamId' => $team]]])[1]['persons'];
        $refused();

        // Once the team is as the merge left it, the whole merge goes back
        $this->api('PATCH', $path . '/people/' . array_column($late, 'id', 'name')['Posila'], ['teamId' => null]);
        self::assertSame(200, $this->api('POST', $path . '/merge/undo', ['undo' => $merged['undo']])[0]);
        $teams = array_filter($this->api('GET', $path)[1]['teams'], static fn (array $team) => ! $team['retired']);
        self::assertContains(
            [$people['Kuba'], $people['Terka'], $people['Míša'], $people['Šimon']],
            array_column($teams, 'people'),
        );
    }

    #[Test]
    public function a_merge_stays_once_a_payment_it_moved_was_cancelled(): void {
        $group = SessionGroupWorld::birthday(games: 2);
        $path = '/groups/' . $group;
        $detail = $this->api('GET', $path)[1];
        $kuba = $detail['persons'][0]['id'];
        $code = $detail['gamesPlayed'][0]['code'];
        $late = $this->api('POST', $path . '/people', ['people' => [['name' => 'Kubáš']]])[1]['persons'][8]['id'];
        $cell = static fn (int $person, bool $paid) => ['cells' => [['personId' => $person, 'code' => $code, 'paid' => $paid]]];
        $this->api('POST', $path . '/payments', $cell($kuba, true));
        $merged = $this->api('POST', $path . '/people/' . $kuba . '/merge', ['into' => $late])[1];
        // The money was given back
        $this->api('POST', $path . '/payments', $cell($late, false));
        $now = $this->stored($group);

        [$status, $refused] = $this->api('POST', $path . '/merge/undo', ['undo' => $merged['undo']]);

        self::assertSame([409, 'changed'], [$status, $refused['values']['reason'] ?? null]);
        self::assertSame($now, $this->stored($group));
    }

    #[Test]
    public function a_merge_stays_once_somebody_else_has_the_account_that_would_go_back(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $path = '/groups/' . $group;
        $people = array_column($this->api('GET', $path)[1]['persons'], 'id', 'name');
        $this->api('PATCH', $path . '/people/' . $people['Kuba'], ['code' => '1-AAAAA']);
        $this->api('PATCH', $path . '/people/' . $people['Terka'], ['code' => '1-BBBBB']);
        $merged = $this->api('POST', $path . '/people/' . $people['Kuba'] . '/merge', ['into' => $people['Terka']])[1];
        $this->api('PATCH', $path . '/people/' . $people['Míša'], ['code' => '1-AAAAA']);
        $now = $this->stored($group);

        [$status, $refused] = $this->api('POST', $path . '/merge/undo', ['undo' => $merged['undo']]);

        self::assertSame([409, 'changed'], [$status, $refused['values']['reason'] ?? null]);
        self::assertSame($now, $this->stored($group));
    }

    #[Test]
    public function archived_and_restored_groups_are_listed_by_their_state(): void {
        $school = SessionGroupWorld::school(games: 1);
        $birthday = SessionGroupWorld::birthday();

        $this->api('POST', '/groups/' . $school . '/archive');

        self::assertSame([$birthday], array_column($this->api('GET', '/groups')[1]['groups'], 'id'));
        $archived = $this->api('GET', '/groups?state=archived')[1];
        self::assertSame([$school], array_column($archived['groups'], 'id'));
        self::assertEquals(
            ['people' => 32, 'games' => 1, 'unpaidPeople' => 10, 'state' => 'archived'],
            array_intersect_key($archived['groups'][0], array_flip(['people', 'games', 'unpaidPeople', 'state'])),
        );
        self::assertSame(0, (int) DB::select('session_groups', '[active]')->where('[id] = %i', $school)->fetchSingle(false));
        self::assertSame([$school], array_column($this->api('GET', '/groups?state=archived&search=' . rawurlencode('štěpán'))[1]['groups'], 'id'));
        $this->api('POST', '/groups/' . $school . '/restore');
        self::assertSame([], $this->api('GET', '/groups?state=archived')[1]['groups']);
    }

    #[Test]
    public function the_clearing_up_archives_groups_after_12_hours_and_deletes_empty_ones_after_a_day(): void {
        $played = SessionGroupWorld::birthday();
        $named = $this->api('POST', '/groups', ['name' => 'Jen jména'])[1]['id'];
        $this->api('POST', '/groups/' . $named . '/people', ['people' => [['name' => 'Ela']]]);
        $empty = $this->api('POST', '/groups', ['name' => 'Prázdná'])[1]['id'];
        $young = $this->api('POST', '/groups', ['name' => 'Nová prázdná'])[1]['id'];
        $long = new DateTimeImmutable('-30 hours');
        DB::getConnection()->query('UPDATE [session_group_state] SET [last_activity_at] = %dt', $long);
        DB::getConnection()->query('UPDATE [game_groups] SET [created_at] = %dt WHERE [id_group] != %i', $long, $young);
        DB::getConnection()->query('UPDATE [games] SET [start] = [start] - INTERVAL 30 HOUR, [end] = [end] - INTERVAL 30 HOUR');

        $result = $this->service(CommandBus::class)->dispatch(new ClearGroupsCommand());

        // Groups other tests left behind are cleared too
        self::assertGreaterThanOrEqual(1, $result->deleted);
        $active = DB::select(GameGroup::TABLE, '[id_group], [active]')->fetchPairs('id_group', 'active', false);
        self::assertEquals(
            [$played => 0, $named => 0, $young => 1],
            array_intersect_key($active, array_flip([$played, $named, $empty, $young])),
        );
        self::assertNull(DB::select('session_groups', '*')->where('[id] = %i', $empty)->fetch(false));
    }

    #[Test]
    public function a_group_of_the_old_drawer_is_taken_over_with_its_people_and_paid_games(): void {
        $group = new GameGroup();
        $group->name = 'Stará skupina';
        $group->setMeta(['payment' => ['ela' => new PlayerPayInfoDto('Ela', 2, 1)]]);
        self::assertTrue($group->save());
        $codes = [];
        foreach ([-3, -2] as $days) {
            $codes[] = SessionGroupWorld::game(
                (int) $group->id,
                [['id' => null, 'name' => 'A', 'color' => 0, 'people' => ['Ela', 'Filip'], 'ids' => []]],
                new DateTimeImmutable($days . ' days'),
            );
        }
        $repository = $this->service(GroupRepository::class);
        $row = $repository->find((int) $group->id);
        self::assertNotNull($row);
        ModelRepository::clearInstances();

        $this->service(GroupAdoption::class)->adopt($row);

        $detail = $this->api('GET', '/groups/' . $group->id)[1];
        self::assertSame(['Ela', 'Filip'], array_column($detail['persons'], 'name'));
        self::assertSame([2, 2], array_column($detail['persons'], 'played'));
        self::assertSame([1, 2], array_column($detail['persons'], 'owed'));
        self::assertSame([['personId' => $detail['persons'][0]['id'], 'code' => $codes[0]]], $detail['payments']);
    }

    #[Test]
    public function a_large_group_costs_the_same_queries_as_a_small_one(): void {
        $small = SessionGroupWorld::birthday(games: 1);
        $large = SessionGroupWorld::school(games: 20);
        $names = array_map(static fn (int $i) => 'Hráč ' . $i, range(1, 28));
        SessionGroupWorld::add($large, $names);
        self::assertCount(60, $this->api('GET', '/groups/' . $large)[1]['persons']);

        $smallDetail = $this->queries('/groups/' . $small);
        $largeDetail = $this->queries('/groups/' . $large);

        self::assertSame($smallDetail, $largeDetail);
        // The ranking reads the whole games, whose mode says who won: in a fixed number of queries too
        self::assertLessThanOrEqual(29, $largeDetail);
        self::assertLessThanOrEqual(10, $this->queries('/groups'));
    }

    #[Test]
    public function the_routes_exist_only_with_the_switch(): void {
        self::switches(false);
        try {
            self::assertSame(404, $this->api('GET', '/groups')[0]);
            self::assertSame(404, $this->api('POST', '/groups', ['name' => 'x'])[0]);
        } finally {
            self::switches(true);
        }
        self::assertSame(200, $this->api('GET', '/groups')[0]);
    }

    private function queries(string $path): int {
        $count = 0;
        $connection = DB::getConnection()->connection;
        $events = $connection->onEvent;
        $connection->onEvent[] = static function (Event $event) use (&$count): void {
            if (($event->type & Event::QUERY) !== 0) {
                $count++;
            }
        };
        try {
            self::assertSame(200, $this->api('GET', $path)[0]);
        } finally {
            $connection->onEvent = $events;
        }

        return $count;
    }

    /** @return array<string,mixed> */
    private function person(int $groupId, int $personId): array {
        return array_column($this->api('GET', '/groups/' . $groupId)[1]['persons'], null, 'id')[$personId];
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return T
     */
    private function service(string $type): object {
        $service = App::getServiceByType($type);
        self::assertNotNull($service);

        return $service;
    }

    #[Test]
    public function the_public_page_takes_names_of_twenty_characters(): void {
        $system = (int) DB::select('systems', '[id_system]')->where('[active] = 1')->orderBy('[id_system]')->fetchSingle(false);
        DB::insert('system_vests', ['id_system' => $system, 'vest_num' => 77]);
        try {
            $page = (string) InProcessClient::send('GET', '/public?system=' . $system)->getBody();

            self::assertMatchesRegularExpression('/name="player\[77\]\[name\]"[^>]*maxlength="20"/', $page);
        } finally {
            DB::delete('system_vests', ['[vest_num] = 77']);
        }
    }
}
