<?php

declare(strict_types=1);

namespace App\CQRS\CommandHandlers;

use App\CQRS\CommandResponses\GameEditResponse;
use App\CQRS\Commands\RecalculateStoredSkillCommand;
use App\Game\Application\DomainImport;
use App\Game\Application\Edit\EditedGame;
use App\Game\Application\Edit\EditRefused;
use App\Game\Application\Edit\HandModes;
use App\Game\Application\Edit\StoredGameEdits;
use App\Game\Application\Query\StoredGame;
use Lsr\CQRS\CommandHandlerInterface;
use Lsr\CQRS\CommandInterface;
use Lsr\LgDomain\Game\Game;
use Lsr\LgDomain\Game\Player;
use Lsr\LgDomain\Game\Stats\LaserMaxxPlayerStats;

final readonly class RecalculateStoredSkillCommandHandler implements CommandHandlerInterface
{
    public function __construct(
        private StoredGameEdits $edits,
        private HandModes       $modes,
        private DomainImport    $import,
    ) {
    }

    /**
     * @param RecalculateStoredSkillCommand $command
     */
    public function handle(CommandInterface $command): GameEditResponse {
        try {
            $written = $this->edits->edit(
                $command->code,
                function (StoredGame $stored) use ($command): ?EditedGame {
                    $game = $stored->game;
                    $before = self::skills($game);
                    $this->import->skills($game, $this->modes->modeOf($game, $stored->modeNumber));

                    return ! $command->always && $before === self::skills($game) ? null : new EditedGame($game);
                },
                send: $command->always,
            );
        } catch (EditRefused $e) {
            return GameEditResponse::refused($e);
        }

        return new GameEditResponse(message: 'Skills recalculated', changed: $written !== null);
    }

    /** @return list<array{int, float|null, float|null}> */
    private static function skills(Game $game): array {
        return array_map(static function (Player $player): array {
            $stats = $player->stats;

            return $stats instanceof LaserMaxxPlayerStats
                ? [$player->skill, $stats->relativeHits, $stats->relativeDeaths]
                : [$player->skill, null, null];
        }, $game->players());
    }
}
