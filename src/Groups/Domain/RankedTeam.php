<?php

declare(strict_types=1);

namespace App\Groups\Domain;

/** A team's line of the ranking */
final readonly class RankedTeam
{
    /**
     * @param int|null                           $teamId Null for people who played together and are no team of the group
     * @param list<string>                       $people Their names
     * @param list<array{code:string,color:int}> $sides  The sides of the games the line counts
     */
    public function __construct(
        public int    $place,
        public ?int   $teamId,
        public string $name,
        public int    $color,
        public array  $people,
        public int    $points,
        public int    $wins,
        public int    $draws,
        public int    $losses,
        public int    $score,
        public int    $games,
        public array  $sides = [],
    ) {
    }
}
