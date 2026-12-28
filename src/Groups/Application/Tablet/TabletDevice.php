<?php

declare(strict_types=1);

namespace App\Groups\Application\Tablet;

/** What a device with a key is told when it asks what it shows */
final readonly class TabletDevice
{
    public function __construct(
        public string      $name,
        public ?TabletSent $sent,
    ) {
    }
}
