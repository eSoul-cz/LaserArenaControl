<?php

declare(strict_types=1);

namespace App\CQRS\Commands;

use App\CQRS\CommandHandlers\RecalculateStoredSkillCommandHandler;
use App\CQRS\CommandResponses\GameEditResponse;
use Lsr\CQRS\CommandInterface;

/**
 * Calculate the skill of a stored game of the unified tables again, as the import does.
 *
 * @implements CommandInterface<GameEditResponse>
 */
final readonly class RecalculateStoredSkillCommand implements CommandInterface
{
    public function __construct(
        public string $code,
        /** False for a calculation of many games: a game whose skill stays is left alone, and none is sent at once */
        public bool   $always = true,
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getHandler(): string {
        return RecalculateStoredSkillCommandHandler::class;
    }
}
