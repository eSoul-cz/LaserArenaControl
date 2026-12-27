<?php

declare(strict_types=1);

namespace App\Groups\Domain;

/** A finished game, for the ranking */
final readonly class RankingGame
{
    /**
     * @param list<RankingPlayer> $players Those who are ranked
     * @param list<RankingSide>   $sides
     * @param int|null            $lives   Lives of a player, only in Counter Strike: its winner is decided by them
     */
    public function __construct(
        public bool  $solo,
        public array $players,
        public array $sides,
        public ?int  $lives = null,
    ) {
    }
}
