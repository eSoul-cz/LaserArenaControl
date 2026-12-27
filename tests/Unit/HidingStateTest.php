<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Gate\Hiding\HidingMode;
use App\Gate\Hiding\HidingState;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The gate's switch to hide results: which games it covers and when it ends.
 */
final class HidingStateTest extends TestCase
{
    #[Test]
    public function until_switched_off_covers_the_game_on_the_gate_and_every_next_one_until_five(): void {
        $state = HidingState::start(HidingMode::OPEN, 0, self::at('2026-03-10 18:00'));

        self::assertTrue($state->isActive(self::time('2026-03-11 04:59:59')));
        self::assertFalse($state->isActive(self::time('2026-03-11 05:00')));
        self::assertTrue($state->covers('evo6', self::time('2026-03-10 17:40')), 'loaded before the switch, on the gate');
        self::assertTrue($state->covers('evo6', self::time('2026-03-11 04:59')));
        self::assertFalse($state->covers('evo6', self::time('2026-03-11 05:00')));
    }

    #[Test]
    public function a_game_running_over_five_stays_covered_after_the_switch_ended(): void {
        $state = HidingState::start(HidingMode::OPEN, 0, self::at('2026-03-10 23:00'))
            ->loaded('evo6', self::time('2026-03-11 04:50'), false);

        self::assertFalse($state->isActive(self::time('2026-03-11 05:05')));
        self::assertTrue($state->covers('evo6', self::time('2026-03-11 04:50')));
    }

    /** @return iterable<string,array{string,string,int}> */
    public static function ends(): iterable {
        yield 'before five: the same morning' => ['2026-03-10 04:30', '2026-03-10 05:00', 30 * 60];
        yield 'after five: the next morning' => ['2026-03-10 05:00', '2026-03-11 05:00', 24 * 3600];
        yield 'over the spring forward' => ['2026-03-28 22:00', '2026-03-29 05:00', 6 * 3600];
        yield 'over the autumn back' => ['2026-10-24 22:00', '2026-10-25 05:00', 8 * 3600];
    }

    #[Test]
    #[DataProvider('ends')]
    public function it_ends_at_five_on_the_arena_clock(string $now, string $end, int $seconds): void {
        $state = HidingState::start(HidingMode::OPEN, 0, self::at($now));

        self::assertSame(self::time($end), $state->until);
        self::assertSame($seconds, $state->until - $state->since);
    }

    #[Test]
    public function minutes_end_at_their_time_and_at_the_latest_at_five(): void {
        $state = HidingState::start(HidingMode::MINUTES, 30, self::at('2026-03-10 18:00'));
        $late = HidingState::start(HidingMode::MINUTES, 120, self::at('2026-03-11 04:00'));

        self::assertSame(self::time('2026-03-10 18:30'), $state->until);
        self::assertTrue($state->isActive(self::time('2026-03-10 18:29:59')));
        self::assertFalse($state->isActive(self::time('2026-03-10 18:30')));
        self::assertSame(self::time('2026-03-11 05:00'), $late->until);
        // Minutes running out while the results are on the gate leave them hidden; the game after shows its own.
        self::assertTrue($state->covers('evo6', self::time('2026-03-10 18:25')));
        self::assertFalse($state->covers('evo6', self::time('2026-03-10 18:30')));
    }

    #[Test]
    public function minutes_over_the_spring_forward_are_minutes_of_time_not_of_the_clock(): void {
        $state = HidingState::start(HidingMode::MINUTES, 90, self::at('2026-03-29 01:00'));

        self::assertSame(self::time('2026-03-29 03:30'), $state->until);
    }

    #[Test]
    public function the_next_game_is_covered_and_stays_on_until_the_game_after_it(): void {
        $start = self::time('2026-03-10 18:00');
        $state = HidingState::start(HidingMode::GAMES, 1, self::at('2026-03-10 18:00'));

        self::assertTrue($state->isActive($start), 'switched on, waiting for its game');
        self::assertFalse($state->covers('evo6', $start - 600), 'the game played before keeps showing');

        $loaded = $state->loaded('evo6', $start + 60, false);
        self::assertTrue($loaded->isActive($start + 700), 'the counted game is the one shown');
        self::assertTrue($loaded->covers('evo6', $start + 60));

        $next = $loaded->loaded('evo6', $start + 900, false);
        self::assertFalse($next->isActive($start + 900));
        self::assertTrue($next->covers('evo6', $start + 60), 'results imported late stay hidden');
        self::assertFalse($next->covers('evo6', $start + 900));
    }

    #[Test]
    public function several_games_count_down_with_each_load(): void {
        $start = self::time('2026-03-10 18:00');
        $state = HidingState::start(HidingMode::GAMES, 2, self::at('2026-03-10 18:00'))
            ->loaded('evo6', $start + 100, false);

        self::assertSame(1, $state->remaining);
        $state = $state->loaded('evo6', $start + 1000, false);
        self::assertSame(0, $state->remaining);
        $state = $state->loaded('evo6', $start + 2000, false);

        self::assertTrue($state->covers('evo6', $start + 100));
        self::assertTrue($state->covers('evo6', $start + 1000));
        self::assertFalse($state->covers('evo6', $start + 2000));
    }

    #[Test]
    public function a_game_loaded_again_before_it_was_played_is_one_game(): void {
        $start = self::time('2026-03-10 18:00');
        $once = HidingState::start(HidingMode::GAMES, 1, self::at('2026-03-10 18:00'))
            ->loaded('evo6', $start + 60, false);

        // Loaded again, or cancelled and another one loaded: no game was played from the first load.
        $again = $once->loaded('evo6', $start + 90, true);

        self::assertSame(0, $again->remaining);
        self::assertTrue($again->isActive($start + 90));
        self::assertTrue($again->covers('evo6', $start + 90));
        self::assertFalse($again->loaded('evo6', $start + 900, false)->covers('evo6', $start + 900));
    }

    #[Test]
    public function two_console_systems_count_their_games_together_and_end_each_on_its_own(): void {
        $start = self::time('2026-03-10 18:00');
        $state = HidingState::start(HidingMode::GAMES, 1, self::at('2026-03-10 18:00'))
            ->loaded('evo5', $start + 60, false)
            ->loaded('evo6', $start + 120, false);

        self::assertTrue($state->isActive($start + 120), 'the counted game of evo5 is still the one shown');
        self::assertTrue($state->covers('evo5', $start + 60));
        self::assertFalse($state->covers('evo6', $start + 120));
        // Loading the evo5 game again keeps it covered, though the other system moved on.
        $again = $state->loaded('evo5', $start + 180, true);
        self::assertTrue($again->covers('evo5', $start + 180));
        self::assertFalse($again->loaded('evo5', $start + 900, false)->isActive($start + 900));
    }

    #[Test]
    public function what_was_covered_before_the_switch_was_set_again_stays_covered(): void {
        $start = self::time('2026-03-10 18:00');
        $open = HidingState::start(HidingMode::OPEN, 0, self::at('2026-03-10 18:00'))->loaded('evo5', $start + 60, false);
        $again = HidingState::start(HidingMode::GAMES, 1, self::at('2026-03-10 18:10'))
            ->after($open, ['evo5' => $start + 60])
            ->loaded('evo5', $start + 700, false);

        foreach ([$start - 1200, $start + 60, $start + 300, $start + 700] as $hidden) {
            self::assertTrue($again->covers('evo5', $hidden), (string) ($hidden - $start));
        }
        // The new setting rules what is loaded from now on.
        self::assertFalse($again->loaded('evo5', $start + 1500, false)->covers('evo5', $start + 1500));

        // And once more after five, when the first one is long over.
        $morning = HidingState::start(HidingMode::OPEN, 0, self::at('2026-03-11 09:00'))->after($again, []);
        self::assertTrue($morning->covers('evo5', $start + 60));
        self::assertEquals($morning, HidingState::fromArray($morning->toArray()));
    }

    #[Test]
    public function the_game_on_a_console_when_the_switch_is_set_is_not_counted_when_loaded_again(): void {
        $start = self::time('2026-03-10 18:00');
        $state = HidingState::start(HidingMode::GAMES, 1, self::at('2026-03-10 18:00'))
            ->after(null, ['evo5' => $start - 100])
            ->loaded('evo5', $start + 50, true);

        self::assertSame(1, $state->remaining);
        $next = $state->loaded('evo5', $start + 600, false);
        self::assertSame(0, $next->remaining);
        self::assertTrue($next->covers('evo5', $start + 600));
    }

    #[Test]
    public function a_console_idle_since_before_the_switch_does_not_hold_the_count_open(): void {
        $start = self::time('2026-03-10 18:00');
        $state = HidingState::start(HidingMode::GAMES, 1, self::at('2026-03-10 18:00'))
            ->after(null, ['evo5' => $start - 600, 'evo6' => $start - 86_000])
            ->loaded('evo5', $start + 60, false)
            ->loaded('evo5', $start + 900, false);

        self::assertFalse($state->isActive($start + 900));
        self::assertFalse($state->covers('evo6', $start + 1200));
    }

    #[Test]
    public function the_console_game_loaded_again_after_the_count_ran_out_stays_covered(): void {
        $start = self::time('2026-03-10 18:00');
        $state = HidingState::start(HidingMode::GAMES, 1, self::at('2026-03-10 18:00'))
            ->after(null, ['evo5' => $start - 100])
            ->loaded('evo5', $start + 50, true)
            ->loaded('evo6', $start + 300, false)
            ->loaded('evo5', $start + 600, true);

        self::assertTrue($state->covers('evo5', $start + 600));
    }

    #[Test]
    public function a_load_made_before_the_switch_and_told_after_it_is_not_counted(): void {
        $start = self::time('2026-03-10 18:00');
        $state = HidingState::start(HidingMode::GAMES, 1, self::at('2026-03-10 18:00'))->loaded('evo5', $start - 5, false);

        self::assertSame(1, $state->remaining);
    }

    #[Test]
    public function a_covered_game_loaded_again_after_the_end_stays_covered(): void {
        $start = self::time('2026-03-10 18:00');
        $state = HidingState::start(HidingMode::MINUTES, 1, self::at('2026-03-10 18:00'))
            ->loaded('evo5', $start + 30, false)
            ->loaded('evo5', $start + 120, true);

        self::assertTrue($state->covers('evo5', $start + 120));
        self::assertTrue($state->loaded('evo5', $start + 200, true)->covers('evo5', $start + 200));
        self::assertFalse($state->loaded('evo5', $start + 900, false)->covers('evo5', $start + 900));
    }

    #[Test]
    public function it_is_the_same_after_being_stored(): void {
        $start = self::time('2026-03-10 18:00');
        $state = HidingState::start(HidingMode::GAMES, 3, self::at('2026-03-10 18:00'))
            ->loaded('evo6', $start + 60, false);

        self::assertEquals($state, HidingState::fromArray($state->toArray()));
        self::assertNull(HidingState::fromArray(['mode' => 'unknown']));
        self::assertNull(HidingState::fromArray(null));
    }

    private static function at(string $time): DateTimeImmutable {
        return new DateTimeImmutable($time, new DateTimeZone('Europe/Prague'));
    }

    private static function time(string $time): int {
        return self::at($time)->getTimestamp();
    }
}
