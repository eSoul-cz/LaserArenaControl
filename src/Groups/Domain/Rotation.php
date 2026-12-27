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
        $rounds = array_fill_keys($people, null);
        $played = array_fill_keys($people, 0);
        $round = 0;
        foreach ($games as $game) {
            self::play($game, $rounds, $played, $round);
        }
        return new RotationState($round, $rounds, $played);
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
        $available = array_values(array_diff($people, $paused));
        if ($size < 1 || $count < 1 || $available === []) {
            throw new InvalidArgumentException('A game needs a size, a count and somebody to play it.');
        }
        $state = self::state($people, $games);
        $rounds = $state->rounds;
        $played = $state->played;
        $round = $state->round;
        $drawn = [];
        for ($i = 0; $i < $count; $i++) {
            $waiting = $others = [];
            foreach ($available as $person) {
                if ($rounds[$person] === null || $rounds[$person] < $round) {
                    $waiting[] = $person;
                } else {
                    $others[] = $person;
                }
            }
            $game = array_slice(
                [
                    ...array_values($this->randomizer->shuffleArray($waiting)),
                    ...array_values($this->randomizer->shuffleArray($others)),
                ],
                0,
                $size,
            );
            self::play($game, $rounds, $played, $round);
            $drawn[] = $game;
        }
        return $drawn;
    }

    /**
     * Count one game: who never played or was behind is now in the newest round, who was in it already is one further.
     *
     * @param list<int>            $game
     * @param array<int,int|null>  $rounds
     * @param array<int,int<0,max>> $played
     */
    private static function play(array $game, array &$rounds, array &$played, int &$round): void {
        $newest = $round;
        foreach ($game as $person) {
            if ( ! array_key_exists($person, $rounds)) {
                continue;
            }
            $own = $rounds[$person];
            $rounds[$person] = match (true) {
                $own === null => max(1, $round),
                $own < $round => $round,
                default => $round + 1,
            };
            $played[$person]++;
            $newest = max($newest, $rounds[$person]);
        }
        $round = $newest;
    }
}
