<?php

declare(strict_types=1);

namespace App\CQRS\Commands;

use App\CQRS\CommandHandlers\ResetMatchCommandHandler;
use App\CQRS\CommandResponses\GameEditResponse;
use Lsr\CQRS\CommandInterface;

/**
 * Take the result of a tournament match back, so that it can be played again.
 *
 * @implements CommandInterface<GameEditResponse>
 */
final readonly class ResetMatchCommand implements CommandInterface
{
    public function __construct(
        public int $match,
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getHandler(): string {
        return ResetMatchCommandHandler::class;
    }
}
