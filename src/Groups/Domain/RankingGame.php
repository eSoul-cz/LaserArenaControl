<?php

declare(strict_types=1);

namespace App\Groups\Domain;

/** A finished game, for the ranking */
final readonly class RankingGame
{
    /**
     * @param list<RankingPlayer> $players Those who are ranked
     * @param list<RankingSide>   $sides
     * @param int|null            $winner  Colour of the winning team as the game's mode decides it from the whole game,
     *                                     null for a draw
     */
    public function __construct(
        public bool   $solo,
        public array  $players,
        public array  $sides,
        public ?int   $winner = null,
        public string $code = '',
    ) {
    }
}
