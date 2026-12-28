<?php

declare(strict_types=1);

namespace App\Game\Application\Edit;

use Lsr\LgDomain\Game\Game;

/**
 * Results the staff typed for the tournament match of a game, kept in `meta.legacy.hand` so that nothing counted
 * later replaces them: the places of the teams, and a score and points corrected on the match.
 *
 * @phpstan-type MatchResult array{score:int|null,points:int|null}
 */
final class HandResults
{
    private const string KEY = 'hand';

    /**
     * Vests whose result the staff gave to another person of a session group, or to nobody: their name and account stay
     * as set, whatever a result file or LaserLiga say.
     *
     * @return array<int,true>
     */
    public static function people(Game $game): array {
        /** @var array<int,true> $people */
        $people = self::read($game)['people'] ?? [];

        return $people;
    }

    /** @param array<int,true> $people */
    public static function setPeople(Game $game, array $people): void {
        self::store($game, 'people', $people);
    }

    /** @return array<string,int> Typed place by the team's key of {@see Scoresheets::key()} */
    public static function places(Game $game): array {
        /** @var array<string,int> $places */
        $places = self::read($game)['places'] ?? [];

        return $places;
    }

    /** @param array<string,int> $places */
    public static function setPlaces(Game $game, array $places): void {
        self::store($game, 'places', $places);
    }

    /** @return array<int,MatchResult> By the id of the team of the match */
    public static function match(Game $game): array {
        /** @var array<int,MatchResult> $match */
        $match = self::read($game)['match'] ?? [];

        return $match;
    }

    /** @param array<int,MatchResult> $match */
    public static function setMatch(Game $game, array $match): void {
        self::store($game, 'match', $match);
    }

    /** @return array<array-key,mixed> */
    private static function read(Game $game): array {
        $hand = OriginalState::legacy($game)[self::KEY] ?? null;

        return is_array($hand) ? $hand : [];
    }

    /** @param array<array-key,mixed> $value */
    private static function store(Game $game, string $part, array $value): void {
        $hand = self::read($game);
        if ($value === []) {
            unset($hand[$part]);
        } else {
            // The same results are stored the same way, whatever was entered first: the fingerprint of a moved game
            // reads the JSON as it is
            ksort($value);
            $hand[$part] = array_map(static function (mixed $result): mixed {
                if (is_array($result)) {
                    ksort($result);
                }
                return $result;
            }, $value);
        }
        $legacy = OriginalState::legacy($game);
        if ($hand === []) {
            unset($legacy[self::KEY]);
        } else {
            $legacy[self::KEY] = $hand;
        }
        OriginalState::setLegacy($game, $legacy);
    }
}
