<?php

declare(strict_types=1);

namespace App\CQRS\CommandHandlers;

use App\Competition\Models\Game as TournamentGame;
use App\Competition\Services\StoredMatchResults;
use App\Competition\Services\TournamentProvider;
use App\CQRS\CommandResponses\GameEditResponse;
use App\CQRS\Commands\PairStoredMatchCommand;
use App\Game\Application\Edit\EditedGame;
use App\Game\Application\Edit\EditRefused;
use App\Game\Application\Edit\GameScores;
use App\Game\Application\Edit\StoredGameEdits;
use App\Game\Application\Query\StoredGame;
use App\Game\Application\View\GameViews;
use Lsr\CQRS\CommandHandlerInterface;
use Lsr\CQRS\CommandInterface;
use Lsr\Db\DB;
use RuntimeException;

/**
 * {@see TournamentProvider::pairImportedGame()} for a game of the unified tables. The match is read and checked once no
 * other write of games runs, so that a match paired meanwhile is not taken over.
 *
 * A team keeps its score, and gets the survival bonus it lacked ({@see GameScores::repairTeam()}). A score typed other
 * than the one shown is the team's result: the difference to the team score is kept as bonus points of the team.
 */
final readonly class PairStoredMatchCommandHandler implements CommandHandlerInterface
{
    public function __construct(
        private StoredGameEdits    $edits,
        private GameViews          $games,
        private TournamentProvider $provider,
        private StoredMatchResults $matches,
        private GameScores         $scores,
    ) {
    }

    /**
     * @param PairStoredMatchCommand $command
     *
     * @throws RuntimeException On an invalid or conflicting pairing, before anything is written
     */
    public function handle(CommandInterface $command): GameEditResponse {
        if ($this->games->byCode($command->code) === null) {
            throw new RuntimeException(lang('Importovaná hra nebyla nalezena', domain: 'tournament'));
        }

        $paired = ['teams' => 0, 'players' => 0, 'game' => $command->match];
        try {
            $stored = $this->edits->edit($command->code, function (StoredGame $stored) use ($command, &$paired): EditedGame {
                $match = $this->matches->read($command->match);
                $tournament = $match->tournament;
                if ($tournament->id !== $command->tournament) {
                    throw new RuntimeException(lang('Hra nepatří do tohoto turnaje', domain: 'tournament'));
                }
                if ($match->hasScores() && ! $command->overwrite) {
                    throw new RuntimeException(lang('Cílová turnajová hra už má výsledky', domain: 'tournament'));
                }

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
                        $score = $command->scores[$sourceId] ?? null;
                        $changed = is_numeric($score) && (int) $score !== $team->score;
                        $this->scores->repairTeam($team);
                        if ($changed) {
                            $team->bonus = (int) $score - $team->score ?: null;
                        }
                        $team->position = is_numeric($command->positions[$sourceId] ?? null) ? (int) $command->positions[$sourceId] : $team->position;
                        $slot->score = $team->totalScore();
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
                $match->code = $game->code;
                $this->matches->standings($match);

                return new EditedGame($game, match: $match);
            });
        } catch (EditRefused $e) {
            return GameEditResponse::refused($e);
        }

        return new GameEditResponse(message: $stored === null ? '' : ltrim(GameScores::keptNote($stored->game), '. '), values: $paired);
    }
}
