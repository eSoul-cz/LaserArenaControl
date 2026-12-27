<?php

declare(strict_types=1);

namespace App\Groups\Application\View;

/** A game of the group: stored, or on a console right now */
final readonly class GroupGame
{
    /**
     * @param list<Side>       $sides
     * @param list<GamePlayer> $players
     * @param list<int>        $otherGroups
     */
    public function __construct(
        public string  $code,
        public int     $number,
        public ?string $start,
        /** `loaded`, `playing` or `finished` */
        public string  $state,
        public string  $mode,
        public bool    $solo,
        public array   $sides,
        public array   $players,
        public array   $otherGroups,
    ) {
    }
}
