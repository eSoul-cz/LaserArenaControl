<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Core\Info;
use App\GameModels\Vest;
use App\Groups\Application\PhoneJoin;
use App\Models\System;
use Lsr\Db\DB;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Spiral\RoadRunner\Metrics\Metrics;
use Tests\Support\LigaStub;
use Tests\Support\ScriptedLiga;
use Tests\Support\SessionGroupApi;
use Tests\Support\SessionGroupsOn;
use Tests\Support\UnifiedGamesSandbox;

/**
 * Joining a group by phone: what LAC sends LaserLiga and what it makes of the answers, against the recorded messages of
 * tests/Fixtures/GroupJoin/messages.json (the same file as in LaserLiga).
 */
final class SessionGroupPhoneTest extends TestCase
{
    use UnifiedGamesSandbox;
    use SessionGroupsOn;
    use SessionGroupApi;

    private ScriptedLiga $liga;

    #[Before]
    protected function setUpLiga(): void {
        Info::set('liga_api_url', 'http://liga.test/');
        Info::set('liga_api_key', 'arena-key');
        $this->liga = ScriptedLiga::start();
        DB::getConnection()->query('DELETE FROM [session_join_links]');
    }

    #[After]
    protected function tearDownLiga(): void {
        $this->liga->stop();
        Info::set('liga_api_url', null);
        Info::set('liga_api_key', null);
    }

    #[Test]
    public function the_recorded_messages_make_people_and_teams_and_report_what_the_operator_did(): void {
        [$group, $values] = $this->birthday();
        $people = fn (): array => array_column($this->ok('GET', '/groups/' . $group)['persons'], null, 'displayName');
        foreach (self::recorded() as $step) {
            if ($step['from'] === 'phone' || $step['step'] === 'after the end') {
                continue;
            }
            match ($step['step']) {
                'the operator renamed Terka'  => $this->ok('PATCH', '/groups/' . $group . '/people/' . $people()['Terka']['id'], ['name' => 'Tereza']),
                'the operator removed Tereza' => $this->ok('DELETE', '/groups/' . $group . '/people/' . $people()['Tereza']['id']),
                'end'                         => $this->ok('POST', '/groups/' . $group . '/archive'),
                default                       => null,
            };
            $this->liga->answer($step['status'], self::filled($step['response'], $values));
            if ($step['step'] === 'open') {
                $code = $this->ok('POST', '/groups/' . $group . '/join');
                self::assertSame(['http://liga.test/join/abc', true, 'Narozeniny'], [$code['url'], $code['working'], $code['name']]);
                self::assertStringContainsString('<svg', $code['qr']);
            } else {
                $this->service()->sync();
            }
            $sent = $this->liga->take();
            self::assertCount(1, $sent, $step['step']);
            self::assertSame(
                [$step['method'], strtr($step['path'], ['{group}' => (string) $group]), 'Bearer arena-key'],
                [$sent[0]['method'], $sent[0]['path'], $sent[0]['key']],
                $step['step'],
            );
            self::assertEquals(self::filled($step['body'], $values), $sent[0]['body'], $step['step']);

            if ($step['step'] === 'take') {
                $now = $people();
                self::assertSame(['Honza', 'Terka', 'Honza N.'], array_keys($now));
                self::assertSame(['phone', 2, 3], [$now['Terka']['addedBy'], $now['Terka']['preferredVest'], $now['Terka']['stars']]);
                $teams = array_column($this->ok('GET', '/groups/' . $group)['teams'], null, 'name');
                self::assertSame([$now['Terka']['id']], $teams['Tygři']['people']);
                self::assertSame([$now['Honza N.']['id']], $teams['Draci']['people']);
                $values['{team:Tygři}'] = $teams['Tygři']['id'];
            }
            if ($step['step'] === 'changes') {
                $now = $people();
                self::assertSame(['Honza', 'Tereza'], array_keys($now), 'The vest changed, the operator\'s name held, Honza N. left');
                self::assertSame(4, $now['Tereza']['preferredVest']);
            }
        }

        // Once ended there is nothing to ask about
        $this->service()->sync();
        self::assertSame([], $this->liga->take());
    }

    #[Test]
    public function the_same_entries_delivered_again_change_nothing(): void {
        [$group, $values] = $this->birthday();
        $take = self::step('take');
        $this->open($group);
        $this->liga->answer(200, self::filled($take['response'], $values));
        $this->service()->sync();
        $once = $this->ok('GET', '/groups/' . $group);
        $this->liga->answer(200, self::filled($take['response'], $values));
        $this->service()->sync();

        $twice = $this->ok('GET', '/groups/' . $group);
        self::assertSame([$once['persons'], $once['teams'], $once['revision']], [$twice['persons'], $twice['teams'], $twice['revision']]);
    }

    #[Test]
    public function the_operators_change_holds_over_a_phones_change_made_without_it(): void {
        [$group, $values] = $this->birthday();
        $this->open($group);
        $this->liga->answer(200, self::filled(self::step('take')['response'], $values));
        $this->service()->sync();
        $this->liga->answer(200, ['cursor' => 3, 'entries' => []]);
        $this->service()->sync();
        $this->liga->take();
        $terka = array_column($this->ok('GET', '/groups/' . $group)['persons'], 'id', 'displayName')['Terka'];
        $this->ok('PATCH', '/groups/' . $group . '/people/' . $terka, ['preferredVest' => 5]);
        // The phone's edit is in the same answer that would have told it of the operator's
        $this->liga->answer(200, ['cursor' => 4, 'entries' => [
            ['id' => 2, 'type' => 'person', 'revision' => 4, 'removed' => false, 'name' => 'Terka', 'code' => null, 'teamId' => null, 'teamEntry' => 1, 'vest' => 6, 'stars' => 3],
        ]]);
        $this->service()->sync();
        $this->liga->answer(200, ['cursor' => 4, 'entries' => []]);
        $this->service()->sync();

        $person = array_column($this->ok('GET', '/groups/' . $group)['persons'], null, 'displayName')['Terka'];
        self::assertSame(5, $person['preferredVest']);
        $states = $this->liga->take()[1]['body']['states'];
        self::assertSame([[2, 5]], array_map(static fn (array $state): array => [$state['entry'], $state['vest']], $states), 'Reported again');
    }

    #[Test]
    public function without_internet_the_code_is_said_not_to_work_and_the_group_goes_on(): void {
        [$group] = $this->birthday();
        $none = $this->ok('POST', '/groups/' . $group . '/join');
        self::assertSame([null, null, false], [$none['url'], $none['qr'], $none['working']]);

        $this->open($group);
        $this->service()->sync();
        $code = $this->ok('POST', '/groups/' . $group . '/join');
        self::assertSame(['http://liga.test/join/abc', false], [$code['url'], $code['working']]);
        $this->ok('POST', '/groups/' . $group . '/people', ['people' => [['name' => 'Kuba']]]);

        $this->liga->answer(200, ['cursor' => 0, 'entries' => []]);
        $this->service()->sync();
        self::assertTrue($this->ok('POST', '/groups/' . $group . '/join')['working']);
    }

    #[Test]
    public function a_link_laserliga_ended_is_forgotten(): void {
        [$group] = $this->birthday();
        $this->open($group);
        $this->liga->answer(410, null);
        $this->service()->sync();
        $this->liga->take();
        $this->service()->sync();

        self::assertSame([], $this->liga->take());
    }

    #[Test]
    public function without_the_switch_or_without_laserliga_nothing_is_offered(): void {
        [$group] = $this->birthday();
        self::assertTrue($this->ok('GET', '/groups/' . $group)['phone']);
        Info::set('liga_api_key', '');
        self::assertFalse($this->ok('GET', '/groups/' . $group)['phone']);
        self::assertSame(404, $this->api('POST', '/groups/' . $group . '/join')[0]);
        Info::set('liga_api_key', 'arena-key');

        $this->open($group);
        $this->liga->take();
        self::switches(false);
        $this->service()->sync();

        self::assertSame([], $this->liga->take());
        self::assertSame(404, $this->api('POST', '/groups/' . $group . '/join')[0]);
    }

    #[Test]
    public function a_name_the_staff_gave_somebody_meanwhile_is_not_made_a_second_time(): void {
        [$group, $values] = $this->taken();
        $this->ok('POST', '/groups/' . $group . '/people', ['people' => [['name' => 'Jiří']]]);

        // A new entry and a rename of the phone's own person, both under names that are there; the vest comes with the rename
        $this->exchange(5, [
            $this->person(2, 4, 'HONZA', teamEntry: 1, vest: 5, stars: 3),
            $this->person(4, 5, 'jiri', teamId: $values['{team:Draci}']),
        ]);
        $states = array_column($this->exchange(5, [])['states'], null, 'entry');

        $names = array_column($this->ok('GET', '/groups/' . $group)['persons'], 'displayName');
        self::assertSame(['Honza', 'Terka', 'Honza N.', 'Jiří'], $names);
        self::assertSame([false, 'Terka', true], [$states[2]['removed'], $states[2]['name'], $states[2]['sameName']]);
        self::assertSame([true, true], [$states[4]['removed'], $states[4]['sameName']]);
        self::assertSame([], $this->exchange(5, [])['states'], 'Said once');

        // The phone then asks for a free one
        $this->exchange(6, [$this->person(2, 6, 'Terka K.', teamEntry: 1, vest: 2, stars: 3)]);
        $renamed = array_column($this->exchange(6, [])['states'], null, 'entry')[2];
        self::assertSame('Terka K.', $renamed['name']);
        self::assertArrayNotHasKey('sameName', $renamed);
    }

    #[Test]
    public function a_phones_own_name_may_change_its_accents_and_a_name_it_takes_back_is_free_again(): void {
        [$group, $values] = $this->taken();

        $this->exchange(4, [$this->person(2, 4, 'Térka', teamEntry: 1, vest: 2, stars: 3)]);
        self::assertContains('Térka', array_column($this->ok('GET', '/groups/' . $group)['persons'], 'displayName'));

        // Taken back and entered again in one answer, say with another team
        $this->exchange(6, [
            $this->person(4, 6, 'Honza N.'),
            $this->person(3, 5, 'Honza N.', teamId: $values['{team:Draci}'], removed: true),
        ]);
        $persons = array_column($this->ok('GET', '/groups/' . $group)['persons'], null, 'displayName');
        self::assertSame(['Honza', 'Térka', 'Honza N.'], array_keys($persons));
        self::assertNull($persons['Honza N.']['teamId']);
    }

    #[Test]
    public function the_staff_still_add_a_second_of_one_name(): void {
        [$group] = $this->taken();

        $this->ok('POST', '/groups/' . $group . '/people', ['people' => [['name' => 'Terka']], 'sameName' => 'new']);

        self::assertContains('Terka 2', array_column($this->ok('GET', '/groups/' . $group)['persons'], 'displayName'));
    }

    #[Test]
    public function an_entry_that_cannot_be_taken_holds_nothing_else_back(): void {
        [$group, $values] = $this->taken();
        $this->liga->answer(200, ['cursor' => 4, 'entries' => [$this->person(4, 4, 'A nickname of more than twenty', code: '1-PHONE')]]);
        $this->liga->answer(404, null);
        $this->service()->sync();
        $phoned = array_column($this->ok('GET', '/groups/' . $group)['persons'], 'id', 'displayName')['A nickname of more than twenty'];
        // Without the account a name of that length is refused
        $this->ok('PATCH', '/groups/' . $group . '/people/' . $phoned, ['code' => null]);
        $this->exchange(4, []);

        $this->exchange(6, [
            $this->person(4, 5, 'Another nickname of more than twenty', code: '1-PHONE'),
            $this->person(2, 6, 'Terka', teamEntry: 1, vest: 2, stars: 6),
        ]);
        $sent = $this->exchange(6, []);

        $persons = array_column($this->ok('GET', '/groups/' . $group)['persons'], null, 'displayName');
        self::assertSame(6, $persons['Terka']['stars']);
        self::assertArrayHasKey('A nickname of more than twenty', $persons);
        self::assertSame(6, $sent['cursor']);
        self::assertContains('A nickname of more than twenty', array_column($sent['states'], 'name'), 'The phone is told what holds');
    }

    #[Test]
    public function a_404_forgets_nothing_so_the_group_is_not_doubled(): void {
        [$group] = $this->taken();
        $this->liga->answer(404, null);
        $this->service()->sync();

        self::assertSame('http://liga.test/join/abc', $this->ok('POST', '/groups/' . $group . '/join')['url']);
        $this->liga->take();
        self::assertSame(3, $this->exchange(3, [])['cursor']);
    }

    #[Test]
    public function an_account_the_arena_did_not_know_is_stored_when_a_phone_adds_it(): void {
        [$group, $values] = $this->birthday();
        $this->open($group);
        $this->liga->answer(200, ['cursor' => 1, 'entries' => [$this->person(1, 1, 'Jirka', code: '1-PHONE')]]);
        $this->liga->answer(200, ['id' => 7, 'nickname' => 'Jirka', 'code' => '1-PHONE', 'email' => 'jirka@example.com', 'birthday' => null, 'arena' => null, 'stats' => ['rank' => 100]]);
        $this->service()->sync();

        self::assertSame('Jirka', DB::select('players', '[nickname]')->where('[code] = %s', '1-PHONE')->fetchSingle(false));
    }

    #[Test]
    public function a_person_and_their_team_taken_back_at_once_both_go(): void {
        [$group] = $this->taken();

        $this->exchange(5, [
            ['id' => 1, 'type' => 'team', 'revision' => 4, 'removed' => true, 'name' => 'Tygři'],
            $this->person(2, 5, 'Terka', teamEntry: 1, vest: 2, stars: 3, removed: true),
        ]);

        $detail = $this->ok('GET', '/groups/' . $group);
        self::assertNotContains('Terka', array_column($detail['persons'], 'displayName'));
        self::assertNotContains('Tygři', array_column($detail['teams'], 'name'));
    }

    #[Test]
    public function a_phones_person_merged_into_another_is_still_there_for_the_phone(): void {
        [$group] = $this->taken();
        $people = array_column($this->ok('GET', '/groups/' . $group)['persons'], 'id', 'displayName');
        $merged = $this->ok('POST', '/groups/' . $group . '/people/' . $people['Terka'] . '/merge', ['into' => $people['Honza']]);

        $told = array_column($this->exchange(3, [])['states'], null, 'entry')[2];
        self::assertSame([false, 'Honza'], [$told['removed'], $told['name']]);

        // It is the staff's person now: what the phone does to its entry leaves them alone
        $this->exchange(4, [$this->person(2, 4, 'Terka', teamEntry: 1, vest: 2, stars: 3, removed: true)]);
        self::assertContains('Honza', array_column($this->ok('GET', '/groups/' . $group)['persons'], 'displayName'));
        $this->ok('POST', '/groups/' . $group . '/merge/undo', ['undo' => $merged['undo']]);
        self::assertContains('Terka', array_column($this->ok('GET', '/groups/' . $group)['persons'], 'displayName'));
    }

    #[Test]
    public function what_a_phone_entered_and_the_address_of_the_code_stay_out_of_the_log_of_requests(): void {
        [$group] = $this->birthday();
        $this->liga->stop();
        // The application's own client, which logs its requests, against a LaserLiga on a local port
        $stub = LigaStub::start($this->createStub(Metrics::class));
        Info::set('liga_api_url', $stub->api->url);
        Info::set('liga_api_key', $stub->api->apiKey);
        try {
            $this->ok('PATCH', '/groups/' . $group, ['name' => 'Zzz tajná oslava']);
            $this->ok('POST', '/groups/' . $group . '/join');
            self::assertNotSame([], $stub->requests(), 'LaserLiga was asked');
            foreach (glob(LOG_DIR . '*guzzle*') ?: [] as $log) {
                self::assertStringNotContainsString('tajn', (string) file_get_contents($log));
            }
        } finally {
            $stub->stop();
            $this->liga = ScriptedLiga::start();
        }
    }

    /** @return array{int,array<string,mixed>} The birthday with the recorded entries of two phones taken and reported */
    private function taken(): array {
        [$group, $values] = $this->birthday();
        $this->open($group);
        $this->liga->answer(200, self::filled(self::step('take')['response'], $values));
        $this->service()->sync();
        $this->exchange(3, []);
        $this->liga->take();
        $teams = array_column($this->ok('GET', '/groups/' . $group)['teams'], null, 'name');
        $values['{team:Draci}'] = $teams['Draci']['id'];

        return [$group, $values];
    }

    /**
     * One exchange LaserLiga answers with these entries.
     *
     * @param list<array<string,mixed>> $entries
     *
     * @return array<string,mixed> What LAC sent
     */
    private function exchange(int $cursor, array $entries): array {
        $this->liga->take();
        $this->liga->answer(200, ['cursor' => $cursor, 'entries' => $entries]);
        $this->service()->sync();

        return (array) $this->liga->take()[0]['body'];
    }

    /** @return array<string,mixed> */
    private function person(int $id, int $revision, string $name, ?string $code = null, ?int $teamId = null, ?int $teamEntry = null, ?int $vest = null, ?int $stars = null, bool $removed = false): array {
        return ['id' => $id, 'type' => 'person', 'revision' => $revision, 'removed' => $removed, 'name' => $name, 'code' => $code, 'teamId' => $teamId, 'teamEntry' => $teamEntry, 'vest' => $vest, 'stars' => $stars];
    }

    /** @return array{int,array<string,mixed>} A group with a Honza of the staff and a team "Draci", and the placeholders */
    private function birthday(): array {
        $group = $this->ok('POST', '/groups', ['name' => 'Narozeniny'])['id'];
        $this->ok('POST', '/groups/' . $group . '/people', ['people' => [['name' => 'Honza']]]);
        $draci = $this->ok('POST', '/groups/' . $group . '/teams', ['name' => 'Draci'])['teams'][0]['id'];
        $system = System::getDefault();
        self::assertNotNull($system);
        $vests = array_values(array_map(static fn (Vest $vest): int => (int) $vest->vestNum, Vest::getForSystem($system)));

        return [$group, ['{group}' => $group, '{team:Draci}' => $draci, '{vests}' => $vests, '{url}' => 'http://liga.test/join/abc', '{date}' => '2026-12-29T10:00:00+01:00']];
    }

    private function open(int $group): void {
        $this->liga->answer(200, ['url' => 'http://liga.test/join/abc', 'expiresAt' => '2026-12-29T10:00:00+01:00']);
        $this->ok('POST', '/groups/' . $group . '/join');
    }

    private function service(): PhoneJoin {
        return App::getServiceByType(PhoneJoin::class) ?? throw new RuntimeException('No service');
    }

    /** @return list<array{step:string,from:string,method:string,path:string,body:mixed,status:int,response:mixed}> */
    private static function recorded(): array {
        return json_decode((string) file_get_contents(__DIR__ . '/../Fixtures/GroupJoin/messages.json'), true, flags: JSON_THROW_ON_ERROR)['steps'];
    }

    /** @return array{response:mixed} */
    private static function step(string $name): array {
        return array_column(self::recorded(), null, 'step')[$name];
    }

    /** @param array<string,mixed> $values */
    private static function filled(mixed $value, array $values): mixed {
        if (is_array($value)) {
            return array_map(static fn (mixed $item) => self::filled($item, $values), $value);
        }

        return is_string($value) && array_key_exists($value, $values) ? $values[$value] : $value;
    }
}
