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
        /** @var array<int,list<?string>> $rows The rows as they will be, by person */
        $rows = [];
        foreach ($cells as $cell) {
            $account = $accounts[$cell->personId] ?? null;
            if ($account === null || ! in_array($cell->code, [...$account->finished, ...$account->running], true)) {
                throw new InvalidArgumentException('No such person in that game.');
            }
            $rows[$cell->personId] ??= $account->payments;
            $now = self::withPayments($account, $rows[$cell->personId]);
            if (in_array($cell->code, Owed::of($now)->paid, true) === $cell->paid) {
                continue;
            }
            $rows[$cell->personId] = $cell->paid
                ? [...$rows[$cell->personId], $cell->code]
                : self::unpay($now, $cell->code);
        }
        $add = $remove = [];
        foreach ($rows as $person => $after) {
            $before = $accounts[$person]->payments;
            array_push($add, ...self::missing($person, $after, $before));
            array_push($remove, ...self::missing($person, $before, $after));
        }
        return new PaymentChange($add, $remove);
    }

    /**
     * Everything one person owes.
     */
    public static function person(PaymentAccount $account): PaymentChange {
        return new PaymentChange(array_map(
            static fn (string $code): PaymentRow => new PaymentRow($account->personId, $code),
            Owed::of($account)->owed,
        ));
    }

    /**
     * A whole game: everybody in it who hasn't paid it (free people are left out).
     *
     * @param iterable<PaymentAccount> $accounts
     */
    public static function game(iterable $accounts, string $code): PaymentChange {
        $add = [];
        foreach ($accounts as $account) {
            if (
                ! $account->free
                && in_array($code, [...$account->finished, ...$account->running], true)
                && ! in_array($code, Owed::of($account)->paid, true)
            ) {
                $add[] = new PaymentRow($account->personId, $code);
            }
        }
        return new PaymentChange($add);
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
        if ($games < 1) {
            throw new InvalidArgumentException('At least one game.');
        }
        $add = [];
        foreach ($accounts as $account) {
            $missing = $account->free ? 0 : $games - count($account->payments);
            if ($missing < 1) {
                continue;
            }
            // What is owed gets its own rows, the rest stays prepaid.
            $codes = array_slice(Owed::of($account)->owed, 0, $missing);
            foreach ([...$codes, ...array_fill(0, $missing - count($codes), null)] as $code) {
                $add[] = new PaymentRow($account->personId, $code);
            }
        }
        return new PaymentChange($add);
    }

    /**
     * The rows with a paid game unpaid. When prepaid games would pay it again, they all go; every other game that was
     * paid stays paid, by a row of its own.
     *
     * @return list<?string>
     */
    private static function unpay(PaymentAccount $account, string $code): array {
        $rows = array_values(array_filter($account->payments, static fn (?string $row): bool => $row !== $code));
        if ( ! in_array($code, Owed::of(self::withPayments($account, $rows))->paid, true)) {
            return $rows;
        }
        $own = [...$account->finished, ...$account->running];
        // What was paid is taken from before the untick: without the game's row the prepaid games have already moved.
        return array_values(array_filter(
            [...$rows, ...array_diff(Owed::of($account)->paid, $rows, [$code])],
            static fn (?string $row): bool => $row !== null && in_array($row, $own, true),
        ));
    }

    /**
     * @param list<?string> $payments
     */
    private static function withPayments(PaymentAccount $account, array $payments): PaymentAccount {
        return new PaymentAccount($account->personId, $account->finished, $account->running, $payments, $account->free);
    }

    /**
     * The rows of $rows that $other doesn't have. No game is paid twice, and the prepaid rows are only ever all kept or
     * all removed, so their number needs no counting.
     *
     * @param list<?string> $rows
     * @param list<?string> $other
     *
     * @return list<PaymentRow>
     */
    private static function missing(int $person, array $rows, array $other): array {
        $missing = [];
        foreach ($rows as $code) {
            if ( ! in_array($code, $other, true)) {
                $missing[] = new PaymentRow($person, $code);
            }
        }
        return $missing;
    }
}
