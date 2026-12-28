<?php

declare(strict_types=1);

namespace App\Groups\Http;

use App\Groups\Application\GroupError;
use App\Groups\Application\Tablet\TabletDevice;
use App\Groups\Application\Tablet\TabletRegistered;
use App\Groups\Application\Tablet\TabletSent;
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
        return $this->answer(function () use ($request): TabletRegistered {
            $name = $this->input($request)->text('name', NameKey::MAX_LENGTH)
                ?? throw GroupError::invalid(lang('Zadejte jméno tabletu.', context: 'groups'));
            $registered = $this->tablets->register($name);

            return new TabletRegistered($registered['name'], $registered['key']);
        });
    }

    public function device(Request $request): ResponseInterface {
        return $this->answer(function () use ($request): TabletDevice {
            $tablet = $this->tablets->device($request->getHeaderLine('X-Tablet-Key'));

            return new TabletDevice(
                $tablet->name,
                $tablet->token === null || $tablet->groupId === null
                    ? null
                    : new TabletSent($tablet->groupId, $tablet->revision, $tablet->token),
            );
        });
    }
}
