<?php

declare(strict_types=1);

namespace App\Tools\GameLoading\Setup;

use RuntimeException;

/**
 * The game was changed by hand, but the console cannot be given the changes now. Nothing was loaded: the staff decide
 * about the plain style ({@see \App\Tools\Console\Setup\FallbackBuilder}).
 */
final class SetupRefused extends RuntimeException
{
    /**
     * @param array<string, mixed> $fallback
     */
    public function __construct(string $message, public readonly array $fallback) {
        parent::__construct($message);
    }
}
