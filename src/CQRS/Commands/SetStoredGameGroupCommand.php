<?php

declare(strict_types=1);

namespace App\CQRS\Commands;

use App\CQRS\CommandHandlers\SetStoredGameGroupCommandHandler;
use App\CQRS\CommandResponses\GameEditResponse;
use Lsr\CQRS\CommandInterface;

/**
 * Put a stored game of the unified tables into a group, or take it out of its group.
 *
 * @implements CommandInterface<GameEditResponse>
 */
final readonly class SetStoredGameGroupCommand implements CommandInterface
{
    public function __construct(
        public string $code,
        /** The group as it was sent: a number, or 0 or nothing for no group */
        public mixed  $group,
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getHandler(): string {
        return SetStoredGameGroupCommandHandler::class;
    }
}
