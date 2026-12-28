<?php

declare(strict_types=1);

namespace App\Groups\Domain;

/** A person's line of the ranking */
final readonly class RankedPerson
{
    public function __construct(
        public int    $place,
        public ?int   $personId,
        public string $name,
        public int    $skill,
        public int    $games,
    ) {
    }
}
