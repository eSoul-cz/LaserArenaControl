<?php

declare(strict_types=1);

namespace App\Groups\Application\Tablet;

use App\Groups\Application\View\GroupGame;
use App\Groups\Application\View\Side;

/** A game of the group on the tablet: running, loaded or finished with its results */
final readonly class TabletGame
{
    /**
     * @param list<array{name:string,score:int|null}> $sides
     * @param list<TabletGamePlayer>                  $players
     */
    public function __construct(
        public string  $code,
        public int     $number,
        public ?string $start,
        public string  $state,
        public string  $mode,
        public bool    $solo,
        public array   $sides,
        public array   $players,
    ) {
    }

    public static function of(GroupGame $game): self {
        return new self(
            $game->code,
            $game->number,
            $game->start,
            $game->state,
            $game->mode,
            $game->solo,
            array_map(static fn (Side $side): array => ['name' => $side->name, 'score' => $side->score], $game->sides),
            array_map(TabletGamePlayer::of(...), $game->players),
        );
    }
}
