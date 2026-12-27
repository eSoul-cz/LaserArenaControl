<?php

declare(strict_types=1);

namespace App\Groups\Domain;

/**
 * Which games are paid. A payment with a code pays that game; prepaid games (and payments of games the person turned
 * out not to have played) pay the other finished games, oldest first.
 */
final class Owed
{
    public static function of(PaymentAccount $account): Standing {
        throw new \LogicException('Not implemented.');
    }
}
