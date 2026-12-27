<?php

declare(strict_types=1);

namespace App\CQRS\CommandResponses;

use App\Game\Application\Edit\EditRefused;
use Lsr\Core\Requests\Enums\ErrorType;

/**
 * Whether a change of a stored game was made, and when not, why.
 */
final readonly class GameEditResponse
{
    /**
     * @param array<string,mixed> $values What the change answers besides
     */
    public function __construct(
        public bool       $success = true,
        public string     $message = '',
        public ?ErrorType $error = null,
        public array      $values = [],
        /** Whether the game was written; false for a change that had nothing to change */
        public bool       $changed = true,
    ) {
    }

    public static function refused(EditRefused $refusal): self {
        return new self(false, $refusal->getMessage(), $refusal->type, ['reason' => $refusal->reason->value], changed: false);
    }
}
