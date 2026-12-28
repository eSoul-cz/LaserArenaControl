<?php

declare(strict_types=1);

namespace App\Groups\Application\Tablet;

/** LaserLiga's page of a game and its QR code */
final readonly class TabletGameLink
{
    public function __construct(
        public string $url,
        /** An SVG image */
        public string $qr,
    ) {
    }
}
