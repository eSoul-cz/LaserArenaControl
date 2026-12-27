<?php

declare(strict_types=1);

namespace App\CQRS\Commands;

use App\CQRS\CommandHandlers\RecalculateStoredScoresCommandHandler;
use App\CQRS\CommandResponses\GameEditResponse;
use Lsr\CQRS\CommandInterface;

/**
 * Count the scores of a stored game of the unified tables again.
 *
 * @implements CommandInterface<GameEditResponse>
 */
final readonly class RecalculateStoredScoresCommand implements CommandInterface
{
    public function __construct(
        public string $code,
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getHandler(): string {
        return RecalculateStoredScoresCommandHandler::class;
    }
}
