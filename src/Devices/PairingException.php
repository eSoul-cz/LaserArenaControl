<?php

declare(strict_types=1);

namespace App\Devices;

use RuntimeException;

/**
 * A pairing file cannot be made; the message is for the person in the settings.
 */
class PairingException extends RuntimeException
{
}
