<?php

declare(strict_types=1);

namespace App\Groups\Domain;

/**
 * The rows one click adds and removes. Store the change to be able to take it back: apply {@see self::inverse()}.
 */
final readonly class PaymentChange
{
    /**
     * @param list<PaymentRow> $add
     * @param list<PaymentRow> $remove Each removes one row of the person with that code (or one prepaid row)
     */
    public function __construct(
        public array $add = [],
        public array $remove = [],
    ) {
    }

    public function inverse(): self {
        return new self($this->remove, $this->add);
    }

    public function isEmpty(): bool {
        return $this->add === [] && $this->remove === [];
    }
}
