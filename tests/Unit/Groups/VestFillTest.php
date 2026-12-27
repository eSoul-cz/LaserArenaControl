<?php

declare(strict_types=1);

namespace Tests\Unit\Groups;

use App\Groups\Domain\VestFill;
use PHPUnit\Framework\TestCase;

class VestFillTest extends TestCase
{
    private const array VESTS = [1, 2, 3, 4, 5];

    public function test_preferred_vests_first_then_the_free_ones_in_order(): void {
        $plan = VestFill::fill([10 => null, 11 => 1, 12 => null, 13 => 4], self::VESTS);

        self::assertSame([10 => 2, 11 => 1, 12 => 3, 13 => 4], $plan->vests);
        self::assertSame([], $plan->conflicts);
    }

    public function test_out_of_order_and_occupied_vests_are_skipped(): void {
        $plan = VestFill::fill([10 => 2, 11 => null], self::VESTS, outOfOrder: [1, 2], occupied: [3]);

        self::assertSame([10 => 4, 11 => 5], $plan->vests);
        self::assertSame([], $plan->conflicts);
    }

    public function test_two_wanting_one_vest(): void {
        $plan = VestFill::fill([10 => 3, 11 => 3, 12 => null], self::VESTS);

        self::assertSame([10 => 3, 11 => 1, 12 => 2], $plan->vests);
        self::assertSame([3 => [10, 11]], $plan->conflicts);
    }

    public function test_the_preference_can_be_switched_off(): void {
        $plan = VestFill::fill([10 => 3, 11 => 3], self::VESTS, respect: false);

        self::assertSame([10 => 1, 11 => 2], $plan->vests);
        self::assertSame([], $plan->conflicts);
    }

    public function test_a_vest_the_arena_does_not_have_is_no_preference(): void {
        self::assertSame([10 => 1], VestFill::fill([10 => 30], self::VESTS)->vests);
    }

    public function test_people_without_a_vest_are_named(): void {
        $plan = VestFill::fill([10 => null, 11 => null, 12 => 2], [1, 2]);

        self::assertSame([10 => 1, 12 => 2], $plan->vests);
        self::assertSame([11], $plan->unplaced);
    }
}
