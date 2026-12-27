<?php

declare(strict_types=1);

namespace App\CQRS\CommandHandlers;

use App\Competition\Services\StoredMatchResults;
use App\CQRS\CommandResponses\GameEditResponse;
use App\CQRS\Commands\SetMatchBonusCommand;
use App\Game\Application\Edit\EditedGame;
use App\Game\Application\Edit\EditRefused;
use App\Game\Application\Edit\GameScores;
use App\Game\Application\Edit\StoredGameEdits;
use App\Game\Application\Query\StoredGame;
use Lsr\CQRS\CommandHandlerInterface;
use Lsr\CQRS\CommandInterface;

final readonly class SetMatchBonusCommandHandler implements CommandHandlerInterface
{
    public function __construct(
        private StoredGameEdits    $edits,
        private GameScores         $scores,
        private StoredMatchResults $matches,
    ) {
    }

    /**
     * @param SetMatchBonusCommand $command
     */
    public function handle(CommandInterface $command): GameEditResponse {
        try {
            $this->edits->edit(
                // Which game the match has, once nothing else pairs it
                fn (): string => $this->matches->read($command->match)->code
                    ?? throw new EditRefused('Game is not finished yet.'),
                function (StoredGame $stored) use ($command): EditedGame {
                    foreach ($stored->game->teams() as $team) {
                        $bonus = $team->tournamentTeamId === null ? null : $command->bonus[$team->tournamentTeamId] ?? 0;
                        $team->bonus = $bonus === null ? null : (int) (is_numeric($bonus) ? $bonus : 0);
                    }
                    $this->scores->rankTeams($stored->game);

                    return new EditedGame($stored->game, matchResults: true);
                },
            );
        } catch (EditRefused $e) {
            return GameEditResponse::refused($e);
        }

        return new GameEditResponse();
    }
}
