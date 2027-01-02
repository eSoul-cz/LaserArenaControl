<?php

declare(strict_types=1);

namespace App\Agent\Live;

use App\Agent\Timeline\FeedGap;
use App\Agent\Timeline\GameTimelines;
use App\Services\EventService;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Exception;
use Psr\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;
use Throwable;

/**
 * Takes the `liveEvent` messages of an agent (LAC-90, AG-30): drops repeats, counts the events that never arrived, keeps
 * the state of each game and the last events of it, and tells the {@see LiveEventPublisher}.
 *
 * `seq` numbers the events of one run of the agent from 1. The agent resends a batch when LAC's answer got lost, so an
 * event at or below the last `seq` is a repeat and is ignored; a jump is a gap, counted as lost events. The first
 * event LAC sees of a run is never a gap: LAC may simply have started listening in the middle of it.
 *
 * A resend can arrive while the first request is still running on another worker, so the whole read, decide and
 * write of one system runs under a lock, and the state, the game states and the event lists are written in one
 * transaction ({@see LiveStateStore::commit()}): a repeat either sees all of a batch or none of it.
 *
 * A game heard only from its middle is completed from what LAC has: an agent that joined it late learns no result file, so
 * the running one is found in the results folder, and what was kept of the game ({@see LiveHistory}) is counted again
 * after the live state was lost or the agent restarted. Such counts stay marked incomplete. Events of such a game are
 * kept with the file found, so that a further restart finds them.
 *
 * It holds no state of its own, so it is safe in a long-running worker.
 */
readonly class LiveEventIntake
{
    /** An event that arrives later than this after the agent saw it is a replay of the agent's buffer. */
    public const int REPLAY_AFTER_SECONDS = 10;
    /** The lock is released by then even when the worker dies holding it. */
    public const float LOCK_TTL_SECONDS = 15.0;
    /** A result file that gave no rules this many times in a row is not read again until it changes. */
    public const int MAX_FAILED_READS = 10;
    /** The start in a result file and the one the feed reports of the same game are at most this far apart. */
    public const int SAME_GAME_START_SECONDS = 300;
    /** The results folder is searched for the running game again only this long after a search that found none. */
    public const int SEARCH_AGAIN_SECONDS = 10;

    public function __construct(
        private LiveStateStore     $store,
        private LiveEventPublisher $publisher,
        private ClockInterface     $clock,
        private LockFactory        $locks,
        private ?LiveRulesSource   $rules = null,
        private ?LiveHiddenEnd     $hiddenEnd = null,
        private ?EventService      $events = null,
        private ?LiveSystemDirectory $systems = null,
        private ?GameTimelines       $timelines = null,
        private ?LiveHistory         $history = null,
    ) {
    }

    /**
     * @param array<string, mixed> $message A `liveEvent` message
     * @return bool Whether it was a valid, new event
     */
    public function acceptMessage(int $systemId, string $run, array $message): bool {
        $event = LiveEvent::fromMessage($message);
        return $event !== null && $this->accept($systemId, $run, [$event]) === 1;
    }

    /**
     * @param list<LiveEvent> $events In the order the agent sent them
     * @param int $clockOffset How many seconds the console PC's clock is behind LAC's: the events' times are by it
     * @return int How many of them were new
     */
    public function accept(int $systemId, string $run, array $events, int $clockOffset = 0): int {
        if ($events === []) {
            return 0;
        }

        // Read before the lock and before anything is stored: a slow share must not outlive the lock, and a failure here
        // leaves the batch to be sent again instead of half done.
        $minutes = $this->hiddenEnd?->minutes() ?? 0;
        $files = $this->readRules($systemId, $run, $events);
        $running = $this->findRunning($systemId, $run, $events);

        $lock = $this->locks->createLock('live-intake-' . $systemId, self::LOCK_TTL_SECONDS);
        $lock->acquire(true);
        try {
            [$updates, $started, $late] = $this->apply($systemId, $run, $events, $files, $minutes, $running, $clockOffset);
        } finally {
            $lock->release();
        }

        // A gate showing other results has nothing else to tell it that the next game is being played.
        if ($started) {
            $this->events?->trigger('gate-reload', ['type' => 'live-playing', 'time' => $this->clock->now()->getTimestamp()]);
        }

        foreach ($updates as $update) {
            try {
                $this->publisher->publish($update);
            } catch (Throwable) {
                // The screens are not worth losing the state for; they read the stored state as well.
            }
        }

        // After the screens were told: events of games whose results are already imported
        if ($late !== []) {
            $this->timelines?->extend($systemId, $run, $late);
        }

        return count($updates);
    }

    /**
     * The console can write a game's result file seconds after the start, and until the next event nothing would read it:
     * the agent's state, which comes with every heartbeat, does.
     *
     * @param string|null $file The game's result file as the state names it
     */
    public function refreshRules(int $systemId, string $run, ?string $file): void {
        if ($this->rules === null) {
            return;
        }
        $lock = $this->locks->createLock('live-intake-' . $systemId, self::LOCK_TTL_SECONDS);
        $lock->acquire(true);
        try {
            $system = $this->store->system($systemId);
            if ($system === null || $system->run !== $run || $system->currentGameSeq === null) {
                return;
            }
            $game = $this->store->game($systemId, $run, $system->currentGameSeq);
            if ($game === null || $game->rules !== null || $game->phase !== 'playing') {
                return;
            }
            $file = $game->game ?? $file;
            // Only the game's start tells its file from one of an older game with the same number.
            $start = $game->gameStart ?? $game->start;
            if ($file === null || $start === null) {
                return;
            }
            $version = $this->rules->version($systemId, $file);
            $rules = $version === null ? null : $this->rules->rulesFor($systemId, $file, $start);
            if ($rules !== null) {
                $this->store->commit($system, [$game->withRules($rules->toArray(), $version, $file)], []);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * The result file of a game has been imported, or gives no results (nobody shot): the screens stop waiting for the
     * results of that game. The file name
     * alone does not tell two systems of one type apart, so the game must also have started when the file says.
     */
    public function resultsImported(string $systemType, string $resultsFile, ?DateTimeInterface $start): void {
        $name = pathinfo($resultsFile, PATHINFO_FILENAME);
        foreach (array_keys($this->systems?->ofTypes([$systemType]) ?? []) as $systemId) {
            $lock = $this->locks->createLock('live-intake-' . $systemId, self::LOCK_TTL_SECONDS);
            $lock->acquire(true);
            try {
                $system = $this->store->system($systemId);
                $game = $system?->currentGameSeq === null ? null : $this->store->game($systemId, $system->run, $system->currentGameSeq);
                if ($game?->game === null || pathinfo($game->game, PATHINFO_FILENAME) !== $name) {
                    continue;
                }
                $began = LiveGameView::parse($game->gameStart ?? $game->start, $this->clock->now()->getTimezone());
                if (
                    $start !== null && $began !== null
                    && abs($start->getTimestamp() - $began->getTimestamp()) > self::SAME_GAME_START_SECONDS
                ) {
                    continue;
                }
                $this->store->commit($system, [$game->withResultsImported()], []);
            } finally {
                $lock->release();
            }
        }
    }

    /**
     * The rules of the games of the batch whose result file is new or has changed since it was last read.
     *
     * @param list<LiveEvent> $events
     * @return array<string, array{string, LiveRules|null}> Version and rules by file name
     */
    private function readRules(int $systemId, string $run, array $events): array {
        if ($this->rules === null) {
            return [];
        }
        $games = [];
        foreach ($events as $event) {
            if ($event->game !== null && $event->game !== '') {
                $time = $event->gameStart ?? (is_string($event->data['at'] ?? null) ? $event->data['at'] : $event->at);
                $games[$event->game] = [$event->gameSeq, $time];
            }
        }
        if ($games === []) {
            return [];
        }
        $system = $this->store->system($systemId);
        $files = [];
        foreach ($games as $game => [$gameSeq, $time]) {
            $version = $this->rules->version($systemId, $game);
            if ($version === null) {
                continue;
            }
            $gameSeq ??= $system?->currentGameSeq;
            $known = $system !== null && $system->run === $run && $gameSeq !== null
                ? $this->store->game($systemId, $run, $gameSeq)
                : null;
            // What is remembered of the file: its version once read, `version#failures` while it gives nothing (a read
            // may fail while the console writes it or the share hiccups).
            [$seen, $failures] = explode('#', ($known?->game === $game ? $known->rulesVersion : null) ?? '') + [1 => null];
            if ($seen === $version && ($failures === null || (int) $failures >= self::MAX_FAILED_READS)) {
                continue;
            }
            $rules = $this->rules->rulesFor($systemId, $game, $time);
            $files[$game] = [
                $rules !== null ? $version : $version . '#' . (($seen === $version ? (int) $failures : 0) + 1),
                $rules,
            ];
        }
        return $files;
    }

    /**
     * The file of a game the agent joined while it was running, searched for until it is found.
     *
     * @param list<LiveEvent> $events
     * @return array{gameSeq: int, version: string, found: array{file: string, start: string}|null, rules: LiveRules|null}|null
     *         Null when the batch brings no such game or it is not to be searched for now
     */
    private function findRunning(int $systemId, string $run, array $events): ?array {
        if ($this->rules === null) {
            return null;
        }
        $heard = null;
        foreach ($events as $event) {
            if ($event->event !== 'peers' && $event->partial && ($event->game ?? '') === '' && $event->gameSeq !== null) {
                $heard = $event;
            }
        }
        if ($heard === null || $heard->gameSeq === null) {
            return null;
        }
        $system = $this->store->system($systemId);
        $known = $system?->run === $run ? $this->store->game($systemId, $run, $heard->gameSeq) : null;
        if ($known?->game !== null || $known?->rules !== null) {
            return null;
        }
        // Remembered of the searches: `search#failures#time of the last`.
        [, $failures, $last] = explode('#', $known->rulesVersion ?? '') + [1 => 0, 2 => 0];
        $now = $this->clock->now()->getTimestamp();
        if ((int) $failures >= self::MAX_FAILED_READS || $now - (int) $last < self::SEARCH_AGAIN_SECONDS) {
            return null;
        }

        $time = is_string($heard->data['at'] ?? null) ? $heard->data['at'] : $heard->at;
        $at = LiveGameView::parse($time, $this->clock->now()->getTimezone());
        if ($at === null) {
            return null;
        }
        $found = $this->rules->runningGame($systemId, $at);
        $rules = $found === null ? null : $this->rules->rulesFor($systemId, $found['file'], $found['start']);
        return [
            'gameSeq' => $heard->gameSeq,
            'version' => $rules === null
                ? 'search#' . ((int) $failures + 1) . '#' . $now
                : (string) $this->rules->version($systemId, (string) $found['file']),
            'found'   => $rules === null ? null : $found,
            'rules'   => $rules,
        ];
    }

    /**
     * The state counted again from the kept events of the game, when they tell more than it holds: of this run before
     * `$next`, and of the runs before it. Events may be missing between them and `$next`, so the counts are marked
     * incomplete. A picture already kept for the hidden end stays: counted again it could hold what happened since.
     */
    private function recalled(LiveGameState $game, LiveEvent $next, string $now, int $minutes): LiveGameState {
        if ($this->history === null) {
            return $game;
        }
        $start = LiveGameView::parse($game->gameStart, $this->clock->now()->getTimezone());
        $earlier = $game->game === null || $start === null
            ? []
            : $this->history->ofOtherRuns($game->systemId, $game->run, $game->game, $start);
        $own = $this->history->ofGame($game->systemId, $game->run, $game->gameSeq, $next->seq);
        if ($earlier === [] && $own === []) {
            return $game;
        }

        $state = $game->uncounted();
        foreach ($earlier as $event) {
            $state = $this->replayed($state, $event, $now, $minutes);
        }
        $state = $state->renumbered();
        foreach ($own as $event) {
            $state = $this->replayed($state, $event, $now, $minutes);
        }
        $last = $own === [] ? $earlier[count($earlier) - 1] : $own[count($own) - 1];
        $state = $state->withMissed(is_string($last->data['at'] ?? null) ? $last->data['at'] : $last->at);
        return $game->frozen === null ? $state : $state->withFrozen($game->frozen);
    }

    /**
     * A kept event applied again, with the hidden end decided as at its own time: the picture from before it holds only
     * what happened before.
     */
    private function replayed(LiveGameState $state, LiveEvent $event, string $now, int $minutes): LiveGameState {
        $next = $state->apply($event, $now);
        $at = $minutes > 0
            ? LiveGameView::parse(is_string($event->data['at'] ?? null) ? $event->data['at'] : $event->at, $this->clock->now()->getTimezone())
            : null;
        return $at === null ? $next : $next->freezing($state, $at, $minutes);
    }

    /**
     * @param list<LiveEvent> $events
     * @param array<string, array{string, LiveRules|null}> $files
     * @param array{gameSeq: int, version: string, found: array{file: string, start: string}|null, rules: LiveRules|null}|null $search
     * @return array{list<LiveUpdate>, bool, list<int>} One update per new event, whether a game has just started to be
     *                                             played, and the games of the feed whose events were kept
     */
    private function apply(int $systemId, string $run, array $events, array $files, int $minutes, ?array $search, int $clockOffset): array {
        $consoleNow = LiveGameView::consoleNow($this->clock->now(), $clockOffset);
        $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
        $system = $this->store->system($systemId);
        if ($system === null || $system->run !== $run) {
            $system = new LiveSystemState($systemId, $run, runningUntil: $system?->runningUntil);
        }
        $runningUntil = $system->runningUntil;

        $lastSeq = $system->lastSeq;
        $lost = $system->lostEvents;
        $dropped = $system->dropped;
        $merged = $system->merged;
        $peers = null;
        $current = $system->currentGameSeq;
        /** @var array<int, LiveGameState> $games */
        $games = [];
        /** @var array<int, list<LiveEvent>> $ring */
        $ring = [];
        /** @var array<int, list<LiveEvent>> $gaps What the timelines are to know was not heard, by game of the feed */
        $gaps = [];
        /** @var list<LiveUpdate> $updates */
        $updates = [];
        $started = false;

        foreach ($events as $event) {
            if ($lastSeq > 0 && $event->seq <= $lastSeq) {
                continue; // a repeat
            }
            $gap = $lastSeq > 0 ? $event->seq - $lastSeq - 1 : 0;
            $lastSeq = $event->seq;
            $lost += $gap;
            // A gap the agent did not explain by replacing snapshots, or events it says it dropped: hits may be missing.
            $missed = $gap > max(0, ($event->merged ?? $merged) - $merged) || ($event->dropped ?? 0) > $dropped;
            $dropped = max($dropped, $event->dropped ?? 0);
            $merged = max($merged, $event->merged ?? 0);
            $replayed = $this->isReplay($event, $consoleNow);
            $missedOf = $event->gameSeq ?? $current;
            if ($missed && $missedOf !== null && $event->seq > 1) {
                $gaps[$missedOf][] = FeedGap::lostBefore($event, $missedOf);
            }

            if ($event->event === 'peers') {
                $list = $event->data['peers'] ?? [];
                $peers = is_array($list) ? array_slice(array_values($list), 0, 50) : [];
                // What was lost before it may have been hits of the running game. So may what the agent did not hear:
                // after a lost console bus it says `partial` with the peers, before the next hit.
                $running = $current === null ? null : $games[$current] ?? $this->store->game($systemId, $run, $current);
                if (($missed || ($event->partial && $event->gameSeq === $current)) && $running !== null) {
                    $games[$current] = $running->withMissed($event->at);
                }
                // Only the agent back on the bus knows nobody there yet; a list that changes in a partial game says nothing
                if ($event->partial && $list === [] && $event->gameSeq === $current && $current !== null) {
                    $gaps[$current][] = FeedGap::busBack($event, $current);
                }
                $updates[] = new LiveUpdate($systemId, $run, null, $event, $replayed);
                continue;
            }

            $gameSeq = $event->gameSeq ?? $current;
            if ($gameSeq === null) {
                // An event of a game LAC has not heard of yet cannot be placed; it still counts as seen.
                $updates[] = new LiveUpdate($systemId, $run, null, $event, $replayed);
                continue;
            }
            $game = $games[$gameSeq] ?? $this->store->game($systemId, $run, $gameSeq);
            $phaseBefore = $game?->phase;
            if ($game === null) {
                $game = new LiveGameState($systemId, $run, $gameSeq);
                // Heard from its middle and nothing stored: the state may be lost with the store.
                if ( ! LiveGameState::opens($event)) {
                    $game = $this->recalled($game, $event, $now, $minutes);
                }
            }
            if ($search !== null && $search['gameSeq'] === $gameSeq && $game->game === null) {
                $game = $search['found'] === null
                    ? $game->searched($search['version'])
                    : $this->recalled(
                        $game->found($search['found']['file'], $search['found']['start'])
                            ->withRules($search['rules']?->toArray(), $search['version']),
                        $event,
                        $now,
                        $minutes,
                    );
                $search = null;
            }
            // The file a running game was taken for (see findRunning()) was another: the console names it at the end. What
            // was counted for the other file's game is not of this one.
            if ($this->history !== null && $game->game !== null && $event->game !== null && $event->game !== $game->game) {
                $renamed = $game->renamed($event->game, $event->gameStart);
                if (isset($files[$event->game])) {
                    [$version, $rules] = $files[$event->game];
                    $renamed = $renamed->withRules($rules?->toArray(), $version);
                }
                $game = $this->recalled($renamed, $event, $now, $minutes);
            }
            // Joined while it was being played (the agent restarted): it ends when the game seen before was to end.
            if (
                $game->lastSeq === 0 && $game->plannedEnd === null && $runningUntil !== null
                && ! ($event->event === 'phase' && in_array($event->data['phase'] ?? null, ['setup', 'entry'], true))
                // The agent sent this time: one that says nothing must not fail the batch, again on every resend.
                && LiveGameView::parse($runningUntil, $consoleNow->getTimezone()) > $consoleNow
            ) {
                $game = $game->withPlannedEnd($runningUntil);
            }
            // Before the hits are applied, which tell teammates by the rules.
            if ($game->game === null && isset($files[$event->game ?? ''])) {
                [$version, $rules] = $files[$event->game ?? ''];
                $game = $game->withRules($rules?->toArray(), $version);
            }
            $applied = $game->apply($event, $now, $gap, $missed);
            $games[$gameSeq] = $minutes > 0 ? $applied->freezing($game, $consoleNow, $minutes) : $applied;
            if ($current === null || $gameSeq > $current) {
                $current = $gameSeq;
            }
            if ( ! $replayed && $gameSeq === $current && $phaseBefore !== 'playing' && $games[$gameSeq]->phase === 'playing') {
                $started = true;
            }
            if ($event->event !== 'ranking') {
                $found = $games[$gameSeq]->game;
                // An agent that joined late names no file: kept with the one found, a later run finds the event.
                $ring[$gameSeq][] = $event->game === null && $found !== null
                    ? $event->of($found, $games[$gameSeq]->gameStart)
                    : $event;
            }
            $updates[] = new LiveUpdate($systemId, $run, $gameSeq, $event, $replayed);
        }

        if ($updates === []) {
            return [[], false, []];
        }

        foreach ($games as $gameSeq => $game) {
            if (isset($files[$game->game ?? ''])) {
                [$version, $rules] = $files[$game->game ?? ''];
                $games[$gameSeq] = $game->withRules($rules?->toArray(), $version);
            }
        }
        $played = $current === null ? null : $games[$current] ?? null;
        if ($played !== null) {
            $runningUntil = match ($played->phase) {
                'over', 'results', 'idle', 'setup' => null,
                default => $played->plannedEnd ?? $runningUntil,
            };
        }

        // What the public is not to know of: the games in their hidden end now. An event of no game (the peers of the
        // bus) is one of the current game's: its number too would tell how much goes on.
        $secret = [];
        if ($minutes > 0) {
            $running = $current === null ? null : $games[$current] ?? $this->store->game($systemId, $run, $current);
            foreach ($updates as $index => $update) {
                $gameSeq = $update->gameSeq ?? $current;
                $game = $update->gameSeq === null ? $running : $games[$update->gameSeq] ?? null;
                if ($gameSeq !== null && $game !== null && LiveGameView::isSecret(LiveGameView::remaining($game, $consoleNow), $minutes)) {
                    $secret[$gameSeq] = $gameSeq;
                    $updates[$index] = new LiveUpdate($systemId, $run, $update->gameSeq, $update->event, $update->replayed, true);
                }
            }
        }

        // Kept before the batch is confirmed: a failure here has the agent send it again
        $kept = $ring;
        foreach ($gaps as $gameSeq => $notes) {
            $kept[$gameSeq] = [...($kept[$gameSeq] ?? []), ...$notes];
        }
        $late = $this->timelines?->keep($systemId, $run, $kept) ?? [];

        $this->store->commit(
            $system->with($lastSeq, $lost, $peers, $current, $now, $dropped, $merged, $runningUntil),
            array_values($games),
            $ring,
            array_values($secret),
        );

        return [$updates, $started, $late];
    }

    private function isReplay(LiveEvent $event, DateTimeImmutable $consoleNow): bool {
        if ($event->at === null) {
            return false;
        }
        try {
            $observed = new DateTimeImmutable($event->at);
        } catch (Exception) {
            return false;
        }
        return $consoleNow->getTimestamp() - $observed->getTimestamp() > self::REPLAY_AFTER_SECONDS;
    }
}
