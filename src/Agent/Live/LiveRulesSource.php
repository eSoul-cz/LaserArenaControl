<?php

declare(strict_types=1);

namespace App\Agent\Live;

use DateTimeImmutable;

/**
 * Where the scoring rules of a running game come from.
 */
interface LiveRulesSource
{
    /**
     * @param string $game The result file of the game (`0259.game`)
     * @return string|null Changes when the file does; null while there is no file. Cheap: no reading.
     */
    public function version(int $systemId, string $game): ?string;

    /**
     * @param string $game The result file of the game (`0259.game`)
     * @param string|null $gameTime A time of the game as the feed knows it (its start, or an event of it), to tell it from
     *                              an older game of the same file name
     * @return LiveRules|null Null when the rules cannot be read
     */
    public function rulesFor(int $systemId, string $game, ?string $gameTime): ?LiveRules;

    /**
     * The game being played at a time, for an agent that joined it without learning its file: the newest one of the
     * results folder that has started, has not ended and can still be running then.
     *
     * @param DateTimeImmutable $at The console's time
     * @return array{file: string, start: string}|null The file and when play started (`Y-m-d\TH:i:s`)
     */
    public function runningGame(int $systemId, DateTimeImmutable $at): ?array;
}
