<?php

declare(strict_types=1);

namespace App\CQRS\CommandHandlers;

use App\CQRS\CommandResponses\GameEditResponse;
use App\CQRS\Commands\RecalculateStoredScoresCommand;
use App\Game\Application\Edit\EditedGame;
use App\Game\Application\Edit\EditRefused;
use App\Game\Application\Edit\GameScores;
use App\Game\Application\Edit\StoredGameEdits;
use App\Game\Application\Query\StoredGame;
use Lsr\CQRS\CommandHandlerInterface;
use Lsr\CQRS\CommandInterface;

final readonly class RecalculateStoredScoresCommandHandler implements CommandHandlerInterface
{
    public function __construct(
        private StoredGameEdits $edits,
        private GameScores      $scores,
    ) {
    }

    /**
     * @param RecalculateStoredScoresCommand $command
     */
    public function handle(CommandInterface $command): GameEditResponse {
        try {
            $stored = $this->edits->edit($command->code, function (StoredGame $stored): EditedGame {
                $this->scores->recalculate($stored->game);

                return new EditedGame($stored->game, matchResults: true);
            });
        } catch (EditRefused $e) {
            return GameEditResponse::refused($e);
        }

        return new GameEditResponse(message: 'Scores recalculated' . ($stored === null ? '' : GameScores::keptNote($stored->game)));
    }
}
