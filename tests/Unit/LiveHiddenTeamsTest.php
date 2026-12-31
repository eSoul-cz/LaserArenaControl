<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Agent\Live\LiveEvent;
use App\Agent\Live\LiveEventIntake;
use App\Agent\Live\LiveGames;
use App\Agent\Live\LiveGameView;
use App\Agent\Live\LiveRules;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Tests\Support\Agent\FixedLiveRules;
use Tests\Support\Agent\FixedLiveSystemDirectory;
use Tests\Support\Agent\InMemoryLiveStateStore;
use Tests\Support\Golden\GoldenFixtures;
use Tests\Support\InProcessLiveEventPublisher;

/**
 * The game "Barvičky", whose teams are secret and change during the game: the live screen shows no team colour and no
 * team total of it.
 */
final class LiveHiddenTeamsTest extends TestCase
{
    private static function file(): string {
        return (string) file_get_contents(GoldenFixtures::dir() . 'evo6-0602022-fs-0755-08-barvicky.game');
    }

    /**
     * @param array<int, int> $teams Team by vest, as the console's ranking says at the moment
     */
    private function view(?LiveRules $rules, array $teams, string $mode = '08-BARVICKY'): LiveGameView {
        $store = new InMemoryLiveStateStore();
        $clock = new MockClock('2026-12-22 19:00:00', 'Europe/Prague');
        $intake = new LiveEventIntake($store, new InProcessLiveEventPublisher(), $clock, new LockFactory(new InMemoryStore()), new FixedLiveRules($rules));
        $players = [];
        foreach ($teams as $vest => $team) {
            $players[] = ['vest' => $vest, 'name' => 'P' . $vest, 'team' => $team, 'position' => $vest];
        }
        $intake->accept(1, 'run', [
            new LiveEvent(1, 'phase', ['phase' => 'playing'], null, 1, '0755.game'),
            new LiveEvent(2, 'ranking', ['ranking' => ['mode' => $mode, 'players' => $players, 'teams' => [['team' => 0, 'name' => 'Red team'], ['team' => 1, 'name' => 'Green team']]]], null, 1, '0755.game'),
            new LiveEvent(3, 'lives', ['at' => '2026-12-22T19:00:01+01:00', 'team' => 1, 'taken' => 1], null, 1, '0755.game', '2026-12-22T19:00:00'),
        ]);
        $view = new LiveGames($store, new FixedLiveSystemDirectory([1 => 'evo6']), $clock)->forSystem(1, 'evo6');
        self::assertNotNull($view);
        return $view;
    }

    #[Test]
    public function no_team_of_a_player_and_no_team_total_is_shown(): void {
        $rules = LiveRules::fromContents(self::file());
        self::assertTrue($rules?->teamsHidden);

        // Colours have changed since the start: the console's ranking disagrees with the file, which stays the game's.
        $view = $this->view($rules, [1 => 1, 2 => 0]);

        self::assertTrue($view->teamsHidden);
        self::assertSame([], $view->teams);
        self::assertSame([null], array_values(array_unique(array_column($view->players, 'team'))));
        self::assertSame([], $view->lives);
        self::assertSame(LiveRules::UNSUPPORTED_STYLE, $view->unscored);
    }

    #[Test]
    public function the_name_of_the_mode_alone_hides_them_while_the_rules_are_unknown(): void {
        $view = $this->view(null, [1 => 0, 2 => 1], '3-TEAM-Barvičky');

        self::assertTrue($view->teamsHidden);
        self::assertSame([], $view->teams);
    }

    #[Test]
    public function an_ordinary_game_keeps_its_teams(): void {
        $view = $this->view(null, [1 => 0, 2 => 1], '01-T-DM-BM');

        self::assertFalse($view->teamsHidden);
        self::assertCount(2, $view->teams);
        self::assertCount(1, $view->lives);
    }
}
