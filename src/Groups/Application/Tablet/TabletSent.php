<?php

declare(strict_types=1);

namespace App\Groups\Application\Tablet;

/** The group a device was sent: the token that opens it */
final readonly class TabletSent
{
    public function __construct(
        public int    $groupId,
        public int    $revision,
        public string $token,
    ) {
    }
}
