<?php

declare(strict_types=1);

namespace App\CQRS\CommandHandlers;

use App\Competition\Models\Game as TournamentGame;
use App\Competition\Models\Tournament;
use App\Competition\Services\StoredMatchResults;
use App\Competition\Services\TournamentProvider;
use App\CQRS\CommandResponses\GameEditResponse;
use App\CQRS\Commands\PairStoredMatchCommand;
use App\Game\Application\Edit\EditedGame;
use App\Game\Application\Edit\EditRefused;
use App\Game\Application\Edit\StoredGameEdits;
use App\Game\Application\Query\StoredGame;
use App\Game\Application\View\GameViews;
use Lsr\CQRS\CommandHandlerInterface;
use Lsr\CQRS\CommandInterface;
use Lsr\Db\DB;
use RuntimeException;

/**
 * {@see TournamentProvider::pairImportedGame()} for a game of the unified tables.
 */
final readonly class PairStoredMatchCommandHandler implements CommandHandlerInterface
{
    public function __construct(
        private StoredGameEdits    $edits,
        private GameViews          $games,
        private TournamentProvider $provider,
        private StoredMatchResults $matches,
    ) {
    }

    /**
     * @param PairStoredMatchCommand $command
     *
     * @throws RuntimeException On an invalid or conflicting pairing, before anything is written
     */
    public function handle(CommandInterface $command): GameEditResponse {
        $tournament = Tournament::get($command->tournament);
        if ($this->games->byCode($command->code) === null) {
            throw new RuntimeException(lang('Importovaná hra nebyla nalezena', domain: 'tournament'));
        }
        $match = TournamentGame::get($command->match);
        if ($match->tournament->id !== $tournament->id) {
            throw new RuntimeException(lang('Hra nepatří do tohoto turnaje', domain: 'tournament'));
        }
        if ($match->hasScores() && ! $command->overwrite) {
            throw new RuntimeException(lang('Cílová turnajová hra už má výsledky', domain: 'tournament'));
        }

        $paired = ['teams' => 0, 'players' => 0, 'game' => $match->id];
        try {
            $this->edits->edit($command->code, function (StoredGame $stored) use ($command, $tournament, $match, &$paired): EditedGame {
                $game = $stored->game;
                $view = $this->games->fromStored($stored);
                // Both are resolved and checked before the first write
                $teamPairs = $this->provider->resolveImportedTeamPairs($match, $view, $command->teams, $command->overwrite);
                $playerPairs = $this->provider->resolveImportedPlayerPairs($tournament, $view, $command->players);

                foreach ($teamPairs as [$source, $slot, $sourceId]) {
                    foreach ($game->teams() as $team) {
                        if ($team->id !== $sourceId) {
                            continue;
                        }
                        $team->tournamentTeamId = $slot->team?->id;
                        $team->score = is_numeric($command->scores[$sourceId] ?? null) ? (int) $command->scores[$sourceId] : $team->score;
                        $team->position = is_numeric($command->positions[$sourceId] ?? null) ? (int) $command->positions[$sourceId] : $team->position;
                        $slot->score = $team->score;
                        $slot->position = $team->position;
                        $slot->points = $this->provider->getTournamentPointsForPosition($team->position, $tournament);
                        $slot->save();
                        ++$paired['teams'];
                    }
                }
                foreach ($playerPairs as [$source, $player]) {
                    foreach ($game->players() as $target) {
                        if ($target->id === $source->id) {
                            $target->tournamentPlayerId = $player->id;
                            ++$paired['players'];
                        }
                    }
                }

                DB::update(TournamentGame::TABLE, ['code' => $game->code], ['[id_game] = %i', $match->id]);
                $match->clearCache();
                $match->code = $game->code;
                $this->matches->standings($match);

                return new EditedGame($game);
            });
        } catch (EditRefused $e) {
            return GameEditResponse::refused($e);
        }

        return new GameEditResponse(values: $paired);
    }
}
