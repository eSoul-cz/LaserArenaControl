<?php

declare(strict_types=1);

namespace App\Groups\Domain;

/**
 * A person's games and payments.
 *
 * A loaded or running game has no code of its own yet: it is named here by its load, and the import renames what was
 * paid under that to the code of the result.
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
