<?php

declare(strict_types=1);

namespace App\Groups\Domain;

use InvalidArgumentException;
use Random\Randomizer;

/**
 * Splits people into teams, at random or fair (the sums of strength as close as they can be).
 */
final readonly class DivideTeams
{
    public function __construct(
        private Randomizer $randomizer,
    ) {
    }

    /**
     * @param array<int,float> $strength Everybody of the group: strength by person id ({@see Strength::of()})
     * @param list<TeamState>  $teams    Teams that aren't retired, in their order. A paused team isn't touched.
     * @param int              $size     The most people in a team
     * @param bool             $fill     Fill the free places of the existing teams
     * @param bool             $create   Make new teams for who is left (with $who = All and no $fill: only new teams)
     * @param list<int>        $paused   People on a pause; they stay where they are
     *
     * @throws InvalidArgumentException $size below 1, or neither $fill nor $create
     */
    public function plan(
        array $strength,
        array $teams,
        DivideWho $who,
        int $size,
        bool $fill,
        bool $create,
        bool $fair,
        array $paused = [],
    ): DividePlan {
        throw new \LogicException('Not implemented.');
    }
}
