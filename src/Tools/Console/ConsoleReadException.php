<?php

declare(strict_types=1);

namespace App\Tools\Console;

use RuntimeException;

/**
 * The program on the console PC did not give the console's styles.
 */
final class ConsoleReadException extends RuntimeException
{
}
