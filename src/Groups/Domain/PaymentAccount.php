<?php

declare(strict_types=1);

namespace App\Groups\Domain;

/**
 * A person's games and payments.
 *
 * The code of a loaded or running game may be temporary (`<system>-loaded`, `<system>-playing`). A payment stored under
 * it would be lost at the import: store such a payment under an id the import rewrites, or not at all.
 */
final readonly class PaymentAccount
{
    /**
     * @param list<string>  $finished Codes of the person's finished games, oldest first
     * @param list<string>  $running  Codes of games that run or are loaded: not owed yet
     * @param list<?string> $payments The stored payments: a game code, or null for a prepaid game
     * @param bool          $free     A free person never owes
     */
    public function __construct(
        public int $personId,
        public array $finished = [],
        public array $running = [],
        public array $payments = [],
        public bool $free = false,
    ) {
    }
}
