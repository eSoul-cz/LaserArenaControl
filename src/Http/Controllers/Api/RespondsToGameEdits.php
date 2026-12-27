<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\CQRS\CommandResponses\GameEditResponse;
use Lsr\Core\Requests\Dto\ErrorResponse;
use Lsr\Core\Requests\Dto\SuccessResponse;
use Lsr\Core\Requests\Enums\ErrorType;
use Psr\Http\Message\ResponseInterface;

/**
 * The answer of a change of a stored game: what was done, or why it was not.
 */
trait RespondsToGameEdits
{
    private function respondEdit(GameEditResponse $edit): ResponseInterface {
        if ($edit->success) {
            return $this->respond(new SuccessResponse($edit->message, values: $edit->values));
        }
        $error = $edit->error ?? ErrorType::VALIDATION;

        return $this->respond(new ErrorResponse($edit->message, $error, values: $edit->values), $error->httpCode());
    }
}
