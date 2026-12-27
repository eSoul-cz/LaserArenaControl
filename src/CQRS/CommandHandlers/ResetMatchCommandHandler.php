<?php

declare(strict_types=1);

namespace App\CQRS\CommandHandlers;

use App\Competition\Models\Game as TournamentGame;
use App\Competition\Services\StoredMatchResults;
use App\CQRS\CommandResponses\GameEditResponse;
use App\CQRS\Commands\ResetMatchCommand;
use App\Game\Application\Edit\EditedGame;
use App\Game\Application\Edit\EditRefusal;
use App\Game\Application\Edit\EditRefused;
use App\Game\Application\Edit\HandResults;
use App\Game\Application\Edit\Scoresheets;
use App\Game\Application\Edit\StoredGameEdits;
use App\Game\Application\Query\GameReader;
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
        private GameReader         $games,
    ) {
    }

    /**
     * @param ResetMatchCommand $command
     */
    public function handle(CommandInterface $command): GameEditResponse {
        /** @var TournamentGame|null $match */
        $match = null;
        $played = true;
        try {
            $this->edits->edit(
                // Which game the match has, once nothing else pairs it
                function () use ($command, &$match, &$played): string {
                    $match = $this->matches->read($command->match);
                    $code = $match->code;
                    if ($code === null || $this->games->byCode($code) === null) {
                        $played = false;
                        throw new EditRefused(EditRefusal::NotFinished);
                    }

                    return $code;
                },
                function (StoredGame $stored) use (&$match): EditedGame {
                    assert($match !== null);
                    foreach ($match->teams as $slot) {
                        $slot->score = null;
                        $slot->position = null;
                        $slot->points = null;
                        $slot->save();
                    }
                    // Not save() of the match, which would save its teams and players as they were loaded
                    DB::update(TournamentGame::TABLE, ['code' => null], ['[id_game] = %i', $match->id]);
                    $match->code = null;
                    Scoresheets::write(Scoresheets::of($stored->game)->withoutMatch(), $stored->game);
                    HandResults::setMatch($stored->game, []);
                    foreach ($stored->game->teams() as $team) {
                        $team->tournamentTeamId = null;
                    }
                    foreach ($stored->game->players() as $player) {
                        $player->tournamentPlayerId = null;
                    }
                    $this->matches->standings($match);

                    return new EditedGame($stored->game, match: $match);
                },
            );
        } catch (EditRefused $e) {
            return $played ? GameEditResponse::refused($e) : new GameEditResponse(values: ['status' => 'No results']);
        }

        return new GameEditResponse(values: ['status' => 'ok']);
    }
}
