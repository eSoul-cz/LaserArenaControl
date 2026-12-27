<?php

declare(strict_types=1);

namespace Tests\Unit\Groups;

use App\Groups\Domain\Strength;
use App\Groups\Domain\StrengthPerson;
use PHPUnit\Framework\TestCase;

class StrengthTest extends TestCase
{
    public function test_the_rating_is_before_the_stars(): void {
        $strength = Strength::of([new StrengthPerson(1, rating: 500.0, stars: 1)]);

        self::assertSame(500.0, $strength[1]);
    }

    public function test_stars_are_scaled_on_the_people_who_have_both(): void {
        $strength = Strength::of([
            new StrengthPerson(1, rating: 200.0, stars: 2),
            new StrengthPerson(2, stars: 4, averageSkill: 500.0, games: 3),
            new StrengthPerson(3, stars: 6),
        ]);

        // (200 + 500) / (2 + 4) a star
        self::assertEqualsWithDelta(700.0, $strength[3], 0.001);
    }

    public function test_without_such_people_stars_are_around_the_median(): void {
        $strength = Strength::of([
            new StrengthPerson(1, rating: 200.0),
            new StrengthPerson(2, rating: 400.0),
            new StrengthPerson(3, rating: 900.0),
            new StrengthPerson(4, stars: 1),
            new StrengthPerson(5, stars: 6),
            new StrengthPerson(6),
        ]);

        self::assertEqualsWithDelta(300.0, $strength[4], 0.001);
        self::assertEqualsWithDelta(500.0, $strength[5], 0.001);
        self::assertSame(400.0, $strength[6]);
    }

    public function test_stars_order_a_group_nothing_else_is_known_about(): void {
        $strength = Strength::of([
            new StrengthPerson(1, stars: 2),
            new StrengthPerson(2),
            new StrengthPerson(3, stars: 5),
        ]);

        self::assertLessThan($strength[2], $strength[1]);
        self::assertGreaterThan($strength[2], $strength[3]);
        self::assertSame(Strength::UNKNOWN, $strength[2]);
    }

    public function test_the_games_take_over(): void {
        $strength = Strength::of([
            new StrengthPerson(1, rating: 600.0),
            new StrengthPerson(2, rating: 600.0, averageSkill: 300.0, games: 1),
            new StrengthPerson(3, rating: 600.0, averageSkill: 300.0, games: 2),
            new StrengthPerson(4, rating: 600.0, averageSkill: 300.0, games: 3),
        ]);

        self::assertEqualsWithDelta(450.0, $strength[2], 0.001);
        self::assertEqualsWithDelta(400.0, $strength[3], 0.001);
        self::assertSame(300.0, $strength[4]);
    }
}
