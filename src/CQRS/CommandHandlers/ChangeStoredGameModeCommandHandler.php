<?php

declare(strict_types=1);

namespace App\CQRS\CommandHandlers;

use App\Competition\Models\Game as TournamentGame;
use App\CQRS\CommandResponses\GameEditResponse;
use App\CQRS\Commands\ChangeStoredGameModeCommand;
use App\Game\Application\DomainImport;
use App\Game\Application\Edit\EditedGame;
use App\Game\Application\Edit\EditRefusal;
use App\Game\Application\Edit\EditRefused;
use App\Game\Application\Edit\GameScores;
use App\Game\Application\Edit\HandModes;
use App\Game\Application\Edit\OriginalState;
use App\Game\Application\Edit\StoredGameEdits;
use App\Game\Application\Query\StoredGame;
use App\GameModels\Factory\GameModeFactory;
use App\GameModels\Game\GameModes\AbstractMode;
use App\Models\System;
use Lsr\CQRS\CommandHandlerInterface;
use Lsr\CQRS\CommandInterface;
use Lsr\Db\DB;

/**
 * The one change of the mode of a stored game: its type, teams, scores, bonus, places and skill follow in one write.
 */
final readonly class ChangeStoredGameModeCommandHandler implements CommandHandlerInterface
{
    public function __construct(
        private StoredGameEdits $edits,
        private GameScores      $scores,
        private HandModes       $modes,
        private DomainImport    $import,
    ) {
    }

    public function handle(CommandInterface $command): GameEditResponse {
        assert($command instanceof ChangeStoredGameModeCommand);
        try {
            $stored = $this->edits->edit(
                $command->code,
                fn (StoredGame $stored): EditedGame => $this->change($stored, $command),
                send: ! $command->nameOnly,
            );
        } catch (EditRefused $e) {
            return GameEditResponse::refused($e);
        }

        return new GameEditResponse(message: 'Game mode changed' . ($stored === null ? '' : GameScores::keptNote($stored->game)));
    }

    private function change(StoredGame $stored, ChangeStoredGameModeCommand $command): EditedGame {
        $game = $stored->game;
        $number = $command->mode;
        $id = is_numeric($number) ? (int) $number : 0;
        if ($id < 1) {
            throw new EditRefused(EditRefusal::InvalidMode);
        }
        // The factory answers any number with a mode
        if (DB::select(AbstractMode::TABLE, '[id_mode]')->where('[id_mode] = %i', $id)->fetchSingle(false) === null) {
            throw new EditRefused(EditRefusal::ModeNotFound);
        }
        $mode = GameModeFactory::getById($id, ['system' => $game->system->value])
            ?? throw new EditRefused(EditRefusal::ModeNotFound);
        // The mode a game had can always be given back to it
        if ($id !== OriginalState::of($game)?->mode && ! array_any($mode->allowedSystems, static fn (System $system): bool => $system->type->value === $game->system->value)) {
            throw new EditRefused(EditRefusal::ModeOfOtherSystem, [$game->system->value]);
        }
        $to = $this->modes->of($mode, $game->system);
        if ($to->type->isSolo() && TournamentGame::query()->where('[code] = %s', $game->code)->first(false) !== null) {
            throw new EditRefused(EditRefusal::TournamentNotSolo);
        }
        if ($command->nameOnly) {
            // Set since the command that only names modes chose the game
            if ($stored->modeNumber !== null && $stored->modeNumber !== $id) {
                throw new EditRefused(EditRefusal::ModeAlreadySet);
            }
            if ($to->type !== $game->type) {
                throw new EditRefused(EditRefusal::ModeOfOtherType);
            }
            // Naming the mode does not change what the game was played as
            $game->modeCode ??= HandModes::catalogueCode($game, $to);

            return new EditedGame($game, $id);
        }
        $from = $stored->modeNumber === null ? null : $this->modes->of($this->modes->modeOf($game, $stored->modeNumber), $game->system);

        $game = $this->scores->change($game, $from, $to);
        $this->import->skills($game, $mode);

        return new EditedGame($game, $id, matchResults: true);
    }
}
