<?php

declare(strict_types=1);

namespace App\Agent\Timeline;

use App\Agent\Live\LiveEvent;

/**
 * A note kept among the live events: LAC did not hear something of the game. Only the intake knows it from the numbers
 * and flags of the feed, most of which are not kept, so the note is what a timeline built later has to go by. No agent
 * sends such an event ({@see LiveEvent::EVENTS}).
 */
final class FeedGap
{
    public const string EVENT = 'gap';
    /** The agent lost the console's bus and has it again */
    public const string BUS = 'bus';
    /** Events the agent saw never arrived */
    public const string LOST = 'lost';

    /**
     * Events are missing before this one. The note takes the number of the last of them, which no event has.
     */
    public static function lostBefore(LiveEvent $next, int $gameSeq): LiveEvent {
        return self::note($next, $next->seq - 1, $gameSeq, self::LOST);
    }

    /**
     * The first thing heard after the bus came back: a `peers` event of a partial game with nobody in it. The event
     * itself is not kept.
     */
    public static function busBack(LiveEvent $peers, int $gameSeq): LiveEvent {
        return self::note($peers, $peers->seq, $gameSeq, self::BUS);
    }

    private static function note(LiveEvent $at, int $seq, int $gameSeq, string $why): LiveEvent {
        return new LiveEvent($seq, self::EVENT, ['why' => $why], $at->at, $gameSeq, $at->game, $at->gameStart);
    }
}
