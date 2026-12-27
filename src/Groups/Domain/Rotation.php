<?php

declare(strict_types=1);

namespace App\Groups\Domain;

use InvalidArgumentException;
use Random\Randomizer;

/**
 * Taking turns: everybody plays once before anybody plays again. Who is behind the newest round goes first, the choice
 * among equals is random; when too few wait, the rest is filled from the others, who move into the next round. Somebody
 * who comes late joins the present round and doesn't catch up.
 */
final readonly class Rotation
{
    public function __construct(
        private Randomizer $randomizer,
    ) {
    }

    /**
     * @param list<int>       $people Everybody of the group
     * @param list<list<int>> $games  The people of each game, oldest first: played and prepared, of any origin.
     *                                Ids not in $people don't count.
     */
    public static function state(array $people, array $games): RotationState {
        throw new \LogicException('Not implemented.');
    }

    /**
     * The next games, each counted before the following one is drawn.
     *
     * @param list<int>       $people
     * @param list<list<int>> $games
     * @param list<int>       $paused People left out; they keep their turn
     *
     * @return list<list<int>> $count games of min($size, people not paused) ids each
     *
     * @throws InvalidArgumentException $size or $count below 1, or nobody to draw from
     */
    public function generate(array $people, array $games, int $size, int $count, array $paused = []): array {
        throw new \LogicException('Not implemented.');
    }
}
