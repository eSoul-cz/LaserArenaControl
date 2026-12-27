<?php

declare(strict_types=1);

namespace App\Gate\Hiding;

use DateTimeImmutable;
use Error;

/**
 * The gate's switch to hide results: since when, for how long and which games it covers. Times are unix timestamps, and
 * a game is told by the time it was loaded.
 *
 * The switch ends by itself at the end of its minutes, at 5:00 and after its games, whatever group plays. A game
 * loaded while it was on stays covered then: only the staff (show, announce) remove the state and uncover it.
 */
final readonly class HidingState
{
    /** The hiding never outlives this hour of the arena's night. */
    public const int END_HOUR = 5;
    public const int MAX_GAMES = 50;
    public const int MAX_MINUTES = 1440;

    /**
     * @param int                $until      The end of the minutes, at the latest the next 5:00
     * @param int                $games      The games the staff chose ({@see HidingMode::GAMES})
     * @param int                $minutes    The minutes the staff chose ({@see HidingMode::MINUTES})
     * @param int                $remaining  Games still to be loaded and counted
     * @param list<int>          $kept       Load times of covered games loaded again after the switch ended
     * @param array<string,int>  $loads      System => load time of its last covered load
     * @param array<string,int>  $closed     System => load time of its first game after the counted ones
     * @param int|null           $exhaustedAt Load time of the last game counted
     * @param self|null          $before     The switch as it was set before: what it hid stays hidden
     * @param array<string,int>  $onConsole  System => load time of a game loaded before the switch, still on its console:
     *                                       loaded again it is the same game, and the count waits for nothing of it
     */
    public function __construct(
        public HidingMode $mode,
        public int        $since,
        public int        $until,
        public int        $games = 0,
        public int        $minutes = 0,
        public int        $remaining = 0,
        public array      $kept = [],
        public array      $loads = [],
        public array      $closed = [],
        public ?int       $exhaustedAt = null,
        public ?self      $before = null,
        public array      $onConsole = [],
    ) {
    }

    /**
     * @param int               $value Games or minutes, ignored for {@see HidingMode::OPEN}
     * @param DateTimeImmutable $now   In the arena's time zone
     */
    public static function start(HidingMode $mode, int $value, DateTimeImmutable $now): self {
        $since = $now->getTimestamp();
        $until = self::nextEnd($now)->getTimestamp();
        return match ($mode) {
            HidingMode::OPEN    => new self($mode, $since, $until),
            HidingMode::GAMES   => new self($mode, $since, $until, games: $value, remaining: $value),
            HidingMode::MINUTES => new self($mode, $since, min($until, $since + ($value * 60)), minutes: $value),
        };
    }

    /** The next 5:00 on the clock of the given time, whatever daylight saving does in between. */
    public static function nextEnd(DateTimeImmutable $now): DateTimeImmutable {
        $end = $now->setTime(self::END_HOUR, 0);
        return $end > $now ? $end : $end->modify('+1 day')->setTime(self::END_HOUR, 0);
    }

    /** Whether the switch is on: new games are covered, and results asked for by hand are hidden too. */
    public function isActive(int $now): bool {
        if ($now >= $this->until) {
            return false;
        }
        if ($this->mode !== HidingMode::GAMES || $this->remaining > 0) {
            return true;
        }
        // The counted games are loaded; it stays on until the game after them is.
        foreach ($this->loads as $system => $load) {
            if ( ! isset($this->closed[$system])) {
                return true;
            }
        }
        return false;
    }

    /** Whether the results of a game of the system, loaded at the time, stay hidden. */
    public function covers(string $system, int $loaded): bool {
        if (in_array($loaded, $this->kept, true)) {
            return true;
        }
        if ($loaded < $this->since && $this->before?->covers($system, $loaded)) {
            return true;
        }
        if ($loaded >= $this->until) {
            return false;
        }
        if ($this->mode !== HidingMode::GAMES) {
            return true;
        }
        if ($loaded < $this->since) {
            return false;
        }
        if (isset($this->closed[$system])) {
            return $loaded < $this->closed[$system];
        }
        // A system none of whose games was counted: only what was there before the count ran out.
        return $this->remaining > 0 || isset($this->loads[$system]) || $loaded <= $this->exhaustedAt;
    }

    /**
     * The state after a game is loaded.
     *
     * @param bool $replaces No game was played from the system's last load: this is the same game loaded again
     */
    public function loaded(string $system, int $time, bool $replaces): self {
        $previous = $this->lastLoad($system);
        $replaces = $replaces && $previous !== null;
        $loads = $this->loads;
        // The same game again, loaded late or before the switch: nothing to count, and a hidden one stays hidden.
        if ($replaces && ($time >= $this->until || ! isset($loads[$system]))) {
            $kept = $this->covers($system, $previous) ? [...$this->kept, $time] : $this->kept;
            if (isset($loads[$system])) {
                $loads[$system] = $time;
                return $this->with(kept: $kept, loads: $loads);
            }
            return $this->with(kept: $kept, onConsole: [$system => $time] + $this->onConsole);
        }
        if ($time >= $this->until || isset($this->closed[$system])) {
            return $this;
        }
        // A load made before the switch and told after it is what was on the console then.
        if ($time < $this->since) {
            return $this->with(onConsole: [$system => $time] + $this->onConsole);
        }
        $closed = $this->closed;
        $remaining = $this->remaining;
        $exhaustedAt = $this->exhaustedAt;
        if ($this->mode !== HidingMode::GAMES || $replaces) {
            $loads[$system] = $time;
        } elseif ($remaining > 0) {
            $loads[$system] = $time;
            if (--$remaining === 0) {
                $exhaustedAt = $time;
            }
        } else {
            $closed[$system] = $time;
        }

        return $this->with(
            remaining: $remaining,
            loads: $loads,
            closed: $closed,
            exhaustedAt: $exhaustedAt,
        );
    }

    /** Load time of the last load known of the system. */
    public function lastLoad(string $system): ?int {
        return $this->loads[$system] ?? $this->onConsole[$system] ?? null;
    }

    /**
     * The state at the moment it is switched on.
     *
     * @param self|null         $before    The switch as it was set before, unless the staff uncovered the results
     * @param array<string,int> $onConsole System => load time of the game on its console now
     */
    public function after(?self $before, array $onConsole): self {
        // A setting more than a day over covers no game a gate could still show.
        return $this->with(onConsole: $onConsole, before: $before?->withoutOlderThan($this->since - 86_400));
    }

    /**
     * As it is stored: plain values, so that a later version of this class can still read them.
     *
     * @return array<string,mixed>
     */
    public function toArray(): array {
        return ['mode' => $this->mode->value, 'before' => $this->before?->toArray()] + get_object_vars($this);
    }

    /** Null for anything this class did not write. */
    public static function fromArray(mixed $data): ?self {
        if ( ! is_array($data) || ! is_string($data['mode'] ?? null)) {
            return null;
        }
        $data['mode'] = HidingMode::tryFrom($data['mode']);
        if ($data['mode'] === null) {
            return null;
        }
        if (isset($data['before'])) {
            $data['before'] = self::fromArray($data['before']);
        }
        try {
            return new self(...$data);
        } catch (Error) {
            return null;
        }
    }

    private function withoutOlderThan(int $time): ?self {
        return $this->until <= $time ? null : $this->with(before: $this->before?->withoutOlderThan($time));
    }

    /** A copy with some of its values changed. */
    private function with(mixed ...$changes): self {
        return new self(...array_replace(get_object_vars($this), $changes));
    }
}
