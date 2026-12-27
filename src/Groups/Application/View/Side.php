<?php

declare(strict_types=1);

namespace App\Groups\Application\View;

final readonly class Side
{
    public function __construct(
        public int    $color,
        public string $name,
        public ?int   $teamId,
        public ?int   $score,
        public ?int   $position,
    ) {
    }
}
