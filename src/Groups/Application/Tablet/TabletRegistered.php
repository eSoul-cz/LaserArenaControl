<?php

declare(strict_types=1);

namespace App\Groups\Application\Tablet;

/** What a device is told once, when it takes its name */
final readonly class TabletRegistered
{
    public function __construct(
        public string $name,
        public string $key,
    ) {
    }
}
