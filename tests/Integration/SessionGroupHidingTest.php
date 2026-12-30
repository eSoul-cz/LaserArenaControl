<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Gate\Gate;
use App\Gate\GateGames;
use App\Gate\Hiding\ResultsHiding;
use App\Groups\Application\GroupHiding;
use App\Groups\Application\SessionGroupsSwitch;
use App\Groups\Infrastructure\GroupRepository;
use App\Install\EndGroupHiding;
use DateTimeImmutable;
use DateTimeZone;
use Lsr\Core\App;
use Lsr\Db\DB;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Tests\Support\InProcessClient;
use Tests\Support\SessionGroupApi;
use Tests\Support\SessionGroupsOn;
use Tests\Support\SessionGroupWorld;
use Tests\Support\UnifiedGamesSandbox;

/**
 * "Skrýt výsledky této skupiny": what the gate hides of the group's games, and how announcing ends it.
 */
final class SessionGroupHidingTest extends TestCase
{
    use UnifiedGamesSandbox;
    use SessionGroupsOn;
    use SessionGroupApi;

    private ?MockClock $clock = null;

    #[Test]
    public function the_gate_hides_every_game_of_a_hidden_group_and_no_other(): void {
        $hidden = SessionGroupWorld::birthday(games: 1);
        $other = SessionGroupWorld::birthday('Druhé narozeniny', games: 1);
        $own = $this->lastGame($hidden);
        $others = $this->lastGame($other);

        $this->ok('PATCH', '/groups/' . $hidden, ['resultsHidden' => true]);

        self::assertStringContainsString('results.hidden', $this->shown($own));
        self::assertStringNotContainsString('results.hidden', $this->shown($others));
        // A game of another group with a person of the hidden one on a vest shows their result too
        $kuba = $this->people($hidden)['Kuba'];
        $mixed = SessionGroupWorld::game(
            $other,
            [
                ['id' => null, 'name' => 'Red', 'color' => 0, 'people' => ['Kuba'], 'ids' => [$kuba]],
                ['id' => null, 'name' => 'Green', 'color' => 1, 'people' => ['Host'], 'ids' => []],
            ],
            new DateTimeImmutable('-1 minute'),
        );
        self::assertStringContainsString('results.hidden', $this->shown($mixed));

        $this->ok('PATCH', '/groups/' . $hidden, ['resultsHidden' => false]);

        self::assertStringNotContainsString('results.hidden', $this->shown($own));
        self::assertStringNotContainsString('results.hidden', $this->shown($mixed));
    }

    #[Test]
    public function announcing_a_group_ends_only_its_own_hiding(): void {
        $group = SessionGroupWorld::birthday(games: 1);
        $this->ok('PATCH', '/groups/' . $group, ['resultsHidden' => true]);
        $this->ok('POST', '/api/results-hiding', ['mode' => 'open']);

        // The strip's "Vyhlásit" shows the last game, although its group still hides the others
        $this->ok('POST', '/api/results-hiding/announce');
        self::assertStringNotContainsString('results.hidden', $this->gate());

        $this->ok('POST', '/api/results-hiding', ['mode' => 'open']);
        $this->ok('POST', '/groups/' . $group . '/announce');

        self::assertFalse($this->ok('GET', '/groups/' . $group)['resultsHidden']);
        // The gate's switch is the gate's own: the ranking, asked for by hand, is shown all the same
        self::assertTrue($this->ok('GET', '/api/results-hiding')['hidden']);
        self::assertStringContainsString('group_ranking', $this->gate());
        self::assertStringContainsString('results.hidden', $this->shown($this->lastGame($group)));
    }

    #[Test]
    public function hiding_a_group_takes_its_announced_ranking_off_the_gate(): void {
        $group = SessionGroupWorld::birthday(games: 1);
        $this->ok('POST', '/groups/' . $group . '/announce');
        self::assertStringContainsString('group_ranking', $this->gate());

        $this->ok('PATCH', '/groups/' . $group, ['resultsHidden' => true]);

        self::assertStringNotContainsString('group_ranking', $this->gate());
    }

    #[Test]
    public function the_page_is_told_which_groups_hide_their_results(): void {
        $hidden = SessionGroupWorld::birthday(games: 1);
        SessionGroupWorld::birthday('Druhé narozeniny', games: 1);
        self::assertSame([], $this->ok('GET', '/groups/hidden')['groups']);

        $this->ok('PATCH', '/groups/' . $hidden, ['resultsHidden' => true]);

        $listed = $this->ok('GET', '/groups/hidden')['groups'];
        self::assertSame([$hidden], array_column($listed, 'id'));
        self::assertFalse($listed[0]['playing']);
        self::assertNotSame('', $listed[0]['name']);
    }

    private function lastGame(int $groupId): string {
        $games = $this->ok('GET', '/groups/' . $groupId)['gamesPlayed'];

        return $games[array_key_last($games)]['code'];
    }

    /** The screen the gate shows of a game asked for by hand */
    private function shown(string $code): string {
        $id = (int) DB::select('games', '[id]')->where('[code] = %s', $code)->fetchSingle(false);
        $this->ok('POST', '/gate/set/all', ['game' => $id]);

        return $this->gate();
    }

    private function gate(): string {
        return InProcessClient::send('GET', '/gate')->getHeaderLine('X-Screen');
    }

    #[Test]
    public function hiding_a_group_hides_its_game_announced_before(): void {
        $group = SessionGroupWorld::birthday(games: 1);
        $this->ok('POST', '/api/results-hiding', ['mode' => 'open']);
        $this->ok('POST', '/api/results-hiding/announce');
        self::assertStringNotContainsString('results.hidden', $this->gate());

        $this->ok('PATCH', '/groups/' . $group, ['resultsHidden' => true]);

        self::assertStringContainsString('results.hidden', $this->gate());
    }

    #[Test]
    public function switching_the_gates_hiding_on_takes_an_announced_ranking_off_the_gate(): void {
        $group = SessionGroupWorld::birthday(games: 1);
        $this->ok('POST', '/groups/' . $group . '/announce');
        self::assertStringContainsString('group_ranking', $this->gate());

        $this->ok('POST', '/api/results-hiding', ['mode' => 'open']);

        self::assertStringNotContainsString('group_ranking', $this->gate());
    }

    /** @return iterable<string,array{string,string}> */
    public static function ends(): iterable {
        yield 'in the evening: the next morning' => ['2026-12-30 20:00', '2026-12-31 05:00'];
        yield 'after midnight: the same morning' => ['2026-12-31 00:30', '2026-12-31 05:00'];
        yield 'at five: a day later' => ['2026-12-31 05:00', '2027-01-01 05:00'];
        yield 'over the spring forward' => ['2027-03-27 22:00', '2027-03-28 05:00'];
        yield 'over the autumn back' => ['2026-10-24 22:00', '2026-10-25 05:00'];
    }

    #[Test]
    #[DataProvider('ends')]
    public function hiding_a_group_ends_at_five_in_the_morning(string $on, string $end): void {
        $group = SessionGroupWorld::birthday(games: 1);
        $code = $this->lastGame($group);
        $this->at($on);
        $this->ok('PATCH', '/groups/' . $group, ['resultsHidden' => true]);

        $this->at($end . ' -1 second');
        self::assertSame([self::time($end)], array_column($this->ok('GET', '/groups/hidden')['groups'], 'until'));
        self::assertSame([true, true], $this->switchedOn($group));
        self::assertStringContainsString('results.hidden', $this->shown($code));

        // Nothing runs at five: what is read then is off
        $this->at($end);
        $answer = $this->ok('GET', '/groups/hidden');
        self::assertSame([[], self::time($end)], [$answer['groups'], $answer['now']]);
        self::assertSame([false, false], $this->switchedOn($group));
        self::assertStringNotContainsString('results.hidden', $this->shown($code));
    }

    #[Test]
    public function only_hiding_again_starts_a_new_period(): void {
        $group = SessionGroupWorld::birthday(games: 1);
        $this->at('2026-12-30 20:00');
        $this->ok('PATCH', '/groups/' . $group, ['resultsHidden' => true]);

        $this->at('2026-12-31 04:00');
        $this->ok('PATCH', '/groups/' . $group, ['name' => 'Oslava']);
        self::assertSame([self::time('2026-12-31 05:00')], array_column($this->ok('GET', '/groups/hidden')['groups'], 'until'));

        $this->at('2026-12-31 14:00');
        $this->ok('PATCH', '/groups/' . $group, ['name' => 'Narozeniny']);
        self::assertSame([false, false], $this->switchedOn($group));

        $this->ok('PATCH', '/groups/' . $group, ['resultsHidden' => true]);
        self::assertSame([self::time('2027-01-01 05:00')], array_column($this->ok('GET', '/groups/hidden')['groups'], 'until'));
    }

    #[Test]
    public function a_game_loaded_before_five_stays_hidden_while_the_gate_shows_it_by_itself(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $this->at('2026-12-30 23:00');
        $this->ok('PATCH', '/groups/' . $group, ['resultsHidden' => true]);
        $late = $this->playedAt($group, '2026-12-31 04:50');
        $next = $this->playedAt($group, '2026-12-31 05:00');

        $this->at('2026-12-31 05:10');

        self::assertTrue($this->gateHidesByItself($late));
        self::assertFalse($this->gateHidesByItself($next));
        self::assertStringNotContainsString('results.hidden', $this->shown($late), 'asked for by hand');

        // Switched off by the staff, nothing is covered any more
        $this->ok('PATCH', '/groups/' . $group, ['resultsHidden' => false]);
        self::assertFalse($this->gateHidesByItself($late));
    }

    #[Test]
    public function the_page_is_told_of_an_ended_hiding_while_the_gate_still_hides_the_game(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $other = SessionGroupWorld::birthday('Druhé narozeniny', games: 0);
        $this->ok('PATCH', '/groups/' . $group, ['resultsHidden' => true]);
        $code = $this->playedAt($group, '-15 minutes -5 seconds');
        self::assertSame([], $this->ok('GET', '/groups/hidden')['lingering']);

        $this->endHiding($group, '-1 minute');

        $answer = $this->ok('GET', '/groups/hidden');
        self::assertSame([[], [['id' => $group, 'name' => 'Kubovy narozeniny']]], [$answer['groups'], $answer['lingering']]);
        self::assertTrue($this->gateHidesByItself($code));

        // The strip's "Zobrazit"
        $this->ok('PATCH', '/groups/' . $group, ['resultsHidden' => false]);
        self::assertSame([], $this->ok('GET', '/groups/hidden')['lingering']);
        self::assertFalse($this->gateHidesByItself($code));

        // The next game on the gate takes it away by itself
        $this->ok('PATCH', '/groups/' . $group, ['resultsHidden' => true]);
        $this->endHiding($group, '-1 minute');
        $this->playedAt($other, '-15 minutes -2 seconds');
        self::assertSame([], $this->ok('GET', '/groups/hidden')['lingering']);
    }

    /** Versions before the end of a hiding read only `results_hidden`, and hide without an end */
    #[Test]
    public function an_older_version_reads_no_group_as_hidden(): void {
        $group = SessionGroupWorld::birthday(games: 1);
        $this->ok('PATCH', '/groups/' . $group, ['resultsHidden' => true]);

        self::assertSame(0, $this->oldFlag($group));
    }

    /** @return iterable<string,array{string|null}> */
    public static function oldHidings(): iterable {
        yield 'hidden before the update' => [null];
        yield 'ticked in an older version gone back to, over an ended hiding' => ['2026-12-29 05:00'];
    }

    /** Their time is not known: the update itself must uncover nothing */
    #[Test]
    #[DataProvider('oldHidings')]
    public function a_group_an_older_version_hid_stays_hidden_until_the_next_five(?string $until): void {
        $group = SessionGroupWorld::birthday(games: 1);
        DB::getConnection()->query(
            'UPDATE [session_group_state] SET [results_hidden] = 1, [results_hidden_until] = %iN WHERE [group_id] = %i',
            $until === null ? null : self::time($until),
            $group,
        );

        $this->at('2026-12-30 21:00');
        self::assertTrue(EndGroupHiding::install());
        self::assertSame([self::time('2026-12-31 05:00')], array_column($this->ok('GET', '/groups/hidden')['groups'], 'until'));
        self::assertSame(0, $this->oldFlag($group));

        // The installer runs on every start of the arena: it moves no end
        $this->at('2026-12-31 14:00');
        self::assertTrue(EndGroupHiding::install());
        self::assertSame([false, false], $this->switchedOn($group));
    }

    private function oldFlag(int $group): int {
        return (int) DB::getConnection()->query('SELECT [results_hidden] FROM [session_group_state] WHERE [group_id] = %i', $group)->fetchSingle();
    }

    private function endHiding(int $group, string $when): void {
        DB::getConnection()->query(
            'UPDATE [session_group_state] SET [results_hidden_until] = %i WHERE [group_id] = %i',
            self::time($when),
            $group,
        );
    }

    /** From now on the session groups read this time from their clock */
    private function at(string $time): void {
        if ($this->clock !== null) {
            $this->clock->modify($time);
            return;
        }
        $this->clock = new MockClock(new DateTimeImmutable($time, new DateTimeZone('Europe/Prague')));
        $repository = new GroupRepository(DB::getConnection(), $this->clock);
        $this->buildGroups($repository);
        $switch = App::getServiceByType(SessionGroupsSwitch::class);
        self::assertNotNull($switch);
        $results = App::getServiceByType(ResultsHiding::class);
        self::assertNotNull($results);
        App::getContainer()->addService('groups.hiding', new GroupHiding($switch, $repository, $results));
    }

    #[After]
    protected function giveTheClockBack(): void {
        if ($this->clock !== null) {
            $this->buildGroups(null);
            $this->clock = null;
        }
    }

    /** What is built with the repository is built again, with the one given or the application's own */
    private function buildGroups(?GroupRepository $repository): void {
        $container = App::getContainer();
        $container->removeService('groups.repository');
        if ($repository !== null) {
            $container->addService('groups.repository', $repository);
        }
        self::switches(true);
    }

    private static function time(string $time): int {
        return new DateTimeImmutable($time, new DateTimeZone('Europe/Prague'))->getTimestamp();
    }

    /** @return array{bool,bool} The switch as the group's detail and the list of groups say it */
    private function switchedOn(int $group): array {
        $listed = array_column($this->ok('GET', '/groups?state=active')['groups'], 'resultsHidden', 'id');

        return [$this->ok('GET', '/groups/' . $group)['resultsHidden'], $listed[$group]];
    }

    private function playedAt(int $group, string $time): string {
        return SessionGroupWorld::game(
            $group,
            [['id' => null, 'name' => 'Red', 'color' => 0, 'people' => ['Host'], 'ids' => []]],
            new DateTimeImmutable($time, new DateTimeZone('Europe/Prague')),
        );
    }

    private function gateHidesByItself(string $code): bool {
        $game = App::getServiceByType(GateGames::class)?->game($code);
        self::assertNotNull($game);
        self::assertArrayNotHasKey(Gate::MANUAL_RESULTS_GAME_META, $game->getMeta());
        $hiding = App::getServiceByType(GroupHiding::class);
        self::assertNotNull($hiding);

        return $hiding->hides($game);
    }
}
