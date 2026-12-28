<?php

declare(strict_types=1);

namespace App\Groups\Http;

use App\Groups\Application\PhoneJoin;
use Psr\Http\Message\ResponseInterface;

/** The "QR kód" of a group's header: opens the code when there is none, and says whether it works */
class JoinController extends GroupController
{
    public function __construct(private readonly PhoneJoin $phones) {
    }

    public function open(int $groupId): ResponseInterface {
        return $this->answer(fn () => PhoneCode::of($this->phones->open($groupId)));
    }
}
