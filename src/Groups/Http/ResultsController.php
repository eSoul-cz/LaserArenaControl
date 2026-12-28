<?php

declare(strict_types=1);

namespace App\Groups\Http;

use App\Groups\Application\Results;
use Lsr\Core\Requests\Request;
use Psr\Http\Message\ResponseInterface;

class ResultsController extends GroupController
{
    public function __construct(private readonly Results $results) {
    }

    public function assign(int $groupId, string $code, Request $request): ResponseInterface {
        return $this->answer(function () use ($groupId, $code, $request) {
            $assignments = [];
            foreach ($this->input($request)->items('assignments', 64) as $assignment) {
                $assignments[$assignment->requiredInt('vest', 1, 255)] = $assignment->int('personId');
            }

            return $this->results->assign($groupId, $code, $assignments);
        });
    }
}
