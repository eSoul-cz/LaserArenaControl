<?php

declare(strict_types=1);

namespace App\Groups\Http;

use App\Groups\Application\Tablets;
use Lsr\Core\Requests\Request;
use Psr\Http\Message\ResponseInterface;

/** The operator's side of the customers' tablets: which there are, what they show, sending a group and taking it back */
class TabletsController extends GroupController
{
    public function __construct(private readonly Tablets $tablets) {
    }

    public function list(): ResponseInterface {
        return $this->answer(fn () => ['tablets' => $this->tablets->all()]);
    }

    public function send(int $groupId, Request $request): ResponseInterface {
        return $this->answer(function () use ($groupId, $request): array {
            $this->tablets->send($groupId, $this->input($request)->requiredInt('tabletId'));

            return ['tablets' => $this->tablets->all()];
        });
    }

    public function takeBack(int $tabletId): ResponseInterface {
        return $this->answer(function () use ($tabletId): array {
            $this->tablets->takeBack($tabletId);

            return ['tablets' => $this->tablets->all()];
        });
    }

    public function forget(int $tabletId): ResponseInterface {
        return $this->answer(function () use ($tabletId): array {
            $this->tablets->forget($tabletId);

            return ['tablets' => $this->tablets->all()];
        });
    }
}
