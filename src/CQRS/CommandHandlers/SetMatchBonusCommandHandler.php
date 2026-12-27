<?php

declare(strict_types=1);

namespace App\CQRS\CommandHandlers;

use App\Competition\Services\StoredMatchResults;
use App\CQRS\CommandResponses\GameEditResponse;
use App\CQRS\Commands\SetMatchBonusCommand;
use App\Game\Application\Edit\EditedGame;
use App\Game\Application\Edit\EditRefusal;
use App\Game\Application\Edit\EditRefused;
use App\Game\Application\Edit\HandResults;
use App\Game\Application\Edit\Scoresheets;
use App\Game\Application\Edit\StoredGameEdits;
use App\Game\Application\Query\StoredGame;
use Lsr\CQRS\CommandHandlerInterface;
use Lsr\CQRS\CommandInterface;

final readonly class SetMatchBonusCommandHandler implements CommandHandlerInterface
{
    public function __construct(
        private StoredGameEdits    $edits,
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
                    ?? throw new EditRefused(EditRefusal::NotFinished),
                function (StoredGame $stored) use ($command): EditedGame {
                    $bonus = [];
                    foreach ($stored->game->teams() as $team) {
                        $points = $team->tournamentTeamId === null ? null : $command->bonus[$team->tournamentTeamId] ?? 0;
                        $bonus[Scoresheets::key($team)] = $points === null ? null : (int) (is_numeric($points) ? $points : 0);
                    }
                    Scoresheets::write(Scoresheets::of($stored->game)->withBonus($bonus), $stored->game);
                    // Bonus points set now count, whatever was typed on the match before
                    HandResults::setMatch($stored->game, []);

                    return new EditedGame($stored->game, matchResults: true);
                },
            );
        } catch (EditRefused $e) {
            return GameEditResponse::refused($e);
        }

        return new GameEditResponse();
    }
}
