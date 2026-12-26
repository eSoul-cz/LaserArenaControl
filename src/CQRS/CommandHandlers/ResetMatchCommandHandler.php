<?php

declare(strict_types=1);

namespace App\CQRS\CommandHandlers;

use App\Competition\Models\Game as TournamentGame;
use App\Competition\Services\StoredMatchResults;
use App\CQRS\CommandResponses\GameEditResponse;
use App\CQRS\Commands\ResetMatchCommand;
use App\Game\Application\Edit\EditedGame;
use App\Game\Application\Edit\EditRefused;
use App\Game\Application\Edit\StoredGameEdits;
use App\Game\Application\Query\StoredGame;
use Lsr\CQRS\CommandHandlerInterface;
use Lsr\CQRS\CommandInterface;
use Lsr\Db\DB;

/**
 * The match and its stored game forget each other, in one write.
 */
final readonly class ResetMatchCommandHandler implements CommandHandlerInterface
{
    public function __construct(
        private StoredGameEdits    $edits,
        private StoredMatchResults $matches,
    ) {
    }

    /**
     * @param ResetMatchCommand $command
     */
    public function handle(CommandInterface $command): GameEditResponse {
        $match = TournamentGame::get($command->match);
        $code = $match->code;
        if ($code === null) {
            return new GameEditResponse(values: ['status' => 'No results']);
        }
        try {
            $this->edits->edit($code, function (StoredGame $stored) use ($match): EditedGame {
                foreach ($match->teams as $slot) {
                    $slot->score = null;
                    $slot->position = null;
                    $slot->points = null;
                    $slot->save();
                }
                // Not save() of the match, which would save its teams and players as they were loaded
                DB::update(TournamentGame::TABLE, ['code' => null], ['[id_game] = %i', $match->id]);
                $match->clearCache();
                $match->code = null;
                foreach ($stored->game->teams() as $team) {
                    $team->tournamentTeamId = null;
                }
                foreach ($stored->game->players() as $player) {
                    $player->tournamentPlayerId = null;
                }
                $this->matches->standings($match);

                return new EditedGame($stored->game);
            });
        } catch (EditRefused $e) {
            return GameEditResponse::refused($e);
        }

        return new GameEditResponse(values: ['status' => 'ok']);
    }
}
