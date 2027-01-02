<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\CQRS\Commands\ClearGroupsCommand;
use App\Models\Auth\Player;
use DateTimeImmutable;
use Lsr\Core\App;
use Lsr\Core\Requests\Exceptions\RouteNotFoundException;
use Lsr\CQRS\CommandBus;
use Lsr\Db\DB;
use Lsr\Orm\ModelRepository;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Spiral\RoadRunner\Metrics\Metrics;
use Tests\Support\InProcessClient;
use Tests\Support\LigaPayloadWorld;
use Tests\Support\LigaStub;
use Tests\Support\SessionGroupApi;
use Tests\Support\SessionGroupsOn;
use Tests\Support\SessionGroupWorld;
use Tests\Support\UnifiedGamesSandbox;

/**
 * The customers' tablet: what it is given once the operator sends it a group, what it may change there, and that the
 * operator's version holds.
 */
final class SessionGroupTabletTest extends TestCase
{
    use UnifiedGamesSandbox;
    use SessionGroupsOn;
    use SessionGroupApi;

    /**
     * Every field of every answer a tablet can get, by where it stands. A new field fails here: it is given to the
     * customers only when the tablet shows it.
     */
    private const array GROUP_FIELDS = [
        'id', 'name', 'revision', 'phone',
        'persons[].id', 'persons[].displayName', 'persons[].registered', 'persons[].stars', 'persons[].preferredVest',
        'persons[].paused', 'persons[].teamId', 'persons[].played', 'persons[].queued', 'persons[].playing', 'persons[].onTurn',
        // For the overview of the turns: a round number and the time of the last game
        'persons[].round', 'persons[].last', 'teams[].last',
        'teams[].id', 'teams[].name', 'teams[].color', 'teams[].people[]', 'teams[].paused', 'teams[].retired',
        'teams[].continues', 'teams[].games', 'teams[].sort',
        'gamesPlayed[].code', 'gamesPlayed[].number', 'gamesPlayed[].start', 'gamesPlayed[].state', 'gamesPlayed[].mode',
        'gamesPlayed[].solo', 'gamesPlayed[].sides[].name', 'gamesPlayed[].sides[].score', 'gamesPlayed[].players[].name',
        'gamesPlayed[].players[].color', 'gamesPlayed[].players[].score', 'gamesPlayed[].players[].position',
        'queue[].id', 'queue[].sort', 'queue[].addedBy', 'queue[].solo', 'queue[].sides[].color', 'queue[].sides[].teamId',
        'queue[].sides[].people[]',
        'suggestion.teamIds[]', 'suggestion.reason.waitingMinutes[]', 'suggestion.reason.met',
        'rotation.round',
    ];

    #[Test]
    public function every_answer_of_a_tablet_has_only_these_fields(): void {
        $group = SessionGroupWorld::birthday(games: 2);
        $registered = $this->ok('POST', '/public/tablet/devices', ['name' => 'Herna']);
        self::assertSame(['name', 'key'], array_keys($registered));
        $key = $registered['key'];
        self::assertSame(['name', 'sent'], array_keys($this->state($key)));
        $token = $this->send($group, $key);
        self::assertSame(['name', 'sent.groupId', 'sent.revision', 'sent.token'], self::fields($this->state($key)));

        // A write answers as a read does; with a prepared game of the operator's in it, every list has something
        [$red] = $this->tablet('GET', '/public/tablet/group', $token)['teams'];
        $this->ok('POST', '/groups/' . $group . '/queue', ['origin' => 'teams', 'sides' => [['color' => 0, 'teamId' => $red['id']]]]);
        $seen = $this->tablet('GET', '/public/tablet/group', $token);
        self::assertSame(self::sorted(self::GROUP_FIELDS), self::sorted(self::fields($seen)));
        $written = $this->tablet('PATCH', '/public/tablet/group', $token, ['name' => 'Oslava', 'was' => $seen['name']]);
        self::assertSame(self::sorted(self::GROUP_FIELDS), self::sorted(self::fields($written)));

        $result = $this->tablet('GET', '/public/tablet/group/games/' . $seen['gamesPlayed'][0]['code'], $token);
        self::assertSame(['url', 'qr'], array_keys($result));

        // A refusal says why and, of a taken name, who has it and what a second one could be called
        $taken = $this->refused(409, 'POST', '/public/tablet/group/people', ['people' => [['name' => 'Robin']]], token: $token);
        self::assertSame(['reason', 'existing', 'suggestion'], array_keys($taken['values']));
        $changed = $this->refused(409, 'PATCH', '/public/tablet/group', ['name' => 'Jiné', 'was' => 'Něco'], token: $token);
        self::assertSame(['reason'], array_keys($changed['values']));
        $gone = $this->refused(401, 'GET', '/public/tablet/group', token: 'nothing');
        foreach ([$taken, $changed, $gone] as $refusal) {
            self::assertSame([], array_values(array_diff(array_keys($refusal), ['type', 'title', 'detail', 'values'])));
        }
    }

    #[Test]
    public function accounts_of_one_name_are_told_apart_by_a_part_of_their_e_mail(): void {
        DB::insert(Player::TABLE, ['code' => '1-TWIN1', 'nickname' => 'Dvojník', 'email' => 'jan.novak@example.invalid']);
        DB::insert(Player::TABLE, ['code' => '1-TWIN2', 'nickname' => 'dvojnik', 'email' => 'jan@example.invalid']);
        DB::insert(Player::TABLE, ['code' => '1-TWIN3', 'nickname' => 'Dvojice', 'email' => 'dva@example.invalid']);
        $token = $this->send(SessionGroupWorld::birthday(games: 0), $this->register('Herna'));

        $found = $this->tablet('GET', '/public/tablet/group/players?search=Dvoj', $token);

        self::assertEqualsCanonicalizing(
            ['ja…k@example.invalid', 'j…@example.invalid', null],
            array_column($found, 'email'),
        );
        self::assertSame(null, array_column($found, 'email', 'nickname')['Dvojice']);
    }

    #[Test]
    public function the_tablet_finds_players_by_name_without_their_accounts_and_adds_them_by_a_reference(): void {
        DB::insert(Player::TABLE, [
            'code' => '1-TABL1', 'nickname' => 'Hledaná', 'email' => 'tajna@example.invalid', 'birthday' => '2015-05-05',
        ]);
        $group = SessionGroupWorld::birthday(games: 0);
        $key = $this->register('Herna');
        $token = $this->send($group, $key);
        $stub = LigaStub::start($this->createStub(Metrics::class));
        try {
            $this->forgetAccounts();
            $stub->players([
                ['nickname' => 'Hledač', 'email' => 'h@example.invalid'] + LigaPayloadWorld::ligaAccount('1-TABL2'),
                // LaserLiga also searches e-mail addresses
                ['nickname' => 'Jiný', 'email' => 'hleda@example.invalid'] + LigaPayloadWorld::ligaAccount('1-TABL3'),
            ]);
            $stored = DB::select(Player::TABLE, 'COUNT(*)')->fetchSingle(false);

            $this->refused(401, 'GET', '/public/tablet/group/players?search=Hled', token: 'nothing');
            $found = $this->tablet('GET', '/public/tablet/group/players?search=Hled', $token);
            self::assertSame(['Hledaná', 'Hledač'], array_column($found, 'nickname'));
            // Two accounts of different names: nothing of either account is shown
            self::assertSame(['nickname', 'account', 'email'], array_keys($found[0]));
            self::assertSame([null, null], array_column($found, 'email'));
            self::assertStringNotContainsString('TABL', implode(' ', array_column($found, 'account')));
            self::assertSame([], $this->tablet('GET', '/public/tablet/group/players?search=Hl', $token));
            self::assertSame([], $this->tablet('GET', '/public/tablet/group/players?search=tajna@', $token));
            self::assertSame($stored, DB::select(Player::TABLE, 'COUNT(*)')->fetchSingle(false), 'Searching stores nothing');

            $seen = $this->tablet('POST', '/public/tablet/group/people', $token, [
                'people' => [
                    ['name' => 'Hledaná', 'account' => $found[0]['account']],
                    // A code a tablet makes up is nobody's account
                    ['name' => 'Vymyšlená', 'code' => '1-TABL9'],
                ],
            ]);
        } finally {
            $stub->stop();
            $this->forgetAccounts();
        }
        $persons = array_column($seen['persons'], 'registered', 'displayName');
        self::assertSame([true, false], [$persons['Hledaná'], $persons['Vymyšlená']]);
        $codes = array_column($this->ok('GET', '/groups/' . $group)['persons'], 'code', 'displayName');
        self::assertSame(['1-TABL1', null], [$codes['Hledaná'], $codes['Vymyšlená']]);

        // A reference is good for the sending it was given to
        $next = $this->send($group, $key);
        $this->refused(422, 'POST', '/public/tablet/group/people', ['people' => [['name' => 'Ona', 'account' => $found[0]['account']]]], token: $next);
    }

    #[Test]
    public function a_tablet_is_given_only_the_group_sent_to_it_and_loses_it_when_taken_back_replaced_or_archived(): void {
        $group = SessionGroupWorld::birthday(games: 2);
        $other = SessionGroupWorld::birthday('Jiní', 1);
        $key = $this->register('Herna');

        self::assertNull($this->state($key)['sent']);
        $this->refused(401, 'GET', '/public/tablet/group', token: 'nothing');

        $tablet = $this->ok('GET', '/tablets')['tablets'][0];
        self::assertSame(['Herna', null], [$tablet['name'], $tablet['groupId']]);
        $this->ok('POST', '/groups/' . $group . '/tablet', ['tabletId' => $tablet['id']]);
        $sent = $this->state($key)['sent'];
        self::assertSame($group, $sent['groupId']);

        $seen = $this->tablet('GET', '/public/tablet/group', $sent['token']);
        self::assertSame('Kubovy narozeniny', $seen['name']);
        self::assertCount(8, $seen['persons']);
        self::assertCount(2, $seen['gamesPlayed']);
        // The results of its own games, with LaserLiga's page and a QR code; not of others
        $code = $seen['gamesPlayed'][0]['code'];
        $result = $this->tablet('GET', '/public/tablet/group/games/' . $code, $sent['token']);
        self::assertStringEndsWith('g/' . $code, $result['url']);
        self::assertStringContainsString('<svg', $result['qr']);
        $foreign = $this->ok('GET', '/groups/' . $other)['gamesPlayed'][0]['code'];
        $this->refused(404, 'GET', '/public/tablet/group/games/' . $foreign, token: $sent['token']);

        $this->ok('POST', '/groups/' . $other . '/tablet', ['tabletId' => $tablet['id']]);
        $this->refused(401, 'GET', '/public/tablet/group', token: $sent['token']);
        $second = $this->state($key)['sent'];
        self::assertSame($other, $second['groupId']);

        $this->ok('DELETE', '/tablets/' . $tablet['id'] . '/group');
        $this->refused(401, 'GET', '/public/tablet/group', token: $second['token']);
        self::assertNull($this->state($key)['sent']);

        $this->ok('POST', '/groups/' . $group . '/tablet', ['tabletId' => $tablet['id']]);
        $third = $this->state($key)['sent'];
        $this->ok('POST', '/groups/' . $group . '/archive');
        $this->ok('POST', '/groups/' . $group . '/restore');
        $this->refused(401, 'GET', '/public/tablet/group', token: $third['token']);
        self::assertNull($this->state($key)['sent']);

        $this->ok('DELETE', '/tablets/' . $tablet['id']);
        $this->refused(401, 'GET', '/public/tablet/device', key: $key);
    }

    #[Test]
    public function an_empty_group_that_is_cleared_up_is_taken_off_its_tablet(): void {
        $group = $this->ok('POST', '/groups', ['name' => 'Prázdná'])['id'];
        $this->send($group, $this->register('Herna'));
        $long = new DateTimeImmutable('-30 hours');
        DB::getConnection()->query('UPDATE [session_group_state] SET [last_activity_at] = %dt WHERE [group_id] = %i', $long, $group);
        DB::getConnection()->query('UPDATE [game_groups] SET [created_at] = %dt WHERE [id_group] = %i', $long, $group);

        ModelRepository::clearInstances();
        $bus = App::getServiceByType(CommandBus::class) ?? self::fail('No command bus');
        $bus->dispatch(new ClearGroupsCommand());

        self::assertNull(DB::select('session_tablets', '[token]')->fetchSingle(false), 'The tablet was released, and so told');
    }

    #[Test]
    public function what_the_tablet_writes_is_marked_as_its_own_and_reaches_only_its_group(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $other = SessionGroupWorld::birthday('Jiní', 0);
        $token = $this->send($group, $this->register('Herna'));
        $stranger = $this->people($other)['Robin'];

        $seen = $this->tablet('POST', '/public/tablet/group/people', $token, [
            'people' => [['name' => 'Nováček', 'free' => true, 'addedBy' => 'staff', 'stars' => 3, 'preferredVest' => 4]],
        ]);
        $added = array_column($seen['persons'], null, 'displayName')['Nováček'];
        self::assertSame([3, 4], [$added['stars'], $added['preferredVest']]);
        $staff = array_column($this->ok('GET', '/groups/' . $group)['persons'], null, 'displayName')['Nováček'];
        self::assertSame(['tablet', false], [$staff['addedBy'], $staff['free']]);

        [$red, $green] = $seen['teams'];
        $this->tablet('POST', '/public/tablet/group/queue', $token, [
            'origin' => 'teams',
            'solo'   => false,
            'addedBy' => 'staff',
            'sides'  => [
                ['color' => 0, 'teamId' => $red['id'], 'people' => []],
                ['color' => 1, 'teamId' => $green['id'], 'people' => []],
            ],
        ]);
        $this->tablet('POST', '/public/tablet/group/queue/generate', $token, ['size' => 4, 'games' => 1, 'solo' => true]);
        self::assertSame(['tablet', 'tablet'], array_column($this->ok('GET', '/groups/' . $group)['queue'], 'addedBy'));

        $this->refused(404, 'PATCH', '/public/tablet/group/people/' . $stranger, ['name' => 'Cizí', 'was' => ['name' => 'Robin']], token: $token);
        $this->refused(422, 'POST', '/public/tablet/group/queue', ['origin' => 'people', 'solo' => true, 'sides' => [['color' => 0, 'people' => [$stranger, $added['id']]]]], token: $token);
        self::assertContains('Robin', array_column($this->ok('GET', '/groups/' . $other)['persons'], 'displayName'));
    }

    #[Test]
    public function adding_somebody_who_is_there_leaves_what_the_operator_gave_them(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $token = $this->send($group, $this->register('Herna'));
        $seen = $this->tablet('GET', '/public/tablet/group', $token);
        [$red, $green] = $seen['teams'];
        $person = $seen['persons'][0];
        $this->ok('PATCH', '/groups/' . $group . '/people/' . $person['id'], ['teamId' => $green['id'], 'stars' => 5, 'preferredVest' => 3]);

        $seen = $this->tablet('POST', '/public/tablet/group/people', $token, [
            'sameName' => 'same',
            'people'   => [['name' => $person['displayName'], 'teamId' => $red['id'], 'stars' => 1, 'preferredVest' => 9]],
        ]);
        $now = array_column($seen['persons'], null, 'id')[$person['id']];
        self::assertSame([$green['id'], 5, 3], [$now['teamId'], $now['stars'], $now['preferredVest']]);

        // What they have nothing of is filled in
        $loner = $this->tablet('POST', '/public/tablet/group/people', $token, ['people' => [['name' => 'Samotář']]]);
        $loner = array_column($loner['persons'], null, 'displayName')['Samotář'];
        $seen = $this->tablet('POST', '/public/tablet/group/people', $token, [
            'sameName' => 'same',
            'people'   => [['name' => 'Samotář', 'teamId' => $red['id'], 'stars' => 2, 'preferredVest' => 9]],
        ]);
        $now = array_column($seen['persons'], null, 'id')[$loner['id']];
        self::assertSame([$red['id'], 2, 9], [$now['teamId'], $now['stars'], $now['preferredVest']]);
    }

    #[Test]
    public function a_person_is_removed_only_as_the_tablet_showed_them_and_not_out_of_the_operators_game(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $token = $this->send($group, $this->register('Herna'));
        [$first, $second, $third] = $this->tablet('GET', '/public/tablet/group', $token)['persons'];

        $this->ok('PATCH', '/groups/' . $group . '/people/' . $first['id'], ['name' => 'Petr']);
        $refused = $this->refused(409, 'DELETE', '/public/tablet/group/people/' . $first['id'], ['was' => self::was($first)], token: $token);
        self::assertSame('operator', $refused['values']['reason']);
        $this->refused(409, 'DELETE', '/public/tablet/group/people/' . $first['id'], token: $token);
        self::assertArrayHasKey('Petr', $this->people($group));

        $this->ok('POST', '/groups/' . $group . '/queue', ['origin' => 'people', 'solo' => true, 'sides' => [['color' => 0, 'people' => [$second['id']]]]]);
        $refused = $this->refused(409, 'DELETE', '/public/tablet/group/people/' . $second['id'], ['was' => self::was($second)], token: $token);
        self::assertSame('staff', $refused['values']['reason']);
        self::assertArrayHasKey($second['displayName'], $this->people($group));

        // Its own prepared game does not stand in the way
        $this->tablet('POST', '/public/tablet/group/queue', $token, ['origin' => 'people', 'solo' => true, 'sides' => [['color' => 0, 'people' => [$third['id']]]]]);
        $seen = $this->tablet('DELETE', '/public/tablet/group/people/' . $third['id'], $token, ['was' => self::was($third)]);
        self::assertNotContains($third['id'], array_column($seen['persons'], 'id'));
    }

    #[Test]
    public function what_the_operator_changed_or_loaded_meanwhile_holds(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $token = $this->send($group, $this->register('Herna'));
        $seen = $this->tablet('GET', '/public/tablet/group', $token);
        $person = $seen['persons'][0];
        [$red, $green] = $seen['teams'];

        $this->ok('PATCH', '/groups/' . $group . '/people/' . $person['id'], ['name' => 'Od obsluhy']);
        $refused = $this->refused(409, 'PATCH', '/public/tablet/group/people/' . $person['id'], ['name' => 'Z tabletu', 'was' => ['name' => $person['displayName']]], token: $token);
        self::assertSame('operator', $refused['values']['reason']);
        self::assertArrayHasKey('Od obsluhy', $this->people($group));
        // Another field of the same person is the tablet's to change
        $this->tablet('PATCH', '/public/tablet/group/people/' . $person['id'], $token, ['preferredVest' => 7, 'was' => ['preferredVest' => null]]);

        $this->ok('PATCH', '/groups/' . $group . '/teams/' . $red['id'], ['name' => 'Kapitáni']);
        $this->refused(409, 'PATCH', '/public/tablet/group/teams/' . $red['id'], ['name' => 'Draci', 'was' => ['name' => $red['name']]], token: $token);
        $this->refused(409, 'DELETE', '/public/tablet/group/teams/' . $red['id'], ['was' => ['name' => $red['name'], 'people' => $red['people']]], token: $token);

        $this->ok('PATCH', '/groups/' . $group . '/people/' . $person['id'], ['teamId' => $green['id']]);
        $this->refused(409, 'PATCH', '/public/tablet/group/people/' . $person['id'], ['teamId' => null, 'was' => ['teamId' => $red['id']]], token: $token);
        $this->refused(409, 'POST', '/public/tablet/group/teams/divide', [
            'who' => 'all', 'size' => 4, 'fill' => false, 'create' => true, 'fair' => false,
            'was' => array_map(static fn (array $team): array => ['id' => $team['id'], 'people' => $team['people']], $seen['teams']),
        ], token: $token);

        // The operator's prepared game is not the tablet's to remove, nor a team in it; its own, once loaded or removed, is gone
        $items = $this->ok('POST', '/groups/' . $group . '/queue', ['origin' => 'teams', 'sides' => [['color' => 0, 'teamId' => $green['id']]]])['queue'];
        $this->refused(409, 'DELETE', '/public/tablet/group/queue/' . $items[0]['id'], token: $token);
        $greenNow = array_column($this->tablet('GET', '/public/tablet/group', $token)['teams'], null, 'id')[$green['id']];
        $refused = $this->refused(409, 'DELETE', '/public/tablet/group/teams/' . $green['id'], ['was' => ['name' => $greenNow['name'], 'people' => $greenNow['people']]], token: $token);
        self::assertSame('staff', $refused['values']['reason']);
        $items = $this->tablet('POST', '/public/tablet/group/queue', $token, ['origin' => 'teams', 'solo' => false, 'sides' => [['color' => 0, 'teamId' => $green['id']]]])['queue'];
        $own = $items[1]['id'];
        $this->ok('DELETE', '/groups/' . $group . '/queue/' . $own);
        $refused = $this->refused(409, 'DELETE', '/public/tablet/group/queue/' . $own, token: $token);
        self::assertSame('operator', $refused['values']['reason']);
        self::assertCount(1, $this->ok('GET', '/groups/' . $group)['queue']);

        // Who paid stays in the group, and the tablet is not told why
        $paying = $this->tablet('GET', '/public/tablet/group', $token)['persons'][1];
        $this->ok('POST', '/groups/' . $group . '/payments', ['everybody' => 1]);
        $refused = $this->refused(409, 'DELETE', '/public/tablet/group/people/' . $paying['id'], ['was' => self::was($paying)], token: $token);
        self::assertSame('staff', $refused['values']['reason']);
        self::assertArrayHasKey($paying['displayName'], $this->people($group));
    }

    #[Test]
    public function the_tablet_names_the_group_and_makes_divides_and_removes_teams_over_what_it_saw(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $token = $this->send($group, $this->register('Herna'));
        $seen = $this->tablet('GET', '/public/tablet/group', $token);
        $seen = $this->tablet('PATCH', '/public/tablet/group', $token, ['name' => 'Oslava', 'was' => $seen['name']]);
        self::assertSame('Oslava', $this->ok('GET', '/groups/' . $group)['name']);

        [$red] = $seen['teams'];
        $seen = $this->tablet('PATCH', '/public/tablet/group/teams/' . $red['id'], $token, ['color' => 2, 'was' => ['color' => $red['color']]]);
        $moved = $seen['persons'][0];
        $seen = $this->tablet('POST', '/public/tablet/group/teams', $token, [
            'name' => 'Noví', 'people' => [$moved['id']], 'was' => [['id' => $moved['id'], 'teamId' => $red['id']]],
        ]);
        $new = array_column($seen['teams'], null, 'name')['Noví'];
        self::assertSame([$moved['id']], $new['people']);

        $this->refused(409, 'DELETE', '/public/tablet/group/teams/' . $new['id'], ['was' => ['name' => 'Noví', 'people' => []]], token: $token);
        $seen = $this->tablet('DELETE', '/public/tablet/group/teams/' . $new['id'], $token, ['was' => ['name' => 'Noví', 'people' => [$moved['id']]]]);
        self::assertCount(2, $seen['teams']);

        $seen = $this->tablet('POST', '/public/tablet/group/teams/divide', $token, [
            'who' => 'all', 'size' => 2, 'fill' => false, 'create' => true, 'fair' => false,
            'was' => array_map(static fn (array $team): array => ['id' => $team['id'], 'people' => $team['people']], $seen['teams']),
        ]);
        self::assertSame([2, 2, 2, 2], array_map(static fn (array $team): int => count($team['people']), $seen['teams']));

        // A second tap before the first one's answer arrives changes nothing and is not the operator's doing
        $this->tablet('PATCH', '/public/tablet/group/people/' . $moved['id'], $token, ['paused' => true, 'was' => ['paused' => false]]);
        $this->tablet('PATCH', '/public/tablet/group/people/' . $moved['id'], $token, ['paused' => true, 'was' => ['paused' => false]]);
    }

    #[Test]
    public function without_the_switch_the_tablet_has_no_routes(): void {
        self::switches(false);
        foreach ([['GET', '/public/tablet'], ['GET', '/tablets'], ['POST', '/public/tablet/devices'], ['GET', '/public/tablet/group']] as [$method, $path]) {
            try {
                $status = InProcessClient::send($method, $path)->getStatusCode();
            } catch (RouteNotFoundException) {
                $status = 404;
            }
            self::assertSame(404, $status, $method . ' ' . $path);
        }
    }

    /** What was built with LaserLiga's client is built again when asked for */
    private function forgetAccounts(): void {
        $container = App::getContainer();
        foreach (['groups.tabletAccounts', ...array_keys($container->findByTag('controllers'))] as $name) {
            if ($container->isCreated($name)) {
                $container->removeService($name);
            }
        }
    }

    /**
     * @param array<string,mixed> $person As the tablet was given them
     *
     * @return array<string,mixed> What it says it showed
     */
    private static function was(array $person): array {
        return ['name' => $person['displayName']] + array_intersect_key($person, array_flip(['stars', 'preferredVest', 'paused', 'teamId']));
    }

    /** @return string The key the device keeps */
    private function register(string $name): string {
        return $this->ok('POST', '/public/tablet/devices', ['name' => $name])['key'];
    }

    /** @return string The token of the group sent to the device registered last */
    private function send(int $groupId, string $key): string {
        $id = max(array_column($this->ok('GET', '/tablets')['tablets'], 'id'));
        $this->ok('POST', '/groups/' . $groupId . '/tablet', ['tabletId' => $id]);

        return $this->state($key)['sent']['token'];
    }

    /** @return array<string,mixed> */
    private function state(string $key): array {
        return $this->request('GET', '/public/tablet/device', null, ['X-Tablet-Key' => $key], 200);
    }

    /**
     * @param array<string,mixed>|null $body
     *
     * @return array<mixed>
     */
    private function tablet(string $method, string $path, string $token, ?array $body = null): array {
        return $this->request($method, $path, $body, ['X-Tablet-Token' => $token], 200);
    }

    /**
     * @param array<string,mixed>|null $body
     *
     * @return array<string,mixed>
     */
    private function refused(int $status, string $method, string $path, ?array $body = null, ?string $token = null, ?string $key = null): array {
        return $this->request($method, $path, $body, array_filter(['X-Tablet-Token' => $token, 'X-Tablet-Key' => $key]), $status);
    }

    /**
     * @param array<string,mixed>|null $body
     * @param array<string,string>     $headers
     *
     * @return array<mixed>
     */
    private function request(string $method, string $path, ?array $body, array $headers, int $expected): array {
        $response = InProcessClient::send($method, $path, $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR), $headers);
        $response->getBody()->rewind();
        $answer = (string) $response->getBody()->getContents();
        self::assertSame($expected, $response->getStatusCode(), $method . ' ' . $path . ': ' . $answer);

        return (array) json_decode($answer, true);
    }

    /**
     * @param array<mixed> $data
     *
     * @return list<string> Where every value of the answer stands
     */
    private static function fields(array $data, string $at = ''): array {
        $fields = [];
        foreach ($data as $key => $value) {
            $path = is_int($key) ? $at . '[]' : ($at === '' ? $key : $at . '.' . $key);
            if (is_array($value) && $value !== []) {
                array_push($fields, ...self::fields($value, $path));
            } else {
                $fields[] = $path;
            }
        }

        return array_values(array_unique($fields));
    }

    /**
     * @param list<string> $fields
     *
     * @return list<string>
     */
    private static function sorted(array $fields): array {
        sort($fields);

        return $fields;
    }
}
