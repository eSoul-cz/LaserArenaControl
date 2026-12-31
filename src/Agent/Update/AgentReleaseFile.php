<?php

declare(strict_types=1);

namespace App\Agent\Update;

/**
 * One program of one release, its checksum verified.
 */
final readonly class AgentReleaseFile
{
    public function __construct(
        public string $version,
        public string $architecture,
        public string $path,
        public string $sha256,
        public int    $size,
    ) {
    }
}
