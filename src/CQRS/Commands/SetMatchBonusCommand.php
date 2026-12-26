<?php

declare(strict_types=1);

namespace App\CQRS\Commands;

use App\CQRS\CommandHandlers\SetMatchBonusCommandHandler;
use App\CQRS\CommandResponses\GameEditResponse;
use Lsr\CQRS\CommandInterface;

/**
 * Set the bonus points of the teams of a played tournament match.
 *
 * @implements CommandInterface<GameEditResponse>
 */
final readonly class SetMatchBonusCommand implements CommandInterface
{
    public function __construct(
        public int   $match,
        /** @var array<array-key,mixed> Points by tournament team, as they were sent */
        public array $bonus,
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getHandler(): string {
        return SetMatchBonusCommandHandler::class;
    }
}
