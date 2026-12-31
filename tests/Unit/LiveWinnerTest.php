<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Agent\Live\LiveEvent;
use App\Agent\Live\LiveEventIntake;
use App\Agent\Live\LiveGames;
use App\Agent\Live\LiveGameView;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Tests\Support\Agent\FixedLiveRules;
use Tests\Support\Agent\FixedLiveSystemDirectory;
use Tests\Support\Agent\InMemoryLiveStateStore;
use Tests\Support\InProcessLiveEventPublisher;

/**
 * Modes whose winner the points do not decide say so, and a stray vest number changes nothing a screen shows.
 */
final class LiveWinnerTest extends TestCase
{
    private function view(string $mode, int $stray = 0): LiveGameView {
        $store = new InMemoryLiveStateStore();
        $clock = new MockClock('2026-12-22 19:00:00', 'Europe/Prague');
        $intake = new LiveEventIntake($store, new InProcessLiveEventPublisher(), $clock, new LockFactory(new InMemoryStore()), new FixedLiveRules(FixedLiveRules::teams()));
        $events = [new LiveEvent(1, 'ranking', ['ranking' => ['mode' => $mode]], null, 1, '0259.game')];
        foreach (range(2, 11) as $seq) {
            $events[] = new LiveEvent($seq, 'hit', ['t' => $seq, 'shooter' => 1, 'target' => 3], null, 1, '0259.game');
        }
        if ($stray > 0) {
            $events[] = new LiveEvent(12, 'hit', ['t' => 12, 'shooter' => 1, 'target' => $stray], null, 1, '0259.game');
        }
        $intake->accept(1, 'run', $events);
        $view = new LiveGames($store, new FixedLiveSystemDirectory([1 => 'evo6']), $clock)->forSystem(1, 'evo6');
        self::assertNotNull($view);
        return $view;
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function modes(): iterable {
        yield 'CSGO' => ['06-CSGO', 'csgo'];
        yield 'bases' => ['05-ZAKLADNY-MZ', 'bases'];
        yield 'bases by the name of the mode' => ['Základny', 'bases'];
        yield 'survival of teams' => ['04-T-SURVIVAL-BM', 'survival'];
        yield 'solo survival' => ['3-SOLO-SURVIVAL', 'survival'];
        yield 'deathmatch' => ['01-T-DM-BM', null];
    }

    #[Test]
    #[DataProvider('modes')]
    public function a_mode_the_points_do_not_decide_says_what_does(string $mode, ?string $winner): void {
        self::assertSame($winner, $this->view($mode)->winner);
    }

    #[Test]
    public function a_stray_vest_number_is_nobody_on_the_screen(): void {
        $view = $this->view('01-T-DM-BM', stray: 37);

        self::assertNull($view->unscored);
        self::assertSame([1, 2, 4, 3], array_column($view->players, 'vest'));
        self::assertSame(1000, $view->players[0]['score']);
        self::assertSame(10, $view->players[0]['hits']);
        self::assertSame([2, 2], array_column($view->teams, 'players'));
    }
}
