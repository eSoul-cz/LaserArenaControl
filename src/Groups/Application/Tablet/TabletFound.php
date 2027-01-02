<?php

declare(strict_types=1);

namespace App\Groups\Application\Tablet;

/** A registered player offered on the tablet while a name is typed: the nickname, never the account behind it */
final readonly class TabletFound
{
    public function __construct(
        public string $nickname,
        /** An opaque reference to the account, to be sent back when the player is added */
        public string $account,
        /** A part of the account's e-mail, only when another offered account has the same name */
        public ?string $email = null,
    ) {
    }
}
