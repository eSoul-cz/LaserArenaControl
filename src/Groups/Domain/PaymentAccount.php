<?php

declare(strict_types=1);

namespace App\Groups\Domain;

/**
 * A person's games and payments.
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
