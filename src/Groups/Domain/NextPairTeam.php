<?php

declare(strict_types=1);

namespace App\Groups\Domain;

/**
 * A team that can be suggested for the next game.
 */
final readonly class NextPairTeam
{
    /**
     * @param int  $waitingMinutes The shortest wait among its people who don't pause: minutes since their last game
     *                             ended (0 while they play; since the group was made if they haven't played)
     * @param bool $paused         The team pauses, or nobody of it is here
     */
    public function __construct(
        public int $id,
        public int $waitingMinutes,
        public bool $paused = false,
    ) {
    }
}
