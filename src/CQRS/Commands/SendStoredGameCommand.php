<?php

declare(strict_types=1);

namespace App\CQRS\Commands;

use App\CQRS\CommandHandlers\SendStoredGameCommandHandler;
use Lsr\CQRS\CommandInterface;

/**
 * Send a stored game of the unified tables to LaserLiga again, in the jobs queue.
 *
 * @implements CommandInterface<bool>
 */
final readonly class SendStoredGameCommand implements CommandInterface
{
    public function __construct(
        public string $code,
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getHandler(): string {
        return SendStoredGameCommandHandler::class;
    }
}
