<?php

declare(strict_types=1);

namespace App\Groups\Domain;

/**
 * The teams after a division. Nothing is changed yet: apply `changed` and `created` through
 * {@see TeamChange::plan()} ($taken = all people of `created`).
 */
final readonly class DividePlan
{
    /**
     * @param array<int,list<int>> $changed Existing teams whose people change, by id; [] = nobody stays
     * @param list<list<int>>      $created The people of each new team
     * @param list<int>            $noRoom  People for whom there was no free place
     * @param list<int>            $paused  People left out because they (or their team) pause
     * @param list<int>            $removed Teams of `changed` that never played and are left with nobody: delete them
     */
    public function __construct(
        public array $changed,
        public array $created,
        public array $noRoom = [],
        public array $paused = [],
        public array $removed = [],
    ) {
    }
}
