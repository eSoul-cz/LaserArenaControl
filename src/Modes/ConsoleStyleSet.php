<?php

declare(strict_types=1);

namespace App\Modes;

use App\Models\System;
use RuntimeException;

/**
 * The styles of an EVO-6 console set up by LAC.
 *
 * One rule decides what LAC may write over or delete: it is decided from a reading of the console taken for that very
 * write, never from an older one. A working style (`LAC-…`) LAC has written is LAC's whatever it holds, because loads
 * write into it; any other style is LAC's only while that reading still equals what LAC wrote. Everything else is
 * somebody's own (a style made or changed by hand, a renamed one, whatever the console holds after LAC's database was
 * restored), and LAC writes over it or deletes it only when a person decided so for the style as they saw it and the kept
 * reading can put it back. The same holds for deleting a style of LAC's that somebody added music or effects to.
 *
 * One write is: read the console, {@see self::plan()}, {@see self::sending()}, send, and {@see self::written()} once the
 * console confirmed it.
 */
interface ConsoleStyleSet
{
    /** Styles a console keeps free for the ones people make by hand */
    public const int FREE_PLACES = 10;

    /** The console's 100 less the writer's spare */
    public const int MAX_STYLES = 98;

    /**
     * The titles LAC's modes give this console, whatever the console holds.
     *
     * @return list<string>
     *
     * @throws RuntimeException When the modes cannot be built for the arena
     */
    public function planned(System $system): array;

    /**
     * The styles a person decides about, from a reading taken now, which is kept. Before LAC's first write to the console
     * that is every style, and `remove` is ticked where deciding is possible: not for tournament styles (`kept`) and not
     * for one the reading cannot put back (`restorable`); a style with music or effects somebody added is left for the
     * person to tick. After the first write only the styles that need a person are listed, none ticked: somebody's own with
     * a title LAC writes, and LAC's with added music or effects that no mode gives any more.
     * `needed`: LAC writes a style of this title, so ticked means LAC writes over it and unticked means LAC does not write
     * that mode. `seen` goes back to {@see self::plan()} with the title.
     *
     * @return list<array{title: string, remove: bool, kept: bool, restorable: bool, needed: bool, seen: string}>
     *
     * @throws RuntimeException When the modes cannot be built for the arena or the reading cannot be kept
     */
    public function cleaning(System $system, ConsoleExport $now): array;

    /**
     * What a write would do to the console as `$now` shows it. `$now` is read for this write; it is kept first, as the
     * way back to anything the write deletes or writes over.
     *
     * @param array<string, string> $approved What a person decided in the cleaning list: title => `seen`
     *
     * @throws RuntimeException When the modes cannot be built for the arena, the reading cannot be kept, or the console
     *                          would hold more than {@see self::MAX_STYLES} styles
     */
    public function plan(System $system, ConsoleExport $now, array $approved = []): StylePlan;

    /** Before the write is sent, so that LAC knows its styles whatever becomes of it */
    public function sending(System $system, StylePlan $plan): void;

    /** The console confirmed the write last passed to {@see self::sending()} */
    public function written(System $system): void;
}
