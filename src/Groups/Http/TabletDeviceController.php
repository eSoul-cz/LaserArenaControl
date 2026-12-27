<?php

declare(strict_types=1);

namespace App\Groups\Http;

use App\Groups\Application\GroupError;
use App\Groups\Application\Tablets;
use App\Groups\Domain\NameKey;
use Lsr\Core\Requests\Request;
use Psr\Http\Message\ResponseInterface;

/** A device that is a tablet: it takes a name once and asks what is sent to it */
class TabletDeviceController extends GroupController
{
    public function __construct(private readonly Tablets $tablets) {
    }

    public function register(Request $request): ResponseInterface {
        return $this->answer(function () use ($request): array {
            $name = $this->input($request)->text('name', NameKey::MAX_LENGTH)
                ?? throw GroupError::invalid(lang('Zadejte jméno tabletu.', context: 'groups'));

            return $this->tablets->register($name);
        });
    }

    public function device(Request $request): ResponseInterface {
        return $this->answer(function () use ($request): array {
            $tablet = $this->tablets->device($request->getHeaderLine('X-Tablet-Key'));

            return [
                'id'   => $tablet->id,
                'name' => $tablet->name,
                'sent' => $tablet->token === null
                    ? null
                    : ['groupId' => $tablet->groupId, 'revision' => $tablet->revision, 'token' => $tablet->token],
            ];
        });
    }
}
