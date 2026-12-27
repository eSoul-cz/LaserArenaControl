<?php

declare(strict_types=1);

namespace App\CQRS\CommandHandlers;

use App\Competition\Models\Game as TournamentGame;
use App\Competition\Services\StoredMatchResults;
use App\Competition\Services\TournamentProvider;
use App\CQRS\CommandResponses\GameEditResponse;
use App\CQRS\Commands\PairStoredMatchCommand;
use App\Game\Application\Edit\EditedGame;
use App\Game\Application\Edit\EditRefusal;
use App\Game\Application\Edit\EditRefused;
use App\Game\Application\Edit\GameScores;
use App\Game\Application\Edit\HandResults;
use App\Game\Application\Edit\Scoresheets;
use App\Game\Application\Edit\StoredGameEdits;
use App\Game\Application\Query\StoredGame;
use App\Game\Application\View\GameViews;
use App\Game\Domain\Scoring\Scoresheet;
use Lsr\CQRS\CommandHandlerInterface;
use Lsr\CQRS\CommandInterface;
use Lsr\Db\DB;
use RuntimeException;

/**
 * {@see TournamentProvider::pairImportedGame()} for a game of the unified tables. The match is read and checked once no
 * other write of games runs, so that a match paired meanwhile is not taken over.
 *
 * What the teams score and where they place is {@see Scoresheet::paired()}; the points of the
 * match follow from {@see StoredMatchResults::update()}.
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
     * @throws RuntimeException On a conflicting pairing of teams or players, before anything is written
     * @throws EditRefused When the game is gone
     */
    public function handle(CommandInterface $command): GameEditResponse {
        assert($command instanceof PairStoredMatchCommand);
        if ($this->games->byCode($command->code) === null) {
            throw new EditRefused(EditRefusal::ImportedGameNotFound);
        }

        $paired = ['teams' => 0, 'players' => 0, 'game' => $command->match];
        try {
            $stored = $this->edits->edit($command->code, function (StoredGame $stored) use ($command, &$paired): EditedGame {
                $match = $this->matches->read($command->match);
                $tournament = $match->tournament;
                if ($tournament->id !== $command->tournament) {
                    throw new EditRefused(EditRefusal::MatchOfOtherTournament);
                }
                if ($match->hasScores() && ! $command->overwrite) {
                    throw new EditRefused(EditRefusal::MatchHasResults);
                }

                $game = $stored->game;
                $view = $this->games->fromStored($stored);
                // Both are resolved and checked before the first write
                $teamPairs = $this->provider->resolveImportedTeamPairs($match, $view, $command->teams, $command->overwrite);
                $playerPairs = $this->provider->resolveImportedPlayerPairs($tournament, $view, $command->players);

                $typed = [];
                foreach ($teamPairs as [, $slot, $sourceId]) {
                    foreach ($game->teams() as $team) {
                        if ($team->id !== $sourceId) {
                            continue;
                        }
                        $team->tournamentTeamId = $slot->team?->id;
                        $score = $command->scores[$sourceId] ?? null;
                        $position = $command->positions[$sourceId] ?? null;
                        $typed[Scoresheets::key($team)] = [
                            'score'    => is_numeric($score) ? (int) $score : null,
                            'position' => is_numeric($position) ? (int) $position : null,
                        ];
                        ++$paired['teams'];
                    }
                }
                Scoresheets::write(Scoresheets::of($game)->paired($typed), $game);
                // The pairing gives the match its results, whatever was typed on it before
                HandResults::setMatch($game, []);
                foreach ($playerPairs as [$source, $player]) {
                    foreach ($game->players() as $target) {
                        if ($target->id === $source->id) {
                            $target->tournamentPlayerId = $player->id;
                            ++$paired['players'];
                        }
                    }
                }

                DB::update(TournamentGame::TABLE, ['code' => $game->code], ['[id_game] = %i', $match->id]);
                // The results of the match follow once the game is stored, from the one rule of them
                $this->matches->forget($match);

                return new EditedGame($game, matchResults: true);
            });
        } catch (EditRefused $e) {
            return GameEditResponse::refused($e);
        }

        return new GameEditResponse(message: $stored === null ? '' : GameScores::keptNote($stored->game), values: $paired);
    }
}
