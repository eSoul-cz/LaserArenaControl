<?php

declare(strict_types=1);

namespace App\Tools\Console;

use RuntimeException;

/**
 * The console is loading, playing or downloading, or a write into it is under way.
 */
final class ConsoleBusyException extends RuntimeException
{
}
