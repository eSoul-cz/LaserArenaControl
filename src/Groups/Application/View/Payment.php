<?php

declare(strict_types=1);

namespace App\Groups\Application\View;

/** One paid game of a person; without a code it is paid ahead and not used yet */
final readonly class Payment
{
    public function __construct(
        public int     $personId,
        public ?string $code,
    ) {
    }
}
