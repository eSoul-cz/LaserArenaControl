<?php

declare(strict_types=1);

namespace App\Groups\Domain;

use InvalidArgumentException;

/**
 * The ways of marking games as paid. Each answers with the rows to add and remove.
 */
final class Payments
{
    /**
     * Single boxes. After it, the box is as asked: an unticked game takes the person's unused prepaid games with it,
     * which would pay it again at once.
     *
     * @param array<int,PaymentAccount> $accounts By person id
     * @param list<PaymentCell>         $cells
     *
     * @throws InvalidArgumentException A cell of a person without an account, or of a game the person didn't play
     */
    public static function cells(array $accounts, array $cells): PaymentChange {
        throw new \LogicException('Not implemented.');
    }

    /**
     * Everything one person owes.
     */
    public static function person(PaymentAccount $account): PaymentChange {
        throw new \LogicException('Not implemented.');
    }

    /**
     * A whole game: everybody in it who hasn't paid it (free people are left out).
     *
     * @param iterable<PaymentAccount> $accounts
     */
    public static function game(iterable $accounts, string $code): PaymentChange {
        throw new \LogicException('Not implemented.');
    }

    /**
     * "N games for everybody": tops each person up to N paid games, so a second click changes nothing. What isn't played
     * yet stays prepaid.
     *
     * @param iterable<PaymentAccount> $accounts
     *
     * @throws InvalidArgumentException $games below 1
     */
    public static function everybody(iterable $accounts, int $games): PaymentChange {
        throw new \LogicException('Not implemented.');
    }
}
