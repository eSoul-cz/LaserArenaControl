<?php

declare(strict_types=1);

namespace App\Game\Application;

use App\Game\Application\Cutover\CutoverState;
use App\Services\GameSaver;
use Closure;
use Lsr\Db\Connection;
use Throwable;

/**
 * One write of a stored game at a time, in one transaction: an import that runs beside a change by hand would write the
 * game it read before the change.
 */
final readonly class GameWriteLock
{
    /** Appended to the name of the database: the names of such locks are the server's */
    private const string LOCK = ':unified-game-import';

    public function __construct(
        private Connection   $db,
        private CutoverState $cutover,
        /** Well under the time an import of one file may take, so that it gives up before it has written anything */
        private int          $waitSeconds = 20,
    ) {
    }

    /**
     * @template T
     *
     * @param Closure(): T $write
     * @param int|null     $waitSeconds Instead of the lock's own
     *
     * @return T
     * @throws Throwable When it failed; then nothing of it is stored
     */
    public function write(Closure $write, ?int $waitSeconds = null): mixed {
        // A game written beside the ones not moved yet would be lost to the move
        $this->cutover->assertVerified();
        // A lock of the database connection: a process that dies while it holds it leaves nothing behind.
        $locked = $this->db->query('SELECT GET_LOCK(CONCAT(DATABASE(), %s), %i)', self::LOCK, $waitSeconds ?? $this->waitSeconds)
            ->fetchSingle();
        if ((int) $locked !== 1) {
            throw new GameWriteBusy('Another write holds the games; this one was not stored.');
        }
        try {
            return GameSaver::whole($write);
        } finally {
            $this->db->query('SELECT RELEASE_LOCK(CONCAT(DATABASE(), %s))', self::LOCK);
        }
    }
}
