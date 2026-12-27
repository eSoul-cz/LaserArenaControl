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
        throw new \LogicException('Not implemented.');
    }
}
