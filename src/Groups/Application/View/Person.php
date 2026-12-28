<?php

declare(strict_types=1);

namespace App\Groups\Application\View;

final readonly class Person
{
    /**
     * @param list<int> $similarTo
     */
    public function __construct(
        public int     $id,
        public string  $name,
        public ?string $label,
        public string  $displayName,
        public ?string $code,
        public ?int    $stars,
        public ?int    $preferredVest,
        public bool    $paused,
        public bool    $free,
        public ?int    $teamId,
        /** `staff`, `tablet` or `phone` */
        public string  $addedBy,
        public int     $played,
        public int     $queued,
        public bool    $playing,
        public ?float  $averageSkill,
        /** For calculations only, never shown beside a person */
        public float   $strength,
        public bool    $onTurn,
        /** Of the played and running games */
        public ?int    $round,
        /** Start of their last played or running game */
        public ?string $last,
        public int     $owed,
        public int     $prepaid,
        public array   $similarTo,
    ) {
    }
}
