<?php

declare(strict_types=1);

namespace App\CQRS\Commands;

use App\CQRS\CommandHandlers\PairStoredMatchCommandHandler;
use App\CQRS\CommandResponses\GameEditResponse;
use Lsr\CQRS\CommandInterface;

/**
 * Pair a stored game of the unified tables with a tournament match by hand.
 *
 * @implements CommandInterface<GameEditResponse>
 */
final readonly class PairStoredMatchCommand implements CommandInterface
{
    public function __construct(
        public int    $tournament,
        public string $code,
        public int    $match,
        /** @var array<array-key,mixed> Tournament match team by team of the game */
        public array  $teams,
        /** @var array<array-key,mixed> Score by team of the game */
        public array  $scores,
        /** @var array<array-key,mixed> Position by team of the game */
        public array  $positions,
        /** @var array<array-key,mixed> Tournament player by player of the game */
        public array  $players,
        public bool   $overwrite = false,
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getHandler(): string {
        return PairStoredMatchCommandHandler::class;
    }
}
