<?php

declare(strict_types=1);

namespace App\Gate\Hiding;

use App\Core\Info;
use App\Game\Application\UnifiedGamesSwitch;
use App\Game\Application\View\GameView;
use App\GameModels\Factory\GameFactory;
use App\GameModels\Game\Game;
use App\Gate\Gate;
use App\Gate\GateGames;
use App\Gate\Models\GateScreenModel;
use App\Gate\Settings\ResultsSettings;
use App\Groups\Application\GroupAnnouncement;
use App\Models\SystemType;
use App\Services\EventService;
use Closure;
use Lsr\Core\Config;
use Lsr\Core\Constants;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;
use Throwable;

/**
 * The gate's switch to hide results, one for the arena. Its state ({@see HidingState}) is kept with the gate's other
 * settings ({@see Info}), so it holds over restarts and across workers; every change is made under a lock.
 */
final readonly class ResultsHiding
{
    public const string INFO_KEY = 'gate-results-hiding';
    /** The code of the game whose results were announced by hand. */
    private const string ANNOUNCED_KEY = 'gate-results-announced';

    public function __construct(
        private Gate               $gate,
        private GateGames          $games,
        private UnifiedGamesSwitch $unified,
        private EventService       $events,
        private LockFactory        $locks,
        private ClockInterface     $clock,
        private Config             $config,
        private LoggerInterface    $logger,
        private GroupAnnouncement  $announcement,
    ) {
    }

    /**
     * Whether the gate keeps the results of the game hidden. Asked for by hand, they are hidden while the switch is on.
     *
     * @phpstan-ignore missingType.generics
     */
    public function hides(Game|GameView $game): bool {
        $state = $this->state();
        if ($state === null) {
            return false;
        }
        if ($game->getMeta()[Gate::MANUAL_RESULTS_GAME_META] ?? false) {
            return $state->isActive($this->now());
        }
        return $state->covers(self::system($game), self::loadTime($game));
    }

    public function status(): HidingStatus {
        $state = $this->state();
        $now = $this->now();
        if ($state === null) {
            return HidingStatus::off($now);
        }
        if ($state->isActive($now)) {
            return HidingStatus::on($state, $now);
        }
        // Ended by itself, with a game it covered still on the gate.
        $game = $this->currentGame();
        return $game !== null && $state->covers(self::system($game), self::loadTime($game))
            ? HidingStatus::lingering($state, $now)
            : HidingStatus::off($now);
    }

    /**
     * Switch on, or set again.
     *
     * @param int $value Games or minutes, ignored for {@see HidingMode::OPEN}
     */
    public function hide(HidingMode $mode, int $value = 0): HidingStatus {
        $state = $this->locked(function (?HidingState $old) use ($mode, $value): HidingState {
            $now = $this->clock->now();
            $today = HidingState::nextEnd($now)->modify('-1 day')->getTimestamp();
            $onConsole = [];
            foreach (GameFactory::getSupportedSystems() as $system) {
                $game = $this->games->fromState($this->games->read($system . '-game-loaded'));
                // A console keeps its last load for good: one of an earlier day is nobody's game any more.
                if ($game !== null && self::loadTime($game) >= $today) {
                    $onConsole[$system] = self::loadTime($game);
                }
            }
            return HidingState::start($mode, $value, $now)->after($old, $onConsole);
        });
        // An announced group ranking would stay on the gate while the switch says the results are hidden
        $this->announcement->clear();
        $this->changed();
        return $state === null ? HidingStatus::off($this->now()) : HidingStatus::on($state, $this->now());
    }

    /** Switch off: nothing but the flag of a game itself is hidden any more. */
    public function show(): void {
        $this->locked(static fn (): null => null);
        $this->changed();
    }

    /**
     * Show the last finished game's results on the gate and switch off.
     *
     * @return bool False when no game was finished yet; the switch then stays as it was
     * @throws Throwable
     */
    public function announce(): bool {
        $game = $this->lastFinished([]);
        if ($game === null) {
            return false;
        }
        $this->locked(static fn (): null => null);
        Info::set(self::ANNOUNCED_KEY, $game->code);
        $this->gate->showResults($game);
        $this->changed();
        return true;
    }

    /** Whether the game's results were announced: its own wish to stay hidden, from when it was loaded, is over. */
    public function announced(string $code): bool {
        return Info::fresh(self::ANNOUNCED_KEY) === $code;
    }

    /**
     * The games are to be hidden again: one of them announced before is so no longer.
     *
     * @param list<string> $codes
     */
    public function forgetAnnounced(array $codes): void {
        if (in_array(Info::fresh(self::ANNOUNCED_KEY), $codes, true)) {
            Info::set(self::ANNOUNCED_KEY, null);
        }
    }

    /**
     * A game is loaded into the console of a system. A failure here never stops the load.
     *
     * @param array<string,mixed> $meta The meta data of the load file
     */
    public function gameLoaded(SystemType $system, array $meta): void {
        try {
            if ($this->state() === null) {
                return;
            }
            $changed = false;
            $this->locked(function (?HidingState $state) use ($system, $meta, &$changed): ?HidingState {
                if ($state === null) {
                    return null;
                }
                $loaded = is_numeric($meta['loadTime'] ?? null) ? (int) $meta['loadTime'] : $this->now();
                $previous = $state->lastLoad($system->value);
                $next = $state->loaded(
                    $system->value,
                    $loaded,
                    $previous !== null && ! $this->playedSince($system->value, $previous),
                );
                $changed = $next !== $state;
                return $next;
            });
            if ($changed) {
                $this->changed();
            }
        } catch (Throwable $e) {
            $this->logger->error('The hiding of results did not take the load into account.', ['exception' => $e]);
        }
    }

    private function state(): ?HidingState {
        return HidingState::fromArray(Info::fresh(self::INFO_KEY));
    }

    /**
     * @param Closure(?HidingState):?HidingState $change
     */
    private function locked(Closure $change): ?HidingState {
        $lock = $this->locks->createLock(self::INFO_KEY, 30.0);
        $lock->acquire(true);
        try {
            $old = $this->state();
            $new = $change($old);
            if ($new !== $old) {
                Info::set(self::INFO_KEY, $new?->toArray());
            }
            return $new;
        } finally {
            $lock->release();
        }
    }

    private function changed(): void {
        $this->events->trigger('gate-reload', ['type' => 'results-hiding', 'time' => $this->now()]);
    }

    private function now(): int {
        return $this->clock->now()->getTimestamp();
    }

    /**
     * The game a gate may be showing: finished no longer ago than its longest results screen lasts, else loaded or
     * played since the last 5:00. Results asked for by hand are not it.
     *
     * @phpstan-ignore missingType.generics
     */
    public function currentGame(): Game|GameView|null {
        $game = $this->gate->getActiveGame();
        if ($game === null || ($game->getMeta()[Gate::MANUAL_RESULTS_GAME_META] ?? false)) {
            return null;
        }
        $now = $this->clock->now();
        if ($game->isFinished()) {
            return $now->getTimestamp() - $game->end->getTimestamp() <= $this->resultsTime() ? $game : null;
        }
        // A game still running over five was loaded before it.
        return $game->isStarted() || self::loadTime($game) >= HidingState::nextEnd($now)->modify('-1 day')->getTimestamp()
            ? $game
            : null;
    }

    /** The longest any gate shows the results of a game. */
    private function resultsTime(): int {
        $time = (int) ($this->config->getConfig('ENV')['GAME_RESULTS_TIME'] ?? Constants::GAME_RESULTS_TIME);
        foreach (GateScreenModel::getAll() as $screen) {
            $settings = $screen->getSettings();
            if ($settings instanceof ResultsSettings) {
                $time = max($time, $settings->time);
            }
        }
        return $time;
    }

    /** Whether a game of the system was played from a load made at the time or later. */
    private function playedSince(string $system, int $time): bool {
        $started = $this->games->fromState($this->games->read($system . '-game-started'));
        foreach ([$started, $this->lastFinished([$system])] as $game) {
            if ($game !== null && self::loadTime($game) >= $time) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param list<string> $systems Empty for any
     *
     * @phpstan-ignore missingType.generics
     */
    private function lastFinished(array $systems): Game|GameView|null {
        return $this->unified->enabled
            ? $this->games->lastFinished($systems)
            : GameFactory::getLastGame($systems[0] ?? 'all');
    }

    /** @phpstan-ignore missingType.generics */
    private static function system(Game|GameView $game): string {
        return $game instanceof GameView ? $game->system->value : $game::SYSTEM;
    }

    /**
     * When the game was loaded; a game the console got without LAC has only its own times.
     *
     * @phpstan-ignore missingType.generics
     */
    public static function loadTime(Game|GameView $game): int {
        $loaded = $game->getMeta()['loadTime'] ?? null;
        return is_numeric($loaded)
            ? (int) $loaded
            : ($game->start ?? $game->fileTime ?? $game->end)?->getTimestamp() ?? 0;
    }
}
