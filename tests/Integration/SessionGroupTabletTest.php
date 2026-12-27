<?php

declare(strict_types=1);

namespace Tests\Integration;

use Lsr\Core\Requests\Exceptions\RouteNotFoundException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\InProcessClient;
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

    /** What only the staff may see */
    private const array SECRET = ['payments', 'owed', 'prepaid', 'free', 'unpaidPeople', 'strength', 'averageSkill', 'similarTo', 'skill', 'vest', 'otherGroups'];

    #[Test]
    public function a_tablet_is_given_only_the_group_sent_to_it_and_no_money_and_loses_it_when_taken_back_replaced_or_archived(): void {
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
        self::assertSame([], array_values(array_intersect(self::keys($seen), self::SECRET)));
        self::assertArrayNotHasKey('code', $seen['persons'][0]);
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
    public function what_the_tablet_writes_is_marked_as_its_own_and_reaches_only_its_group(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $other = SessionGroupWorld::birthday('Jiní', 0);
        $token = $this->send($group, $this->register('Herna'));
        $stranger = $this->people($other)['Robin'];

        $seen = $this->tablet('POST', '/public/tablet/group/people', $token, [
            'people' => [['name' => 'Nováček', 'free' => true, 'addedBy' => 'staff', 'stars' => 3, 'preferredVest' => 4]],
        ]);
        $added = array_column($seen['persons'], null, 'displayName')['Nováček'];
        self::assertSame(['tablet', 3, 4], [$added['addedBy'], $added['stars'], $added['preferredVest']]);
        $staff = array_column($this->ok('GET', '/groups/' . $group)['persons'], null, 'displayName')['Nováček'];
        self::assertFalse($staff['free']);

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

        $this->ok('PATCH', '/groups/' . $group . '/people/' . $person['id'], ['teamId' => $green['id']]);
        $this->refused(409, 'PATCH', '/public/tablet/group/people/' . $person['id'], ['teamId' => null, 'was' => ['teamId' => $red['id']]], token: $token);
        $this->refused(409, 'POST', '/public/tablet/group/teams/divide', [
            'who' => 'all', 'size' => 4, 'fill' => false, 'create' => true, 'fair' => false,
            'was' => array_map(static fn (array $team): array => ['id' => $team['id'], 'people' => $team['people']], $seen['teams']),
        ], token: $token);

        // The operator's prepared game is not the tablet's to remove; its own, once loaded or removed, is gone
        $items = $this->ok('POST', '/groups/' . $group . '/queue', ['origin' => 'teams', 'sides' => [['color' => 0, 'teamId' => $green['id']]]])['queue'];
        $this->refused(409, 'DELETE', '/public/tablet/group/queue/' . $items[0]['id'], token: $token);
        $items = $this->tablet('POST', '/public/tablet/group/queue', $token, ['origin' => 'teams', 'solo' => false, 'sides' => [['color' => 0, 'teamId' => $green['id']]]])['queue'];
        $own = $items[1]['id'];
        $this->ok('DELETE', '/groups/' . $group . '/queue/' . $own);
        $refused = $this->refused(409, 'DELETE', '/public/tablet/group/queue/' . $own, token: $token);
        self::assertSame('operator', $refused['values']['reason']);
        self::assertCount(1, $this->ok('GET', '/groups/' . $group)['queue']);

        // Who paid stays in the group, and the tablet is not told why
        $paying = $this->ok('GET', '/groups/' . $group)['persons'][1];
        $this->ok('POST', '/groups/' . $group . '/payments', ['everybody' => 1]);
        $refused = $this->refused(409, 'DELETE', '/public/tablet/group/people/' . $paying['id'], token: $token);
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

        $this->refused(409, 'DELETE', '/public/tablet/group/teams/' . $new['id'], ['was' => ['people' => []]], token: $token);
        $seen = $this->tablet('DELETE', '/public/tablet/group/teams/' . $new['id'], $token, ['was' => ['people' => [$moved['id']]]]);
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

    /** @return string The key the device keeps */
    private function register(string $name): string {
        return $this->ok('POST', '/public/tablet/devices', ['name' => $name])['key'];
    }

    /** @return string The token of the group sent to the device */
    private function send(int $groupId, string $key): string {
        $id = $this->state($key)['id'];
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
     * @return array<string,mixed>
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
     * @return array<string,mixed>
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
     * @return list<string> Every key at any depth
     */
    private static function keys(array $data): array {
        $keys = [];
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $keys[] = $key;
            }
            if (is_array($value)) {
                array_push($keys, ...self::keys($value));
            }
        }

        return array_values(array_unique($keys));
    }
}
