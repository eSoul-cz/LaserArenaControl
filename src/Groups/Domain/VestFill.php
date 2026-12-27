<?php

declare(strict_types=1);

namespace App\Groups\Domain;

/**
 * People onto vests: preferred vests first, everybody else gets the free vests in order. Out-of-order and occupied vests
 * are skipped.
 */
final class VestFill
{
    /**
     * @param array<int,int|null> $people     Preferred vest (or null) by person id, in the order they get vests
     * @param list<int>           $vests      The arena's vest numbers, in order
     * @param list<int>           $outOfOrder
     * @param list<int>           $occupied
     * @param bool                $respect    The switch "respect the preferred vest"
     */
    public static function fill(array $people, array $vests, array $outOfOrder = [], array $occupied = [], bool $respect = true): VestPlan {
        $free = array_fill_keys(array_diff($vests, $outOfOrder, $occupied), true);
        $given = $wanted = [];
        if ($respect) {
            foreach ($people as $person => $vest) {
                if ($vest === null) {
                    continue;
                }
                if (isset($wanted[$vest])) {
                    $wanted[$vest][] = $person;
                } elseif (isset($free[$vest])) {
                    $wanted[$vest] = [$person];
                    $given[$person] = $vest;
                    unset($free[$vest]);
                }
            }
        }
        $plan = $unplaced = [];
        foreach ($people as $person => $preferred) {
            $vest = $given[$person] ?? array_key_first($free);
            if ($vest === null) {
                $unplaced[] = $person;
                continue;
            }
            $plan[$person] = $vest;
            unset($free[$vest]);
        }
        return new VestPlan($plan, array_filter($wanted, static fn (array $who): bool => count($who) > 1), $unplaced);
    }
}
