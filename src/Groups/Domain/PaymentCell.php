<?php

declare(strict_types=1);

namespace App\Groups\Domain;

/**
 * A wish for one box of the payment table.
 */
final readonly class PaymentCell
{
    public function __construct(
        public int $personId,
        public string $code,
        public bool $paid,
    ) {
    }
}
