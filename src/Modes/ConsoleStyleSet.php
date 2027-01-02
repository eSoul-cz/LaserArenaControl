<?php

declare(strict_types=1);

namespace App\Modes;

use App\Models\System;

/**
 * The styles of an EVO-6 console set up by LAC: what it should hold, what differs from what LAC last wrote, and the first
 * cleaning.
 */
interface ConsoleStyleSet
{
    /** Styles a console keeps free for the ones people make by hand */
    public const int FREE_PLACES = 10;

    /** The console's 100 less the writer's spare */
    public const int MAX_STYLES = 98;

    /**
     * Every style the console should hold, plain and working; `settings` are `Profiles` columns, `Description` included.
     *
     * @return list<array{title: string, code: string, preset: ?string, settings: array<string, string>}>
     */
    public function wanted(System $system): array;

    /**
     * Against what LAC last wrote; `remove` holds only titles LAC wrote.
     *
     * @return array{add: list<string>, change: list<string>, remove: list<string>}
     */
    public function changes(System $system): array;

    /**
     * The first cleaning: every style of the console as last read; `kept` (tournament styles) cannot be removed, `remove`
     * is ticked for every other one LAC does not write itself.
     *
     * @return list<array{title: string, remove: bool, kept: bool}>
     */
    public function cleaning(System $system): array;

    /** @param list<string> $removed */
    public function written(System $system, array $removed): void;
}
