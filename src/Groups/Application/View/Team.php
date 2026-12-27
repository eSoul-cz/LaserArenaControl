<?php

declare(strict_types=1);

namespace App\Groups\Application\View;

final readonly class Team
{
    /**
     * @param list<int> $people
     */
    public function __construct(
        public int    $id,
        public string $name,
        public int    $color,
        public array  $people,
        public bool   $paused,
        public bool   $fixed,
        public bool   $retired,
        public ?int   $continues,
        public int    $games,
        public float  $strength,
        public int    $sort,
    ) {
    }
}
