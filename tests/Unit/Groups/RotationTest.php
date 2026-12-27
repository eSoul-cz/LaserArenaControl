<?php

declare(strict_types=1);

namespace Tests\Unit\Groups;

use App\Groups\Domain\Rotation;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * The tests of the game organiser the algorithm is taken from, on games instead of a stored state, and properties of it.
 */
class RotationTest extends TestCase
{
    private const int SEEDS = 200;
    private const array FOUR = [1, 2, 3, 4];

    private static function rotation(int $seed): Rotation {
        return new Rotation(new Randomizer(new Mt19937($seed)));
    }

    public function test_everybody_plays_before_anybody_repeats(): void {
        for ($seed = 0; $seed < self::SEEDS; $seed++) {
            [$one, $two] = self::rotation($seed)->generate(self::FOUR, [], 2, 2);

            self::assertCount(2, $one);
            self::assertCount(2, $two);
            self::assertCount(4, array_unique([...$one, ...$two]));
        }
    }

    public function test_uneven_division_fills_up_without_duplicates(): void {
        for ($seed = 0; $seed < self::SEEDS; $seed++) {
            $games = self::rotation($seed)->generate([1, 2, 3, 4, 5], [], 2, 3);

            self::assertCount(2, array_unique($games[2]));
        }
    }

    public function test_games_advance_the_rounds(): void {
        $rotation = self::rotation(1);
        [$one] = $rotation->generate(self::FOUR, [], 2, 1);
        $state = Rotation::state(self::FOUR, [$one]);
        self::assertSame(1, $state->round);

        [$two] = $rotation->generate(self::FOUR, [$one], 2, 1);
        $state = Rotation::state(self::FOUR, [$one, $two]);

        self::assertSame(1, $state->round);
        foreach ([...$one, ...$two] as $person) {
            self::assertSame(1, $state->rounds[$person]);
        }
    }

    public function test_several_games_at_once_all_count(): void {
        $games = self::rotation(1)->generate(self::FOUR, [], 2, 3);

        self::assertCount(3, $games);
        self::assertSame(6, array_sum(Rotation::state(self::FOUR, $games)->played));
    }

    public function test_a_person_added_later_is_counted(): void {
        $state = Rotation::state([1, 2, 3], [[1, 2]]);

        self::assertNull($state->rounds[3]);
        self::assertSame(0, $state->played[3]);
        self::assertTrue($state->onTurn(3));
        self::assertFalse($state->onTurn(1));
    }

    public function test_without_games_everybody_waits(): void {
        $state = Rotation::state([1, 2, 3], []);

        self::assertSame(0, $state->round);
        foreach ([1, 2, 3] as $person) {
            self::assertTrue($state->onTurn($person));
            self::assertSame(0, $state->played[$person]);
        }
    }

    public function test_the_newest_round_counts_whoever_is_named_last_in_a_game(): void {
        self::assertSame(2, Rotation::state([1, 2, 3], [[1, 2], [1, 3]])->round);
    }

    public function test_somebody_removed_from_the_group_does_not_count(): void {
        $state = Rotation::state([1, 2], [[1, 9], [1, 9]]);

        self::assertSame(2, $state->round);
        self::assertSame([1 => 2, 2 => null], $state->rounds);
    }

    public function test_fewer_people_than_the_size_all_play_once(): void {
        [$game] = self::rotation(1)->generate([1, 2, 3], [], 6, 1);

        self::assertEqualsCanonicalizing([1, 2, 3], $game);
    }

    public function test_who_fills_up_moves_into_the_next_round(): void {
        for ($seed = 0; $seed < self::SEEDS; $seed++) {
            $people = [1, 2, 3, 4, 5];
            $games = self::rotation($seed)->generate($people, [], 2, 3);
            [$last] = array_values(array_diff($people, $games[0], $games[1]));
            self::assertContains($last, $games[2]);
            [$filled] = array_values(array_diff($games[2], [$last]));

            $state = Rotation::state($people, $games);

            self::assertSame(1, $state->rounds[$last]);
            self::assertSame(2, $state->rounds[$filled]);
            self::assertSame(2, $state->round);
            [$next] = self::rotation($seed)->generate($people, $games, 2, 1);
            self::assertNotContains($filled, $next);
        }
    }

    public function test_a_latecomer_joins_the_present_round_and_does_not_catch_up(): void {
        $games = self::rotation(1)->generate(self::FOUR, [], 2, 6);
        $people = [...self::FOUR, 5];

        [$next] = self::rotation(2)->generate($people, $games, 2, 1);
        $state = Rotation::state($people, [...$games, $next]);

        self::assertContains(5, $next);
        self::assertSame(3, $state->rounds[5]);
        self::assertSame(1, $state->played[5]);
    }

    public function test_who_pauses_is_left_out_and_is_behind_afterwards(): void {
        for ($seed = 0; $seed < self::SEEDS; $seed++) {
            $rotation = self::rotation($seed);
            $games = $rotation->generate(self::FOUR, [], 2, 3, [4]);
            foreach ($games as $game) {
                self::assertNotContains(4, $game);
            }

            [$next] = $rotation->generate(self::FOUR, $games, 2, 1);

            self::assertContains(4, $next);
        }
    }

    public function test_games_prepared_another_way_count(): void {
        for ($seed = 0; $seed < self::SEEDS; $seed++) {
            [$next] = self::rotation($seed)->generate(self::FOUR, [[1, 2]], 2, 1);

            self::assertEqualsCanonicalizing([3, 4], $next);
        }
    }

    public function test_the_choice_among_equals_is_random(): void {
        $seen = [];
        for ($seed = 0; $seed < 300; $seed++) {
            [$game] = self::rotation($seed)->generate(self::FOUR, [], 2, 1);
            sort($game);
            $seen[implode('-', $game)] = true;
        }

        self::assertCount(6, $seen);
    }

    /**
     * @return iterable<string,array{list<int>,int,int,list<int>}>
     */
    public static function provideRefused(): iterable {
        yield 'nobody' => [[], 2, 1, []];
        yield 'everybody pauses' => [[1], 2, 1, [1]];
        yield 'no size' => [[1], 0, 1, []];
        yield 'no games' => [[1], 2, 0, []];
    }

    /**
     * @param list<int> $people
     * @param list<int> $paused
     */
    #[DataProvider('provideRefused')]
    public function test_refused(array $people, int $size, int $count, array $paused): void {
        $this->expectException(InvalidArgumentException::class);

        self::rotation(1)->generate($people, [], $size, $count, $paused);
    }

    public function test_nobody_plays_twice_before_everybody_has_played_once(): void {
        for ($seed = 0; $seed < 500; $seed++) {
            $random = new Randomizer(new Mt19937($seed));
            $people = range(1, $random->getInt(1, 30));
            $size = $random->getInt(1, 14);
            $games = self::rotation($seed)->generate($people, [], $size, 25);

            foreach (range(1, count($games)) as $played) {
                $counts = Rotation::state($people, array_slice($games, 0, $played))->played;
                self::assertNotEmpty($counts);
                self::assertLessThanOrEqual(1, max($counts) - min($counts), "seed {$seed}, game {$played}");
            }
            foreach ($games as $game) {
                self::assertCount(min($size, count($people)), array_unique($game), "seed {$seed}");
            }
        }
    }

    public function test_a_latecomer_gets_the_present_round(): void {
        for ($seed = 0; $seed < 500; $seed++) {
            $random = new Randomizer(new Mt19937($seed));
            $people = range(1, $random->getInt(4, 20));
            $size = $random->getInt(1, 3);
            $games = self::rotation($seed)->generate($people, [], $size, $random->getInt(1, 40));
            $round = Rotation::state($people, $games)->round;
            $all = [...$people, 99];

            self::assertTrue(Rotation::state($all, $games)->onTurn(99));
            $after = Rotation::state($all, [...$games, [99]]);

            self::assertSame($round, $after->rounds[99], "seed {$seed}");
            self::assertSame($round, $after->round, "seed {$seed}");
        }
    }

    public function test_a_removed_prepared_game_equals_never_having_made_it(): void {
        for ($seed = 0; $seed < 300; $seed++) {
            $random = new Randomizer(new Mt19937($seed));
            $people = range(1, $random->getInt(2, 20));
            $size = $random->getInt(1, 8);
            $before = self::rotation($seed)->generate($people, [], $size, $random->getInt(1, 10));
            $prepared = self::rotation($seed + 1)->generate($people, $before, $size, 1);
            $left = [...$before, ...$prepared];
            array_pop($left);

            self::assertEquals(Rotation::state($people, $before), Rotation::state($people, $left));
            self::assertSame(
                self::rotation($seed + 2)->generate($people, $before, $size, 3),
                self::rotation($seed + 2)->generate($people, $left, $size, 3),
            );
        }
    }
}
