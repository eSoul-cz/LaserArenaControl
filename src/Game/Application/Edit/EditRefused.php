<?php

declare(strict_types=1);

namespace App\Game\Application\Edit;

use Lsr\Core\Requests\Enums\ErrorType;
use RuntimeException;

/**
 * A change of a stored game that is not made: the message says why, and nothing of the game changes.
 */
final class EditRefused extends RuntimeException
{
    public function __construct(string $message, public readonly ErrorType $type = ErrorType::VALIDATION) {
        parent::__construct($message);
    }
}
