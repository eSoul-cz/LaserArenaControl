<?php

declare(strict_types=1);

namespace Tests\Integration;

use DateTimeImmutable;
use Lsr\Db\DB;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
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
}
