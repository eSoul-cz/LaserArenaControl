<?php

declare(strict_types=1);

namespace App\Groups\Application\Tablet;

use App\Groups\Application\View\QueuedGame;

/** A prepared game in the group's line on the tablet; `addedBy` says which the tablet may remove */
final readonly class TabletQueued
{
    /** @param list<array{color:int,teamId:int|null,people:list<int>}> $sides */
    public function __construct(
        public int    $id,
        public int    $sort,
        public string $addedBy,
        public bool   $solo,
        public array  $sides,
    ) {
    }

    public static function of(QueuedGame $game): self {
        return new self(
            $game->id,
            $game->sort,
            $game->addedBy,
            $game->solo,
            array_map(
                static fn (array $side): array => ['color' => $side['color'], 'teamId' => $side['teamId'], 'people' => $side['people']],
                $game->sides,
            ),
        );
    }
}
