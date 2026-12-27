<?php

declare(strict_types=1);

namespace App\Groups\Domain;

/**
 * The turns of a group after its games. Never stored: derived by {@see Rotation::state()}.
 */
final readonly class RotationState
{
    /**
     * @param int                  $round  The newest round somebody is in; 0 before the first game
     * @param array<int,int|null>  $rounds The round each person is in, by id; null before their first game
     * @param array<int,int<0,max>> $played Games (played and prepared) of each person, by id
     */
    public function __construct(
        public int $round,
        public array $rounds,
        public array $played,
    ) {
    }

    /**
     * Waiting for a turn: not yet in the newest round.
     */
    public function onTurn(int $person): bool {
        $round = $this->rounds[$person] ?? null;
        return $round === null || $round < $this->round;
    }
}
