<?php

declare(strict_types=1);

namespace App\Modes;

use App\Models\System;
use RuntimeException;

/**
 * The styles of an EVO-6 console set up by LAC: what it should hold, what differs from what LAC last wrote, and the first
 * cleaning. A style LAC did not write is somebody's own: LAC never writes over it, and deletes it only as part of the
 * cleaning a person approved, once the console was read back and matched the kept reading.
 */
interface ConsoleStyleSet
{
    /** Styles a console keeps free for the ones people make by hand */
    public const int FREE_PLACES = 10;

    /** The console's 100 less the writer's spare */
    public const int MAX_STYLES = 98;

    /**
     * Every style the console should hold, plain and working; `settings` are `Profiles` columns, `Description` included.
     * This is what a write sends.
     *
     * @param list<string> $removing Titles the same write deletes
     *
     * @return list<array{title: string, code: string, preset: ?string, settings: array<string, string>}>
     *
     * @throws RuntimeException When the console was not read, one of the styles has the title of a style LAC did not write
     *                           that stays on the console, or `$removing` names such a style that may not be deleted yet
     */
    public function wanted(System $system, array $removing = []): array;

    /**
     * The titles LAC would write, whatever the console holds.
     *
     * @return list<string>
     */
    public function planned(System $system): array;

    /**
     * Against what LAC last wrote; `remove` holds only titles LAC wrote.
     *
     * @return array{add: list<string>, change: list<string>, remove: list<string>}
     */
    public function changes(System $system): array;

    /**
     * The first cleaning, before LAC writes to the console: every style as last read. `kept` (tournament styles) cannot
     * be removed; one that is not `restorable` (the reading holds only part of it) cannot either. `remove` is ticked for
     * every other one.
     *
     * @return list<array{title: string, remove: bool, kept: bool, restorable: bool}>
     *
     * @throws RuntimeException After the first write
     */
    public function cleaning(System $system): array;

    /**
     * Compares a new reading of the console with the kept one, as read back from the database; the cleaning is carried
     * out only after they matched.
     *
     * @throws RuntimeException When they differ
     */
    public function verifyBackup(System $system, ConsoleExport $readAgain): void;

    /** @param list<string> $removed */
    public function written(System $system, array $removed): void;
}
