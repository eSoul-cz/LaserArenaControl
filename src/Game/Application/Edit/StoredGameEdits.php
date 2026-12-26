<?php

declare(strict_types=1);

namespace App\Game\Application\Edit;

use App\Competition\Services\StoredMatchResults;
use App\CQRS\Commands\SendStoredGameCommand;
use App\Game\Application\GameWriteLock;
use App\Game\Application\Query\GameReader;
use App\Game\Application\Query\StoredGame;
use App\Game\Infrastructure\DibiModeNumbers;
use App\Services\LaserLiga\Outbox\LaserLigaOutbox;
use Closure;
use Lsr\Core\Requests\Enums\ErrorType;
use Lsr\CQRS\CommandBus;
use Lsr\LgDomain\Db\DibiGameRepository;
use Lsr\LgDomain\Game\Game;
use Throwable;

/**
 * A change of a stored game. The game, what follows from it (its mode number, tournament match, the mark that LaserLiga
 * has it and the outbox row) commit together; caches and printed results are forgotten right after. Only the send to
 * LaserLiga without the outbox waits for the queue.
 */
final readonly class StoredGameEdits
{
    public function __construct(
        private GameWriteLock      $lock,
        private GameReader         $games,
        private DibiGameRepository $repository,
        private DibiModeNumbers    $modeNumbers,
        private LaserLigaOutbox    $outbox,
        private StoredMatchResults $matches,
        private StoredGameCaches   $caches,
        private CommandBus         $commands,
    ) {
    }

    /**
     * @param Closure(StoredGame): (EditedGame|null) $change Null changes nothing
     * @param bool $send False leaves the send of the changed game to the next synchronisation
     *
     * @return StoredGame|null The changed game, null when nothing changed
     * @throws EditRefused When the change is not made; then nothing of the game changed
     * @throws Throwable
     */
    public function edit(string $code, Closure $change, bool $send = true): ?StoredGame {
        /** @var array{0: StoredGame, 1: ?int, 2: Game}|null $written */
        $written = $this->lock->write(function () use ($code, $change): ?array {
            $stored = $this->games->byCode($code) ?? throw new EditRefused('Game not found', ErrorType::NOT_FOUND);
            $group = $stored->game->groupId;
            $edited = $change($stored);
            if ($edited === null) {
                return null;
            }

            $game = $edited->game;
            $game->syncedAt = null;
            $this->repository->save($game);
            if ($edited->modeNumber !== null) {
                $this->modeNumbers->store([(int) $game->id => $edited->modeNumber]);
            }
            if ($edited->matchResults) {
                $this->matches->update($game->code);
            }
            if ($this->outbox->isEnabled()) {
                $this->outbox->enqueueGame($game->code);
            }

            return [new StoredGame($game, $edited->modeNumber ?? $stored->modeNumber), $group, $game];
        });
        if ($written === null) {
            return null;
        }
        [$stored, $group, $game] = $written;

        $this->caches->forget($game, $group, $game->groupId);
        if ($send && ! $this->outbox->isEnabled()) {
            $this->commands->dispatchAsync(new SendStoredGameCommand($game->code));
        }

        return $stored;
    }
}
