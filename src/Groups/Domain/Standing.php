<?php

declare(strict_types=1);

namespace App\Groups\Domain;

/**
 * Where a person stands with paying: {@see Owed::of()}.
 */
final readonly class Standing
{
    /**
     * @param list<string> $paid    Codes of the games that are paid, by a payment of their own or by a prepaid game
     * @param list<string> $owed    Finished games still to be paid, oldest first
     * @param int          $prepaid Prepaid games not used yet
     */
    public function __construct(
        public array $paid,
        public array $owed,
        public int $prepaid,
    ) {
    }
}
