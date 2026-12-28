<?php

declare(strict_types=1);

namespace App\CQRS\CommandHandlers;

use App\CQRS\CommandResponses\GameEditResponse;
use App\CQRS\Commands\SetStoredGameGroupCommand;
use App\Game\Application\Edit\EditedGame;
use App\Game\Application\Edit\EditRefusal;
use App\Game\Application\Edit\EditRefused;
use App\Game\Application\Edit\StoredGameEdits;
use App\Game\Application\Query\StoredGame;
use App\Groups\Application\GameLinks;
use App\Models\GameGroup;
use Lsr\CQRS\CommandHandlerInterface;
use Lsr\CQRS\CommandInterface;
use Lsr\Orm\Exceptions\ModelNotFoundException;

final readonly class SetStoredGameGroupCommandHandler implements CommandHandlerInterface
{
    public function __construct(private StoredGameEdits $edits, private GameLinks $groups) {
    }

    public function handle(CommandInterface $command): GameEditResponse {
        assert($command instanceof SetStoredGameGroupCommand);
        $group = null;
        $revisions = [];
        try {
            // The group the game joins is locked before the game is read
            $locked = function () use ($command): string {
                if (is_numeric($command->group) && (int) $command->group > 0) {
                    $this->groups->hold((int) $command->group);
                }

                return $command->code;
            };
            $written = $this->edits->edit($locked, function (StoredGame $stored) use ($command, &$group, &$revisions): EditedGame {
                $group = self::group($command->group);
                $from = $stored->game->groupId;
                $stored->game->groupId = $group;
                $revisions = $this->groups->regrouped($stored->game, $from);

                return new EditedGame($stored->game);
            });
        } catch (EditRefused $e) {
            return GameEditResponse::refused($e);
        }
        $this->groups->publish($revisions);

        return new GameEditResponse(message: 'Group set', values: ['game' => $written?->game->code, 'group' => $group]);
    }

    /**
     * @return int|null The id of the group, null for none
     * @throws EditRefused
     */
    private static function group(mixed $sent): ?int {
        if ($sent === null || $sent === '' || $sent === 0 || $sent === '0') {
            return null;
        }
        if (( ! is_int($sent) && ! (is_string($sent) && ctype_digit($sent))) || (int) $sent < 0) {
            throw new EditRefused(EditRefusal::InvalidGroup);
        }
        try {
            return GameGroup::get((int) $sent)->id;
        } catch (ModelNotFoundException) {
            throw new EditRefused(EditRefusal::GroupNotFound);
        }
    }
}
