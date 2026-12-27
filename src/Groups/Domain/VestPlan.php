<?php

declare(strict_types=1);

namespace App\Groups\Domain;

/**
 * Who gets which vest: {@see VestFill::fill()}.
 */
final readonly class VestPlan
{
    /**
     * @param array<int,int>       $vests     Vest by person id
     * @param array<int,list<int>> $conflicts Vests more than one person wanted: vest => person ids, the first got it
     * @param list<int>            $unplaced  People for whom no vest was left
     */
    public function __construct(
        public array $vests,
        public array $conflicts = [],
        public array $unplaced = [],
    ) {
    }
}
