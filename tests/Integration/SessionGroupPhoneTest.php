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
                self::assertSame(['Honza', 'Terka', 'Honza 2'], array_keys($now));
                self::assertSame(['phone', 2, 3], [$now['Terka']['addedBy'], $now['Terka']['preferredVest'], $now['Terka']['stars']]);
                self::assertContains($now['Honza']['id'], $now['Honza 2']['similarTo'], 'An equal name from a phone is marked, not merged');
                $teams = array_column($this->ok('GET', '/groups/' . $group)['teams'], null, 'name');
                self::assertSame([$now['Terka']['id']], $teams['Tygři']['people']);
                self::assertSame([$now['Honza 2']['id']], $teams['Draci']['people']);
                $values['{team:Tygři}'] = $teams['Tygři']['id'];
            }
            if ($step['step'] === 'changes') {
                $now = $people();
                self::assertSame(['Honza', 'Tereza'], array_keys($now), 'The vest changed, the operator\'s name held, Honza 2 left');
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
