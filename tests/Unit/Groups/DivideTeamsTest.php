<?php

declare(strict_types=1);

namespace Tests\Unit\Groups;

use App\Groups\Domain\DividePlan;
use App\Groups\Domain\DivideTeams;
use App\Groups\Domain\DivideWho;
use App\Groups\Domain\TeamState;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

class DivideTeamsTest extends TestCase
{
    private static function divide(int $seed = 1): DivideTeams {
        return new DivideTeams(new Randomizer(new Mt19937($seed)));
    }

    /**
     * @return array<int,float>
     */
    private static function equal(int $people): array {
        return array_fill(1, $people, 300.0);
    }

    public function test_only_people_without_a_team_are_divided(): void {
        $plan = self::divide()->plan(
            self::equal(8),
            [new TeamState(1, [1, 2, 3], fixed: true)],
            DivideWho::Free,
            3,
            fill: false,
            create: true,
            fair: false,
        );

        self::assertSame([], $plan->changed);
        self::assertSame([3, 2], array_map(count(...), $plan->created));
        self::assertEqualsCanonicalizing([4, 5, 6, 7, 8], array_merge(...$plan->created));
    }

    public function test_no_more_new_teams_than_needed(): void {
        $plan = self::divide()->plan(self::equal(9), [], DivideWho::Free, 3, fill: false, create: true, fair: false);

        self::assertSame([3, 3, 3], array_map(count(...), $plan->created));
    }

    public function test_free_places_are_filled_first_and_the_rest_make_new_teams(): void {
        $plan = self::divide()->plan(
            self::equal(10),
            [new TeamState(1, [1, 2, 3]), new TeamState(2, [4])],
            DivideWho::Free,
            4,
            fill: true,
            create: true,
            fair: false,
        );

        self::assertCount(4, $plan->changed[1]);
        self::assertCount(4, $plan->changed[2]);
        self::assertSame([2], array_map(count(...), $plan->created));
        self::assertSame([], $plan->noRoom);
    }

    public function test_without_new_teams_there_may_be_no_room(): void {
        $plan = self::divide()->plan(
            self::equal(6),
            [new TeamState(1, [1]), new TeamState(2, [2])],
            DivideWho::Free,
            2,
            fill: true,
            create: false,
            fair: true,
        );

        self::assertSame([], $plan->created);
        self::assertCount(2, $plan->noRoom);
        self::assertEqualsCanonicalizing(
            [3, 4, 5, 6],
            [...array_slice($plan->changed[1], 1), ...array_slice($plan->changed[2], 1), ...$plan->noRoom],
        );
    }

    public function test_everybody_anew_into_new_teams_empties_the_old_ones(): void {
        $plan = self::divide()->plan(
            self::equal(6),
            [new TeamState(1, [1, 2], fixed: true), new TeamState(2, [3, 4])],
            DivideWho::All,
            3,
            fill: false,
            create: true,
            fair: false,
            paused: [2],
        );

        self::assertSame([1 => [2], 2 => []], $plan->changed);
        self::assertSame([2], $plan->removed);
        self::assertSame([3, 2], array_map(count(...), $plan->created));
        self::assertSame([2], $plan->paused);
        self::assertNotContains(2, array_merge(...$plan->created));
    }

    public function test_only_teams_the_division_empties_and_that_never_played_are_removed(): void {
        $plan = self::divide()->plan(
            self::equal(6),
            [new TeamState(1, [1, 2], fixed: true), new TeamState(2, [3, 4]), new TeamState(3, [])],
            DivideWho::All,
            3,
            fill: false,
            create: true,
            fair: false,
        );

        // The fixed one keeps its games and is retired; the one emptied by hand before stays.
        self::assertSame([1 => [], 2 => []], $plan->changed);
        self::assertSame([2], $plan->removed);
    }

    public function test_who_gets_no_place_in_fair_teams_is_drawn(): void {
        $out = [];
        for ($seed = 0; $seed < 100; $seed++) {
            $plan = self::divide($seed)->plan(
                [1 => 900.0, 2 => 500.0, 3 => 100.0],
                [new TeamState(1, [])],
                DivideWho::Free,
                2,
                fill: true,
                create: false,
                fair: true,
            );
            self::assertCount(1, $plan->noRoom);
            $out[$plan->noRoom[0]] = true;
        }

        self::assertCount(3, $out);
    }

    public function test_a_paused_team_is_not_touched(): void {
        $plan = self::divide()->plan(
            self::equal(5),
            [new TeamState(1, [1], paused: true), new TeamState(2, [2])],
            DivideWho::All,
            8,
            fill: true,
            create: false,
            fair: false,
        );

        self::assertArrayNotHasKey(1, $plan->changed);
        self::assertEqualsCanonicalizing([2, 3, 4, 5], $plan->changed[2]);
        self::assertSame([1], $plan->paused);
    }

    public function test_fair_counts_who_is_in_the_team_already(): void {
        $plan = self::divide()->plan(
            [1 => 900.0, 2 => 100.0, 3 => 800.0, 4 => 100.0],
            [new TeamState(1, [1]), new TeamState(2, [2])],
            DivideWho::Free,
            2,
            fill: true,
            create: false,
            fair: true,
        );

        self::assertSame([1 => [1, 4], 2 => [2, 3]], $plan->changed);
    }

    public function test_fair_swaps_until_no_swap_helps(): void {
        // Strongest to the weakest side alone gives 8+5+4 against 7+6.
        $strength = [1 => 8.0, 2 => 7.0, 3 => 6.0, 4 => 5.0, 5 => 4.0];

        $plan = self::divide()->plan($strength, [], DivideWho::Free, 3, fill: false, create: true, fair: true);

        self::assertSame([15.0, 15.0], self::sums($plan, $strength));
    }

    public function test_fair_sums_differ_less_than_random_ones(): void {
        $fair = $random = 0.0;
        for ($seed = 0; $seed < 200; $seed++) {
            $data = new Randomizer(new Mt19937($seed));
            // Average skill spread like in an arena: most between 100 and 600, a few far above.
            $strength = [];
            foreach (range(1, $data->getInt(6, 30)) as $person) {
                $strength[$person] = $data->getInt(1, 10) === 1
                    ? (float) $data->getInt(600, 1000)
                    : ($data->getInt(100, 600) + $data->getInt(100, 600)) / 2;
            }
            $size = $data->getInt(3, 6);
            foreach ([true, false] as $isFair) {
                $plan = self::divide($seed)->plan($strength, [], DivideWho::Free, $size, false, true, $isFair);
                $sums = self::sums($plan, $strength);
                $counts = array_map(count(...), $plan->created);
                self::assertNotEmpty($counts);
                self::assertLessThanOrEqual(1, max($counts) - min($counts));
                // Sums of teams of one size compare directly; a smaller team has one person less.
                $spread = 0.0;
                foreach (array_unique($counts) as $count) {
                    $same = array_intersect_key($sums, array_filter($counts, static fn (int $c): bool => $c === $count));
                    self::assertNotEmpty($same);
                    $spread += max($same) - min($same);
                }
                $isFair ? $fair += $spread : $random += $spread;
            }
        }

        self::assertLessThan($random / 5, $fair);
    }

    /**
     * @return iterable<string,array{int,bool,bool}>
     */
    public static function provideRefused(): iterable {
        yield 'no size' => [0, true, true];
        yield 'nowhere to go' => [3, false, false];
    }

    #[DataProvider('provideRefused')]
    public function test_size_and_target_are_needed(int $size, bool $fill, bool $create): void {
        $this->expectException(InvalidArgumentException::class);

        self::divide()->plan(self::equal(4), [], DivideWho::All, $size, $fill, $create, false);
    }

    /**
     * @param array<int,float> $strength
     *
     * @return list<float> Of the new teams
     */
    private static function sums(DividePlan $plan, array $strength): array {
        return array_map(
            static fn (array $team): float => (float) array_sum(array_map(static fn (int $id): float => $strength[$id], $team)),
            $plan->created,
        );
    }
}
