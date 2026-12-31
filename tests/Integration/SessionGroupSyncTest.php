<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Info;
use App\CQRS\Commands\ClearGroupsCommand;
use App\CQRS\Commands\SetStoredGameGroupCommand;
use App\Game\Application\Edit\EditedGame;
use App\Game\Application\Edit\StoredGameEdits;
use App\Game\Application\Query\StoredGame;
use App\Groups\Application\GroupChanges;
use App\Groups\Application\GroupSync;
use App\Groups\Application\GroupSyncMessage;
use App\Groups\Application\PhoneSetup;
use App\Groups\Infrastructure\GroupSyncRepository;
use App\Install\MarkGroupsSent;
use App\Services\LaserLiga\LigaApi;
use DateTimeImmutable;
use DOMDocument;
use DOMNode;
use DOMXPath;
use Lsr\Core\App;
use Lsr\CQRS\CommandBus;
use Lsr\Db\DB;
use Lsr\LgDomain\Contract\V2\GroupItem;
use Lsr\LgDomain\Contract\V2\GroupResult;
use Lsr\LgDomain\Contract\V2\GroupsMessage;
use Lsr\LgDomain\Contract\V2\GroupsResponse;
use Lsr\LgDomain\Contract\V2\SyncStatus;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;
use Tests\Support\InProcessClient;
use Tests\Support\ScriptedLiga;
use Tests\Support\SessionGroupApi;
use Tests\Support\SessionGroupsOn;
use Tests\Support\SessionGroupWorld;
use Tests\Support\UnifiedGamesSandbox;

/**
 * Sending the session groups to LaserLiga, against a LaserLiga that answers what the test says.
 */
final class SessionGroupSyncTest extends TestCase
{
    use UnifiedGamesSandbox;
    use SessionGroupsOn;
    use SessionGroupApi;

    private const string PAGE = 'http://liga.test/game/group/MS0xMi0x';

    private ScriptedLiga $liga;
    private GroupSync $sync;
    /** @var ClockInterface&object{time:int} */
    private ClockInterface $clock;

    #[Before(-1)]
    protected function connect(): void {
        Info::set('liga_api_url', 'http://liga.test/');
        Info::set('liga_api_key', 'arena-key');
        $this->liga = ScriptedLiga::start();
        // As after an install: what other tests left is not sent
        DB::getConnection()->query('DELETE FROM [session_group_sync]');
        $this->service(GroupSyncRepository::class)->markAllSent();
        $this->clock = new class implements ClockInterface {
            public int $time = 0;

            public function now(): DateTimeImmutable {
                return new DateTimeImmutable('@' . $this->time);
            }
        };
        $this->clock->time = time();
        $api = App::getService('liga');
        assert($api instanceof LigaApi);
        $this->sync = new GroupSync(
            $this->service(PhoneSetup::class),
            $this->service(GroupSyncRepository::class),
            $this->service(GroupSyncMessage::class),
            $api,
            $this->service(LockFactory::class),
            $this->clock,
        );
    }

    #[After]
    protected function disconnect(): void {
        $this->liga->stop();
        Info::set('liga_api_url', null);
        Info::set('liga_api_key', null);
    }

    #[Test]
    public function the_message_holds_the_group_and_the_ranking_of_the_printed_sheet(): void {
        $group = SessionGroupWorld::birthday();
        // A guest nobody entered, in a game of the group: ranked by the typed name, a person of nobody
        $code = SessionGroupWorld::game(
            $group,
            [
                ['id' => null, 'name' => 'Hosté', 'color' => 2, 'people' => ['Strejda'], 'ids' => [null]],
                ['id' => null, 'name' => 'Ostatní', 'color' => 3, 'people' => ['Bořek'], 'ids' => [null]],
            ],
            new DateTimeImmutable('-5 minutes'),
        );
        $this->service(GroupChanges::class)->write($group, static function (): void {
        });

        $sent = $this->deliver($group);

        $detail = $this->ok('GET', '/groups/' . $group);
        self::assertSame('Kubovy narozeniny', $sent['name']);
        self::assertTrue($sent['active']);
        self::assertSame(array_column($detail['persons'], 'displayName'), array_column($sent['members'], 'name'));
        self::assertEqualsCanonicalizing(array_column($detail['gamesPlayed'], 'code'), array_column($sent['games'], 'code'));
        self::assertContains($code, array_column($sent['games'], 'code'));
        self::assertEqualsCanonicalizing(['Červení', 'Zelení'], array_column($sent['teams'], 'name'));

        $sheet = $this->sheet($group);
        self::assertSame(
            $sheet['people'],
            array_map(
                static fn (array $line) => [$line['place'] . '.', $line['name'], (string) $line['games'], (string) $line['skill']],
                $sent['ranking']['people'],
            ),
        );
        self::assertSame(
            $sheet['teams'],
            array_map(
                static fn (array $line) => [
                    $line['place'] . '.',
                    $line['name'],
                    implode(', ', $line['people']),
                    (string) $line['wins'],
                    (string) $line['draws'],
                    (string) $line['losses'],
                    (string) $line['points'],
                    number_format($line['score'], 0, ',', ' '),
                ],
                $sent['ranking']['teams'],
            ),
        );

        // Every line says by vests and sides which results it counts: LaserLiga matches nothing by name
        $members = [];
        foreach ($sent['games'] as $game) {
            $members[$game['code']] = array_column($game['members'], 'member', 'vest');
        }
        foreach ($sent['ranking']['people'] as $line) {
            self::assertCount($line['games'], $line['vests'], $line['name']);
            foreach ($line['vests'] as $vest) {
                self::assertArrayHasKey($vest['code'], $members);
                if ($line['member'] !== null) {
                    self::assertSame($line['member'], $members[$vest['code']][$vest['vest']] ?? $line['member']);
                }
            }
        }
        $guests = array_column($sent['ranking']['people'], null, 'name');
        self::assertNull($guests['Strejda']['member']);
        self::assertSame([$code], array_column($guests['Strejda']['vests'], 'code'));
        foreach ($sent['ranking']['teams'] as $line) {
            self::assertCount($line['games'], $line['sides'], $line['name']);
        }

        // The contract reads it whole and writes it the same: nothing LaserLiga would drop or refuse
        $raw = array_last($this->liga->bodies);
        $read = GroupsMessage::fromJson((string) $raw);
        self::assertSame([], $read->rejected);
        self::assertSame($raw, $read->toJson());
    }

    #[Test]
    public function money_notes_of_the_staff_and_codes_never_leave_the_arena(): void {
        $group = SessionGroupWorld::birthday();
        $path = '/groups/' . $group;
        $people = $this->people($group);
        $this->ok('PATCH', $path . '/people/' . $people['Kuba'], ['stars' => 3, 'preferredVest' => 4, 'free' => true]);
        $this->ok('PATCH', $path . '/people/' . $people['Terka'], ['label' => 'malá', 'paused' => true]);
        $this->ok('POST', $path . '/payments', ['everybody' => 2]);
        $tablet = $this->ok('POST', '/public/tablet/devices', ['name' => 'Stolní tablet']);
        $id = max(array_column($this->ok('GET', '/tablets')['tablets'], 'id'));
        $this->ok('POST', $path . '/tablet', ['tabletId' => $id]);
        $this->liga->answer(200, ['url' => 'http://liga.test/join/TAJNYKOD']);
        $this->ok('POST', $path . '/join');
        $this->liga->take();

        $this->deliver($group);
        $raw = (string) array_last($this->liga->bodies);

        $keys = [];
        $collect = static function (mixed $value) use (&$collect, &$keys): void {
            foreach (is_array($value) ? $value : [] as $key => $item) {
                if (is_string($key)) {
                    $keys[$key] = true;
                }
                $collect($item);
            }
        };
        $message = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        $collect($message);
        $allowed = [
            'version', 'rosters', 'sessionGroups', 'removedRosters', 'removedSessionGroups', 'localId', 'name', 'createdAt',
            'active', 'rosterLocalId', 'reservations', 'members', 'games', 'payments', 'teams', 'ranking', 'userCode',
            'source', 'originMemberId', 'priceGroup', 'code', 'vest', 'member', 'color', 'retired', 'people', 'place',
            'skill', 'vests', 'team', 'points', 'wins', 'draws', 'losses', 'score', 'sides',
        ];
        self::assertSame([], array_values(array_diff(array_keys($keys), $allowed)));
        $sent = $message['sessionGroups'][0];
        self::assertSame([], $sent['payments']);
        self::assertSame([], $sent['reservations']);
        self::assertSame([null], array_values(array_unique(array_column($sent['members'], 'priceGroup'))));
        $token = (string) DB::getConnection()->query('SELECT [token] FROM [session_tablets] WHERE [id] = %i', $id)->fetchSingle();
        self::assertNotSame('', $token);
        foreach ([$token, $tablet['key'], 'Stolní tablet', 'TAJNYKOD', 'stars', 'preferred', 'paid', 'amount":', 'price":'] as $secret) {
            self::assertStringNotContainsString($secret, $raw);
        }
    }

    #[Test]
    public function an_arena_offline_sends_the_present_state_once_it_is_back(): void {
        $group = SessionGroupWorld::birthday();

        $this->sync->sync();
        self::assertCount(1, $this->liga->take());
        // Not asked again every few seconds
        $this->clock->time += 60;
        $this->sync->sync();
        self::assertSame([], $this->liga->take());

        $this->ok('PATCH', '/groups/' . $group, ['name' => 'Oslava po výpadku']);
        $this->clock->time += 300;
        self::assertSame('Oslava po výpadku', $this->deliver($group)['name']);

        $this->sync->sync();
        self::assertSame([], $this->liga->take());
    }

    #[Test]
    public function a_laserliga_without_the_address_yet_is_asked_again_only_after_an_hour(): void {
        $group = SessionGroupWorld::birthday();
        $this->liga->answer(404, ['error' => 'Not found']);
        $this->sync->sync();
        self::assertCount(1, $this->liga->take());

        $this->clock->time += 1800;
        $this->sync->sync();
        self::assertSame([], $this->liga->take());

        $this->clock->time += 1800;
        $this->deliver($group);
    }

    #[Test]
    public function a_message_whose_answer_was_lost_is_sent_again_the_same(): void {
        $group = SessionGroupWorld::birthday();
        // LaserLiga takes it, the answer never comes
        $this->sync->sync();
        $first = array_last($this->liga->bodies);

        $this->clock->time += 300;
        $this->deliver($group);
        self::assertSame($first, array_last($this->liga->bodies));
        $this->liga->take();

        // A change that changes nothing LaserLiga sees is not sent
        $this->ok('PATCH', '/groups/' . $group, ['name' => 'Kubovy narozeniny']);
        $this->sync->sync();
        self::assertSame([], $this->liga->take());
    }

    #[Test]
    public function a_change_taken_back_after_a_lost_answer_still_reaches_laserliga(): void {
        $group = SessionGroupWorld::birthday();
        $this->deliver($group);

        $this->ok('PATCH', '/groups/' . $group, ['name' => 'Omylem']);
        $this->sync->sync();
        $this->liga->take();
        $this->ok('PATCH', '/groups/' . $group, ['name' => 'Kubovy narozeniny']);
        $this->clock->time += 300;

        self::assertSame('Kubovy narozeniny', $this->deliver($group)['name']);
    }

    #[Test]
    public function renamed_merged_unmerged_and_moved_people_are_sent_as_they_are(): void {
        $group = SessionGroupWorld::birthday();
        $path = '/groups/' . $group;
        $this->deliver($group);
        $people = $this->people($group);

        $this->ok('PATCH', $path . '/people/' . $people['Kuba'], ['name' => 'Jakub']);
        $names = array_column($this->deliver($group)['members'], 'name', 'localId');
        self::assertSame('Jakub', $names[$people['Kuba']]);

        $late = $this->ok('POST', $path . '/people', ['people' => [['name' => 'Kubáš']]])['persons'];
        $late = array_column($late, 'id', 'displayName')['Kubáš'];
        $this->deliver($group);
        $merged = $this->ok('POST', $path . '/people/' . $people['Kuba'] . '/merge', ['into' => $late]);
        $sent = $this->deliver($group);
        self::assertNotContains($people['Kuba'], array_column($sent['members'], 'localId'));
        self::assertContains($late, array_column($sent['ranking']['people'], 'member'));
        foreach ($sent['games'] as $game) {
            self::assertContains($late, array_column($game['members'], 'member'));
        }

        $this->ok('POST', $path . '/merge/undo', ['undo' => $merged['undo']]);
        $sent = $this->deliver($group);
        self::assertContains($people['Kuba'], array_column($sent['ranking']['people'], 'member'));
        self::assertNotContains($late, array_column($sent['ranking']['people'], 'member'));

        $green = array_column($this->ok('GET', $path)['teams'], 'id', 'name')['Zelení'];
        $this->ok('PATCH', $path . '/people/' . $people['Terka'], ['teamId' => $green]);
        // Green played, so with a new person it is a new team that continues it
        $teams = array_filter($this->deliver($group)['teams'], static fn (array $team) => ! $team['retired']);
        self::assertContains($people['Terka'], array_column($teams, 'members', 'name')['Zelení']);
    }

    #[Test]
    public function an_edit_of_a_stored_game_and_swapped_results_are_sent(): void {
        $group = SessionGroupWorld::birthday(games: 1);
        $before = $this->deliver($group);
        $code = $before['games'][0]['code'];
        $best = $before['ranking']['people'][0];

        $this->service(StoredGameEdits::class)->edit(
            $code,
            static function (StoredGame $stored) use ($best): EditedGame {
                $stored->game->player($best['vests'][0]['vest'])->skill = 1;
                return new EditedGame($stored->game);
            },
            false,
        );
        $lines = array_column($this->deliver($group)['ranking']['people'], 'skill', 'member');
        self::assertSame(1, $lines[$best['member']]);

        // The staff says two children swapped vests
        $links = array_column($before['games'][0]['members'], 'member', 'vest');
        $this->ok('POST', '/groups/' . $group . '/games/' . $code . '/persons', [
            'assignments' => [['vest' => 1, 'personId' => $links[2]], ['vest' => 2, 'personId' => $links[1]]],
        ]);
        $sent = $this->deliver($group);
        self::assertSame([1 => $links[2], 2 => $links[1]], array_slice(array_column($sent['games'][0]['members'], 'member', 'vest'), 0, 2, true));
    }

    #[Test]
    public function a_game_of_two_groups_is_in_both_and_a_moved_game_changes_both(): void {
        $first = SessionGroupWorld::birthday('První', 1);
        $second = SessionGroupWorld::birthday('Druhá', 1);
        $one = $this->people($first);
        $two = $this->people($second);
        $shared = SessionGroupWorld::game(
            $first,
            [
                ['id' => null, 'name' => 'A', 'color' => 0, 'people' => ['Kuba'], 'ids' => [$one['Kuba']]],
                ['id' => null, 'name' => 'B', 'color' => 1, 'people' => ['Terka'], 'ids' => [$two['Terka']]],
            ],
            new DateTimeImmutable('-5 minutes'),
        );
        $this->service(GroupChanges::class)->write($first, static function (): void {
        });
        $this->service(GroupChanges::class)->write($second, static function (): void {
        });
        $sent = $this->deliverAll([$first, $second]);
        self::assertContains($shared, array_column($sent[$first]['games'], 'code'));
        self::assertContains($shared, array_column($sent[$second]['games'], 'code'));

        // The first group's own game given to the second one
        $moved = array_values(array_diff(array_column($sent[$first]['games'], 'code'), [$shared]))[0];
        $this->service(CommandBus::class)->dispatch(new SetStoredGameGroupCommand($moved, $second));
        $sent = $this->deliverAll([$first, $second]);
        self::assertSame([$shared], array_column($sent[$first]['games'], 'code'));
        self::assertContains($moved, array_column($sent[$second]['games'], 'code'));
    }

    #[Test]
    public function archiving_and_bringing_back_are_sent(): void {
        $group = SessionGroupWorld::birthday();
        $this->deliver($group);

        $this->ok('POST', '/groups/' . $group . '/archive');
        self::assertFalse($this->deliver($group)['active']);
        $this->ok('POST', '/groups/' . $group . '/restore');
        self::assertTrue($this->deliver($group)['active']);
    }

    #[Test]
    public function a_deleted_group_is_removed_from_laserliga_also_after_the_arena_was_offline(): void {
        $group = SessionGroupWorld::birthday();
        $this->deliver($group);
        $unsent = SessionGroupWorld::birthday('Nikdy neodeslaná');
        DB::getConnection()->query('DELETE FROM [games] WHERE [group_id] IN %in', [$group, $unsent]);
        DB::getConnection()->query('DELETE FROM [game_groups] WHERE [id_group] IN %in', [$group, $unsent]);
        DB::getConnection()->query('DELETE FROM [session_groups] WHERE [id] IN %in', [$group, $unsent]);

        $this->sync->sync();
        self::assertCount(1, $this->liga->take());
        $this->clock->time += 300;
        $this->liga->answer(200, self::answer($group, SyncStatus::Updated));
        $this->sync->sync();

        $requests = $this->liga->take();
        self::assertSame([[$group]], array_column(array_column($requests, 'body'), 'removedSessionGroups'));
        self::assertSame([[]], array_column(array_column($requests, 'body'), 'sessionGroups'));
        $this->sync->sync();
        self::assertSame([], $this->liga->take());
    }

    #[Test]
    public function a_group_laserliga_refuses_does_not_hold_back_the_others_and_is_tried_later(): void {
        $first = SessionGroupWorld::birthday('První');
        $second = SessionGroupWorld::birthday('Druhá');
        $this->liga->answer(200, self::answer($first, SyncStatus::Rejected, error: 'no'));
        $this->liga->answer(200, self::answer($second, SyncStatus::Created));
        $this->sync->sync();
        self::assertCount(2, $this->liga->take());

        $this->sync->sync();
        self::assertSame([], $this->liga->take());
        $this->clock->time += 3600;
        $this->deliver($first);
    }

    #[Test]
    public function groups_there_are_at_the_install_go_out_only_once_they_change(): void {
        $group = SessionGroupWorld::birthday();
        DB::getConnection()->query('DELETE FROM [session_group_sync]');
        Info::set(MarkGroupsSent::DONE, null);
        self::assertTrue(MarkGroupsSent::install());
        $this->sync->sync();
        self::assertSame([], $this->liga->take());

        // Another install marks nothing more: a group made since goes out
        $new = SessionGroupWorld::birthday('Nová');
        self::assertTrue(MarkGroupsSent::install());
        $this->deliver($new);
        $this->liga->take();
        $this->sync->sync();
        self::assertSame([], $this->liga->take());

        $this->ok('PATCH', '/groups/' . $group, ['name' => 'Po změně']);
        self::assertSame('Po změně', $this->deliver($group)['name']);
    }

    #[Test]
    public function old_groups_taken_over_and_archived_by_the_clean_up_are_not_sent(): void {
        $old = new DateTimeImmutable('-30 days');
        DB::getConnection()->query('INSERT INTO [game_groups] %v', ['name' => 'Stará parta', 'active' => 1, 'created_at' => $old]);
        $group = DB::getConnection()->getInsertId();
        SessionGroupWorld::game(
            $group,
            [['id' => null, 'name' => 'A', 'color' => 0, 'people' => ['Pepa'], 'ids' => [null]]],
            $old,
        );

        $this->service(CommandBus::class)->dispatch(new ClearGroupsCommand());
        self::assertFalse((bool) DB::getConnection()->query('SELECT [active] FROM [session_groups] WHERE [id] = %i', $group)->fetchSingle());
        $this->sync->sync();
        self::assertSame([], $this->liga->take());

        $this->ok('POST', '/groups/' . $group . '/restore');
        self::assertTrue($this->deliver($group)['active']);
    }

    #[Test]
    public function the_sheet_points_to_the_page_laserliga_names(): void {
        $group = SessionGroupWorld::birthday();
        $latest = array_last($this->ok('GET', '/groups/' . $group)['gamesPlayed'])['code'];
        self::assertStringContainsString('liga.test/g/' . $latest, $this->print($group));

        $this->deliver($group, url: self::PAGE);
        $sheet = $this->print($group);
        self::assertStringContainsString('liga.test/game/group/MS0xMi0x', $sheet);
        self::assertStringNotContainsString('liga.test/g/' . $latest, $sheet);
    }

    #[Test]
    public function a_group_without_anybody_or_a_game_waits_until_there_is_something_to_show(): void {
        $group = $this->ok('POST', '/groups', ['name' => 'Prázdná'])['id'];
        $this->sync->sync();
        self::assertSame([], $this->liga->take());

        $this->ok('POST', '/groups/' . $group . '/people', ['people' => [['name' => 'Ela']]]);
        self::assertSame(['Ela'], array_column($this->deliver($group)['members'], 'name'));
    }

    #[Test]
    public function without_session_groups_nothing_is_sent(): void {
        SessionGroupWorld::birthday();
        self::switches(false);
        $api = App::getService('liga');
        assert($api instanceof LigaApi);

        new GroupSync(
            $this->service(PhoneSetup::class),
            $this->service(GroupSyncRepository::class),
            $this->service(GroupSyncMessage::class),
            $api,
            $this->service(LockFactory::class),
            $this->clock,
        )->sync();

        self::assertSame([], $this->liga->take());
    }

    /**
     * Run the sender against a LaserLiga that takes what comes.
     *
     * @return array<string,mixed> The group as it was sent
     */
    private function deliver(int $group, ?string $url = null): array {
        return $this->deliverAll([$group], $url)[$group];
    }

    /**
     * @param list<int> $groups In the order they are sent
     *
     * @return array<int,array<string,mixed>>
     */
    private function deliverAll(array $groups, ?string $url = null): array {
        $this->liga->take();
        foreach ($groups as $group) {
            $this->liga->answer(200, self::answer($group, SyncStatus::Updated, $url));
        }
        $this->sync->sync();
        $sent = [];
        foreach ($this->liga->take() as $request) {
            self::assertSame(['POST', 'session-groups', 'Bearer arena-key'], [$request['method'], $request['path'], $request['key']]);
            foreach ($request['body']['sessionGroups'] as $body) {
                $sent[$body['localId']] = $body;
            }
        }
        self::assertSame($groups, array_keys($sent));
        self::assertSame([], $this->liga->answers);

        return $sent;
    }

    /** @return array<string,mixed> */
    private static function answer(int $group, SyncStatus $status, ?string $url = null, ?string $error = null): array {
        return json_decode(
            new GroupsResponse([new GroupResult(GroupItem::SessionGroup, $group, $status, $error, $url)])->toJson(),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
    }

    private function print(int $group): string {
        $response = InProcessClient::send('GET', '/groups/' . $group . '/print');
        $response->getBody()->rewind();

        return $response->getBody()->getContents();
    }

    /**
     * The rows of the printed sheet, cell by cell.
     *
     * @return array{people:list<list<string>>,teams:list<list<string>>}
     */
    private function sheet(int $group): array {
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">' . $this->print($group));
        $xpath = new DOMXPath($document);
        $text = static fn (DOMNode $node): string => trim((string) preg_replace('/\s+/u', ' ', $node->textContent));
        $rows = ['people' => [], 'teams' => []];
        foreach ($xpath->query('//table/tbody/tr') as $row) {
            $cells = [];
            foreach ($xpath->query('td', $row) as $cell) {
                $spans = $xpath->query('span|div', $cell);
                if ($spans->length > 0) {
                    foreach ($spans as $span) {
                        $cells[] = $text($span);
                    }
                    continue;
                }
                $cells[] = str_replace("\u{a0}", ' ', $text($cell));
            }
            $rows[count($cells) === 4 ? 'people' : 'teams'][] = $cells;
        }

        return $rows;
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
        assert($service !== null);

        return $service;
    }
}
