<?php

declare(strict_types=1);

namespace App\CQRS\Commands;

use App\CQRS\CommandHandlers\ChangeStoredGameModeCommandHandler;
use App\CQRS\CommandResponses\GameEditResponse;
use Lsr\CQRS\CommandInterface;

/**
 * Give a stored game of the unified tables another mode.
 *
 * @implements CommandInterface<GameEditResponse>
 */
final readonly class ChangeStoredGameModeCommand implements CommandInterface
{
    public function __construct(
        public string $code,
        /** The legacy mode number as it was sent */
        public mixed  $mode,
        /** Only name the mode of a game that has none: its scores are the console's, and it is not sent at once */
        public bool   $nameOnly = false,
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getHandler(): string {
        return ChangeStoredGameModeCommandHandler::class;
    }
}
