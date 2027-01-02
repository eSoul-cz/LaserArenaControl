<?php

declare(strict_types=1);

namespace App\Tools\Console;

use RuntimeException;

/**
 * The program on the console PC does not drive this console, or does not announce that it can do this.
 */
final class ConsoleUnsupportedException extends RuntimeException
{
}
