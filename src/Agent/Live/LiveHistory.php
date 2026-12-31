<?php

declare(strict_types=1);

namespace App\Agent\Live;

use DateTimeImmutable;

/**
 * The events of running games kept beside the live state, to count a game again when the state does not hold all of it:
 * it was lost with the store, or the agent was restarted and numbers the game anew.
 */
interface LiveHistory
{
    /**
     * @return list<LiveEvent> The events of a game of a run with `seq` below $beforeSeq, oldest first
     */
    public function ofGame(int $systemId, string $run, int $gameSeq, int $beforeSeq): array;

    /**
     * @param string $file The result file of the game (`0259.game`)
     * @param DateTimeImmutable $start When it started: the numbers of the files start over after a reinstall
     * @return list<LiveEvent> What other runs of the agent heard of the game, oldest first
     */
    public function ofOtherRuns(int $systemId, string $run, string $file, DateTimeImmutable $start): array;
}
