<?php

declare(strict_types=1);

namespace App\Groups\Application\View;

/** A customers' tablet as the staff see it */
final readonly class Tablet
{
    public function __construct(
        public int     $id,
        public string  $name,
        /** The group it shows; null: the public page */
        public ?int    $groupId,
        public ?string $groupName,
        public string  $lastSeen,
        public bool    $online,
    ) {
    }
}
