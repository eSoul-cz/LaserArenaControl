<?php

declare(strict_types=1);

namespace App\Groups\Domain;

/** A team of the group, for the ranking */
final readonly class RankingTeam
{
    /**
     * @param array<int,string> $people    Name by person
     * @param int|null          $continues The team whose people changed into this one
     */
    public function __construct(
        public int    $id,
        public string $name,
        public int    $color,
        public array  $people,
        public ?int   $continues,
    ) {
    }
}
