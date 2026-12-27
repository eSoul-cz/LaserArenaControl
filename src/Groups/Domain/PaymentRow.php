<?php

declare(strict_types=1);

namespace App\Groups\Domain;

/**
 * One stored payment.
 */
final readonly class PaymentRow
{
    /**
     * @param string|null $code The paid game; null = a prepaid game
     */
    public function __construct(
        public int $personId,
        public ?string $code,
    ) {
    }
}
