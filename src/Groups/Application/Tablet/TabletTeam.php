<?php

declare(strict_types=1);

namespace App\Groups\Application\Tablet;

use App\Groups\Application\View\Team;

/** A team on the tablet */
final readonly class TabletTeam
{
    /** @param list<int> $people */
    public function __construct(
        public int    $id,
        public string $name,
        public int    $color,
        public array  $people,
        public bool   $paused,
        public bool   $retired,
        public ?int   $continues,
        public int    $games,
        public int    $sort,
        public ?string $last,
    ) {
    }

    public static function of(Team $team): self {
        return new self(
            $team->id,
            $team->name,
            $team->color,
            $team->people,
            $team->paused,
            $team->retired,
            $team->continues,
            $team->games,
            $team->sort,
            $team->last,
        );
    }
}
