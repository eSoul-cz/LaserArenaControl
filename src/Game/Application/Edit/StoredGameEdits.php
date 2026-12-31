<?php

declare(strict_types=1);

namespace App\Game\Application\Edit;

use App\Competition\Models\Game as TournamentGame;
use App\Competition\Services\StoredMatchResults;
use App\CQRS\Commands\SendStoredGameCommand;
use App\Game\Application\GameWriteBusy;
use App\Game\Application\GameWriteLock;
use App\Game\Application\Query\GameReader;
use App\Game\Application\Query\StoredGame;
use App\Game\Infrastructure\DibiModeNumbers;
use App\Groups\Application\GameLinks;
use App\Services\LaserLiga\Outbox\LaserLigaOutbox;
use Closure;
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
        private GameLinks          $groupLinks,
    ) {
    }

    /**
     * @param string|Closure(): ?string $code The code of the game, or what finds it once no other write of games runs;
     *                                         null when there is no game to change, after what it wrote itself
     * @param Closure(StoredGame): (EditedGame|null) $change Null changes nothing
     * @param bool $send False leaves the send of the changed game to the next synchronisation
     *
     * @return StoredGame|null The changed game, null when nothing changed
     * @throws EditRefused When the change is not made; then nothing of the game changed
     * @throws Throwable
     */
    public function edit(string|Closure $code, Closure $change, bool $send = true): ?StoredGame {
        $write = function () use ($code, $change): ?array {
            $found = is_string($code) ? $code : $code();
            if ($found === null) {
                return null;
            }
            $stored = $this->games->byCode($found) ?? throw new EditRefused(EditRefusal::GameNotFound);
            $group = $stored->game->groupId;
            $members = GameLinks::onVests($stored->game);
            $edited = $change($stored);
            if ($edited === null) {
                return null;
            }

            $game = $edited->game;
            $game->syncedAt = null;
            // A send that read the game before this change must not mark it as sent
            $legacy = OriginalState::legacy($game);
            $legacy['revision'] = (is_int($legacy['revision'] ?? null) ? $legacy['revision'] : 0) + 1;
            OriginalState::setLegacy($game, $legacy);
            $this->repository->save($game);
            $this->groupLinks->edited($game, $group, $members);
            if ($edited->modeNumber !== null) {
                $this->modeNumbers->store([(int) $game->id => $edited->modeNumber]);
            }
            $match = $edited->matchResults ? $this->matches->update($game->code) : $edited->match;
            if ($this->outbox->isEnabled()) {
                $this->outbox->enqueueGame($game->code);
            }

            return [new StoredGame($game, $edited->modeNumber ?? $stored->modeNumber), $group, $game, $match];
        };
        try {
            /** @var array{0: StoredGame, 1: ?int, 2: Game, 3: ?TournamentGame}|null $written */
            $written = $this->lock->write($write);
        } catch (GameWriteBusy) {
            throw new EditRefused(EditRefusal::Busy);
        }

        if ($written === null) {
            return null;
        }
        [$stored, $group, $game, $match] = $written;

        $this->caches->forget($game, $group, $game->groupId);
        if ($match !== null) {
            $this->matches->forget($match);
        }
        if ($send && ! $this->outbox->isEnabled()) {
            $this->commands->dispatchAsync(new SendStoredGameCommand($game->code));
        }

        return $stored;
    }
}
