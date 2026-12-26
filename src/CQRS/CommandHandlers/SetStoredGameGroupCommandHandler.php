<?php

declare(strict_types=1);

namespace App\CQRS\CommandHandlers;

use App\CQRS\CommandResponses\GameEditResponse;
use App\CQRS\Commands\SetStoredGameGroupCommand;
use App\Game\Application\Edit\EditedGame;
use App\Game\Application\Edit\EditRefused;
use App\Game\Application\Edit\StoredGameEdits;
use App\Game\Application\Query\StoredGame;
use App\Models\GameGroup;
use Lsr\Core\Requests\Enums\ErrorType;
use Lsr\CQRS\CommandHandlerInterface;
use Lsr\CQRS\CommandInterface;
use Lsr\Orm\Exceptions\ModelNotFoundException;

final readonly class SetStoredGameGroupCommandHandler implements CommandHandlerInterface
{
    public function __construct(private StoredGameEdits $edits) {
    }

    /**
     * @param SetStoredGameGroupCommand $command
     */
    public function handle(CommandInterface $command): GameEditResponse {
        $group = null;
        try {
            $written = $this->edits->edit($command->code, static function (StoredGame $stored) use ($command, &$group): EditedGame {
                $group = self::group($command->group);
                $stored->game->groupId = $group;

                return new EditedGame($stored->game);
            });
        } catch (EditRefused $e) {
            return GameEditResponse::refused($e);
        }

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
            throw new EditRefused('Invalid group ID');
        }
        try {
            return GameGroup::get((int) $sent)->id;
        } catch (ModelNotFoundException) {
            throw new EditRefused('Group not found', ErrorType::NOT_FOUND);
        }
    }
}
