<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Agent\Live\LiveEvent;
use App\Agent\Live\LiveEventIntake;
use App\Agent\Live\LiveGames;
use App\Agent\Live\LiveGameView;
use App\Agent\Live\ResultFileLiveRules;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Tests\Support\Agent\FixedLiveHiddenEnd;
use Tests\Support\Agent\FixedLiveRules;
use Tests\Support\Agent\FixedLiveSystemDirectory;
use Tests\Support\Agent\InMemoryLiveHistory;
use Tests\Support\Agent\InMemoryLiveStateStore;
use Tests\Support\Golden\GoldenFixtures;
use Tests\Support\InProcessLiveEventPublisher;

/**
 * A game the agent did not hear from its start: the program was started late or again, or the live state was lost.
 */
final class LiveLateStartTest extends TestCase
{
    private InMemoryLiveStateStore $store;
    private InMemoryLiveHistory $history;
    private FixedLiveRules $rules;
    private MockClock $clock;
    private LiveEventIntake $intake;
    private string $dir;

    protected function setUp(): void {
        $this->store = new InMemoryLiveStateStore();
        $this->history = new InMemoryLiveHistory();
        $this->rules = new FixedLiveRules(FixedLiveRules::teams(minutes: 15));
        $this->clock = new MockClock('2026-12-22 19:05:00', 'Europe/Prague');
        $this->intake = $this->intake();
        $this->dir = sys_get_temp_dir() . '/live-late-' . bin2hex(random_bytes(4)) . '/';
        mkdir($this->dir);
    }

    protected function tearDown(): void {
        array_map(unlink(...), glob($this->dir . '*') ?: []);
        rmdir($this->dir);
    }

    private function intake(?int $hiddenMinutes = null): LiveEventIntake {
        return new LiveEventIntake(
            $this->store,
            new InProcessLiveEventPublisher(),
            $this->clock,
            new LockFactory(new InMemoryStore()),
            $this->rules,
            $hiddenMinutes === null ? null : new FixedLiveHiddenEnd($hiddenMinutes),
            history: $this->history,
        );
    }

    private static function hit(int $seq, int $shooter, int $target, ?string $game = null, bool $partial = false, string $at = '2026-12-22T19:04:00', ?string $start = null): LiveEvent {
        return new LiveEvent($seq, 'hit', ['at' => $at, 't' => 60, 'shooter' => $shooter, 'target' => $target, 'targetTeam' => 0], null, 1, $game, $start, $partial);
    }

    private static function joined(int $seq): LiveEvent {
        return new LiveEvent($seq, 'phase', ['at' => '2026-12-22T19:04:00', 'phase' => 'playing', 'reason' => 'joined-mid-game'], null, 1, partial: true);
    }

    private function view(): LiveGameView {
        $view = new LiveGames($this->store, new FixedLiveSystemDirectory([1 => 'evo6']), $this->clock)->forSystem(1, 'evo6');
        self::assertNotNull($view);
        return $view;
    }

    /**
     * @return array<int, int> Hits by vest
     */
    private function hits(): array {
        $hits = array_column($this->view()->players, 'hits', 'vest');
        ksort($hits);
        return $hits;
    }

    #[Test]
    public function a_game_joined_in_the_middle_gets_the_scores_of_its_file(): void {
        $this->rules->running = ['file' => '0259.game', 'start' => '2026-12-22T19:00:00'];

        $this->intake->accept(1, 'late', [self::joined(1), self::hit(2, 1, 3, partial: true)]);
        $this->intake->accept(1, 'late', [self::hit(3, 1, 4, partial: true)]);

        $view = $this->view();
        self::assertNull($view->unscored);
        self::assertSame('0259.game', $view->game);
        self::assertSame(200, $view->players[0]['score']);
        self::assertSame('19:04', $view->incompleteSince);
        self::assertSame(600, $view->remainingSeconds);
        self::assertSame(1, $this->rules->searches);
    }

    #[Test]
    public function after_a_restart_of_the_agent_the_kept_events_of_the_game_are_counted_again(): void {
        $this->history->keep(
            'first',
            new LiveEvent(4, 'phase', ['at' => '2026-12-22T19:00:00', 'phase' => 'playing', 'plannedEnd' => '2026-12-22T19:15:00'], null, 1, '0259.game', '2026-12-22T19:00:00'),
            self::hit(5, 1, 3, '0259.game', at: '2026-12-22T19:02:00', start: '2026-12-22T19:00:00'),
            self::hit(6, 1, 3, '0259.game', at: '2026-12-22T19:03:00', start: '2026-12-22T19:00:00'),
        );
        $this->rules->running = ['file' => '0259.game', 'start' => '2026-12-22T19:00:00'];

        $this->intake->accept(1, 'second', [self::joined(1), self::hit(2, 2, 4, partial: true)]);

        self::assertSame([1 => 2, 2 => 1, 3 => 0, 4 => 0], $this->hits());
        self::assertSame('19:03', $this->view()->incompleteSince);
        self::assertTrue($this->view()->partial);
        // The counts are of this run: nothing of the older run's numbering is left to hide its events behind.
        self::assertSame(2, $this->store->game(1, 'second', 1)?->lastSeq);
    }

    #[Test]
    public function after_the_live_state_is_lost_the_counts_are_rebuilt_and_marked_incomplete(): void {
        $this->history->keep(
            'run',
            new LiveEvent(1, 'phase', ['at' => '2026-12-22T19:00:00', 'phase' => 'playing', 'plannedEnd' => '2026-12-22T19:15:00'], null, 1, '0259.game', '2026-12-22T19:00:00'),
            self::hit(2, 1, 3, '0259.game', at: '2026-12-22T19:02:00'),
        );

        $this->intake->accept(1, 'run', [self::hit(3, 1, 4, '0259.game', at: '2026-12-22T19:04:00')]);

        self::assertSame([1 => 2, 2 => 0, 3 => 0, 4 => 0], $this->hits());
        self::assertSame('playing', $this->view()->phase);
        self::assertSame('19:02', $this->view()->incompleteSince);
        self::assertSame(0, $this->rules->searches);
    }

    #[Test]
    public function the_file_the_console_names_at_the_end_replaces_the_one_the_game_was_taken_for(): void {
        $this->rules->running = ['file' => '0258.game', 'start' => '2026-12-22T19:00:00'];
        $this->intake->accept(1, 'late', [self::joined(1), self::hit(2, 1, 3, partial: true)]);

        $this->rules->rules = FixedLiveRules::teams(solo: true);
        $this->intake->accept(1, 'late', [new LiveEvent(3, 'phase', ['phase' => 'over'], null, 1, '0259.game', partial: true)]);

        $game = $this->store->game(1, 'late', 1);
        self::assertSame('0259.game', $game?->game);
        self::assertTrue($game->rules['solo'] ?? null);
    }

    #[Test]
    public function a_search_that_finds_nothing_is_tried_again_only_after_a_while(): void {
        $this->intake->accept(1, 'late', [self::joined(1)]);
        $this->intake->accept(1, 'late', [self::hit(2, 1, 3, partial: true)]);
        self::assertSame(1, $this->rules->searches);

        $this->clock->modify('+11 seconds');
        $this->rules->running = ['file' => '0259.game', 'start' => '2026-12-22T19:00:00'];
        $this->intake->accept(1, 'late', [self::hit(3, 1, 3, partial: true)]);

        self::assertSame(2, $this->rules->searches);
        self::assertSame(200, $this->view()->players[0]['score']);
    }

    #[Test]
    public function the_picture_before_the_hidden_end_is_counted_again_from_before_it_only(): void {
        $this->history->keep(
            'run',
            new LiveEvent(1, 'phase', ['at' => '2026-12-22T19:00:00', 'phase' => 'playing', 'plannedEnd' => '2026-12-22T19:15:00'], null, 1, '0259.game', '2026-12-22T19:00:00'),
            self::hit(2, 1, 3, '0259.game', at: '2026-12-22T19:13:00'),
            self::hit(3, 1, 3, '0259.game', at: '2026-12-22T19:14:20'),
        );
        $this->clock->modify('2026-12-22 19:14:40');

        $this->intake(1)->accept(1, 'run', [self::hit(4, 1, 3, '0259.game', at: '2026-12-22T19:14:30')]);

        $game = $this->store->game(1, 'run', 1);
        self::assertSame(3, $game?->hits);
        self::assertSame(1, $game->frozen['hits'] ?? null);
    }

    #[Test]
    public function another_name_at_the_end_drops_what_was_counted_for_the_file_the_game_was_taken_for(): void {
        $this->history->keep('first', self::hit(1, 1, 3, '0258.game', start: '2026-12-22T19:00:00'), self::hit(2, 1, 3, '0258.game', start: '2026-12-22T19:00:00'));
        $this->history->keep('late', self::joined(1), self::hit(2, 2, 4));
        $this->rules->running = ['file' => '0258.game', 'start' => '2026-12-22T19:00:00'];
        $this->intake->accept(1, 'late', [self::joined(1), self::hit(2, 2, 4, partial: true)]);
        self::assertSame(3, $this->store->game(1, 'late', 1)?->hits);

        $this->intake->accept(1, 'late', [new LiveEvent(3, 'phase', ['at' => '2026-12-22T19:15:00', 'phase' => 'over'], null, 1, '0259.game', '2026-12-22T19:01:00', true)]);

        $game = $this->store->game(1, 'late', 1);
        self::assertSame(['0259.game', 1, '2026-12-22T19:01:00'], [$game->game, $game->hits, $game->gameStart]);
    }

    #[Test]
    public function what_a_restarted_agent_hears_is_kept_with_the_file_found_for_it(): void {
        $this->rules->running = ['file' => '0259.game', 'start' => '2026-12-22T19:00:00'];

        $this->intake->accept(1, 'second', [self::joined(1), self::hit(2, 2, 4, partial: true)]);

        // The agent names no file: a third run finds the second one's hits by the file LAC found.
        $kept = $this->store->events(1, 'second', 1);
        self::assertSame(['0259.game', '0259.game'], array_column($kept, 'game'));
        self::assertSame(['2026-12-22T19:00:00', '2026-12-22T19:00:00'], array_column($kept, 'gameStart'));
    }

    /**
     * A result file of a game as the console has it: its planned end stands in it from the start, the time of the
     * download only once the game is over and the packs were read.
     */
    private function write(string $name, string $started, string $downloaded = '20000101000000'): void {
        $contents = (string) file_get_contents(GoldenFixtures::dir() . 'evo6-0602022-0064-06-csgo.game');
        $contents = (string) preg_replace('/^GAME\{.*\}#/m', 'GAME{1,,' . $started . ',' . $downloaded . ',0}#', $contents);
        $planned = $started === '20000101000000' ? $started : substr($started, 0, 10) . '5900';
        $contents = (string) preg_replace('/^TIMING\{.*\}#/m', 'TIMING{20, 15, 10, ' . $started . ',' . $planned . ',' . $planned . '}#', $contents);
        file_put_contents($this->dir . $name, $contents);
        touch($this->dir . $name, new DateTimeImmutable('2026-12-22 19:00:00 Europe/Prague')->getTimestamp());
    }

    #[Test]
    public function the_running_game_is_the_newest_started_and_unfinished_file_whose_time_fits(): void {
        $timezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Prague');
        try {
            $this->write('0001.game', '20261222184000', '20261222185500'); // finished
            $this->write('0002.game', '20261222183000'); // abandoned long ago
            $this->write('0003.game', '20261222185800'); // abandoned just before
            $this->write('0004.game', '20261222190000'); // running
            $this->write('0005.game', '20000101000000'); // armed, not started
            $this->write('0000.game', '20261222190300'); // what LAC prepares for the console
            $source = new ResultFileLiveRules(new FixedLiveSystemDirectory([1 => 'evo6'], [1 => $this->dir]));

            self::assertSame(
                ['file' => '0004.game', 'start' => '2026-12-22T19:00:00'],
                $source->runningGame(1, new DateTimeImmutable('2026-12-22 19:04:00')),
            );
            // The next day nothing of them is running.
            self::assertNull($source->runningGame(1, new DateTimeImmutable('2026-12-23 19:04:00')));
        } finally {
            date_default_timezone_set($timezone);
        }
    }
}
