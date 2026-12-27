<?php

declare(strict_types=1);

namespace App\Groups\Domain;

/** A player of a finished game, for the ranking */
final readonly class RankingPlayer
{
    /**
     * @param string   $key      Who it is: the same in all games of one person
     * @param int|null $personId Null: a player of a group's game who is no person of the group yet
     */
    public function __construct(
        public string $key,
        public ?int   $personId,
        public string $name,
        public int    $skill,
        public int    $color,
        public int    $hits = 0,
        public int    $deaths = 0,
    ) {
    }
}
