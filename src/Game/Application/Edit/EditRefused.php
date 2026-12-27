<?php

declare(strict_types=1);

namespace App\Game\Application\Edit;

use Lsr\Core\Requests\Enums\ErrorType;
use RuntimeException;

/**
 * A change of a stored game that is not made: the reason says why, and nothing of the game changes.
 */
final class EditRefused extends RuntimeException
{
    public readonly ErrorType $type;

    /** @param list<int|string> $params What the text of the reason names */
    public function __construct(public readonly EditRefusal $reason, array $params = []) {
        parent::__construct($reason->message($params));
        $this->type = $reason->type();
    }
}
