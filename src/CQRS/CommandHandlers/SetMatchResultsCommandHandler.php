<?php

declare(strict_types=1);

namespace App\CQRS\CommandHandlers;

use App\Competition\Models\Game as TournamentGame;
use App\Competition\Services\StoredMatchResults;
use App\CQRS\CommandResponses\GameEditResponse;
use App\CQRS\Commands\SetMatchResultsCommand;
use App\Game\Application\Edit\EditedGame;
use App\Game\Application\Edit\EditRefused;
use App\Game\Application\Edit\HandResults;
use App\Game\Application\Edit\StoredGameEdits;
use App\Game\Application\Query\GameReader;
use App\Game\Application\Query\StoredGame;
use Lsr\CQRS\CommandHandlerInterface;
use Lsr\CQRS\CommandInterface;

/**
 * A match whose game is stored keeps the corrected results with the game, so that a later change or a result file
 * written again does not replace them ({@see HandResults}). A match without one is written as it is.
 */
final readonly class SetMatchResultsCommandHandler implements CommandHandlerInterface
{
    public function __construct(
        private StoredGameEdits    $edits,
        private StoredMatchResults $matches,
        private GameReader         $games,
    ) {
    }

    public function handle(CommandInterface $command): GameEditResponse {
        assert($command instanceof SetMatchResultsCommand);
        /** @var TournamentGame|null $match */
        $match = null;
        try {
            $stored = $this->edits->edit(
                // Which game the match has, once nothing else pairs it
                function () use ($command, &$match): ?string {
                    $match = $this->matches->read($command->match);
                    $code = $match->code;
                    if ($code !== null && $this->games->byCode($code) !== null) {
                        return $code;
                    }
                    foreach ($match->teams as $slot) {
                        $result = $command->results[(int) $slot->id] ?? null;
                        if ($result !== null) {
                            $slot->score = $result['score'];
                            $slot->points = $result['points'];
                            $slot->save();
                        }
                    }
                    $this->matches->standings($match);

                    return null;
                },
                function (StoredGame $stored) use ($command): EditedGame {
                    HandResults::setMatch($stored->game, $command->results + HandResults::match($stored->game));

                    return new EditedGame($stored->game, matchResults: true);
                },
            );
        } catch (EditRefused $e) {
            return GameEditResponse::refused($e);
        }
        if ($stored === null && $match !== null) {
            // What was read while the results were written is what was there before
            $this->matches->forget($match);
        }

        return new GameEditResponse();
    }
}
