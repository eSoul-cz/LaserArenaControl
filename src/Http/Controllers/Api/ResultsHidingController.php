<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Gate\Hiding\HidingMode;
use App\Gate\Hiding\HidingState;
use App\Gate\Hiding\ResultsHiding;
use Lsr\Core\Controllers\ApiController;
use Lsr\Core\Requests\Dto\ErrorResponse;
use Lsr\Core\Requests\Enums\ErrorType;
use Lsr\Core\Requests\Request;
use Psr\Http\Message\ResponseInterface;

/**
 * The gate's switch to hide results, as the new game page sets it. Every answer is the switch's status after the request.
 */
class ResultsHidingController extends ApiController
{
    public function __construct(private readonly ResultsHiding $hiding) {
    }

    public function status(): ResponseInterface {
        return $this->respond($this->hiding->status());
    }

    public function hide(Request $request): ResponseInterface {
        $name = $request->getPost('mode', '');
        $mode = is_string($name) ? HidingMode::tryFrom($name) : null;
        if ($mode === null) {
            return $this->invalid('Unknown mode');
        }
        $value = (int) $request->getPost('value', 0);
        $max = match ($mode) {
            HidingMode::OPEN    => null,
            HidingMode::GAMES   => HidingState::MAX_GAMES,
            HidingMode::MINUTES => HidingState::MAX_MINUTES,
        };
        if ($max !== null && ($value < 1 || $value > $max)) {
            return $this->invalid('The value must be from 1 to ' . $max);
        }
        return $this->respond($this->hiding->hide($mode, $value));
    }

    public function show(): ResponseInterface {
        $this->hiding->show();
        return $this->respond($this->hiding->status());
    }

    public function announce(): ResponseInterface {
        if ( ! $this->hiding->announce()) {
            return $this->respond(
                new ErrorResponse('No game has been finished yet.', ErrorType::NOT_FOUND),
                404,
            );
        }
        return $this->respond($this->hiding->status());
    }

    private function invalid(string $message): ResponseInterface {
        return $this->respond(new ErrorResponse($message, ErrorType::VALIDATION), 400);
    }
}
