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
        $own = array_fill_keys([...$account->finished, ...$account->running], true);
        $paid = [];
        $prepaid = 0;
        foreach ($account->payments as $code) {
            if ($code !== null && isset($own[$code])) {
                $paid[$code] = true;
            } else {
                $prepaid++;
            }
        }
        $owed = [];
        if ( ! $account->free) {
            foreach ($account->finished as $code) {
                if (isset($paid[$code])) {
                    continue;
                }
                if ($prepaid > 0) {
                    $paid[$code] = true;
                    $prepaid--;
                } else {
                    $owed[] = $code;
                }
            }
        }
        // A game paid ahead pays a running one too, once nothing played is owed: otherwise its box would stay empty
        // after the click and the next one would pay it again
        foreach ($account->running as $code) {
            if ($prepaid > 0 && ! isset($paid[$code])) {
                $paid[$code] = true;
                $prepaid--;
            }
        }
        $all = [...$account->finished, ...$account->running];
        return new Standing(
            array_values(array_filter($all, static fn (string $code): bool => isset($paid[$code]))),
            $owed,
            $prepaid,
        );
    }
}
