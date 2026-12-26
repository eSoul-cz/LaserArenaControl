<?php

declare(strict_types=1);

namespace App\CQRS\CommandHandlers;

use App\CQRS\Commands\SendStoredGameCommand;
use App\Services\LaserLiga\StoredGameSender;
use Lsr\CQRS\CommandHandlerInterface;
use Lsr\CQRS\CommandInterface;
use Throwable;

final readonly class SendStoredGameCommandHandler implements CommandHandlerInterface
{
    public function __construct(private StoredGameSender $sender) {
    }

    /**
     * @param SendStoredGameCommand $command
     */
    public function handle(CommandInterface $command): bool {
        try {
            return $this->sender->resend($command->code);
        } catch (Throwable) {
            // The game stays unsent, the next synchronisation sends it
            return false;
        }
    }
}
