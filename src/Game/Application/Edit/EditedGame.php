<?php

declare(strict_types=1);

namespace App\Game\Application\Edit;

use App\Competition\Models\Game as TournamentGame;
use Lsr\LgDomain\Game\Game;

/**
 * A stored game as a change leaves it.
 */
final readonly class EditedGame
{
    public function __construct(
        public Game $game,
        /** The legacy mode number to store, when the change sets one */
        public ?int $modeNumber = null,
        /** Whether the results changed, so that the tournament match of the game takes them */
        public bool $matchResults = false,
        /** A match the change wrote itself */
        public ?TournamentGame $match = null,
    ) {
    }
}
