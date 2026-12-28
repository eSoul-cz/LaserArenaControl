<?php

declare(strict_types=1);

namespace App\Groups\Http;

use App\Groups\Application\GroupError;
use Closure;
use Lsr\Core\Controllers\Controller;
use Lsr\Core\Requests\Dto\ErrorResponse;
use Lsr\Core\Requests\Enums\ErrorType;
use Lsr\Core\Requests\Request;
use Psr\Http\Message\ResponseInterface;

/** The answers of the group endpoints: what was asked for, or why not with its `reason` */
abstract class GroupController extends Controller
{
    protected function answer(Closure $action): ResponseInterface {
        try {
            return $this->respond($action());
        } catch (GroupError $e) {
            return $this->respond(
                new ErrorResponse(
                    $e->getMessage(),
                    match ($e->status) {
                        401     => ErrorType::ACCESS,
                        404     => ErrorType::NOT_FOUND,
                        default => ErrorType::VALIDATION,
                    },
                    values: ['reason' => $e->reason, ...$e->data],
                ),
                $e->status,
            );
        }
    }

    protected function input(Request $request): Input {
        $body = $request->getParsedBody();

        return new Input(is_object($body) ? get_object_vars($body) : $body ?? []);
    }
}
