<?php

declare(strict_types=1);

namespace App\Devices;

/**
 * What the person downloads to connect a console PC. It holds the only copy of the device's token.
 */
final readonly class PairingDownload
{
    public function __construct(
        public string $fileName,
        public string $contentType,
        public string $content,
    ) {
    }
}
