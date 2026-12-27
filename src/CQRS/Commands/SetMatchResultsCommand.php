<?php

declare(strict_types=1);

namespace App\CQRS\Commands;

use App\CQRS\CommandHandlers\SetMatchResultsCommandHandler;
use App\CQRS\CommandResponses\GameEditResponse;
use Lsr\CQRS\CommandInterface;

/**
 * The staff corrects the score and points of the teams of a tournament match by hand.
 *
 * @implements CommandInterface<GameEditResponse>
 */
final readonly class SetMatchResultsCommand implements CommandInterface
{
    /**
     * @param array<int,array{score:int|null,points:int|null}> $results By the id of the team of the match
     */
    public function __construct(
        public int   $match,
        public array $results,
    ) {
    }

    public function getHandler(): string {
        return SetMatchResultsCommandHandler::class;
    }
}
