<?php

declare(strict_types=1);

namespace App\Groups\Application\View;

final readonly class GamePlayer
{
    public function __construct(
        public int    $vest,
        public string $name,
        public ?int   $personId,
        public int    $color,
        public ?int   $score,
        public ?int   $skill,
        public ?int   $position,
    ) {
    }
}
