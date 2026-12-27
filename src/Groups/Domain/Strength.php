<?php

declare(strict_types=1);

namespace App\Groups\Domain;

/**
 * The strength of each person for fair sides, on the scale of skill. Before the first game it is a guess from the
 * LaserLiga rating, else from the stars (scaled on the people of the group who have both), else the group's median; the
 * games take over (weight games/(games+1) after one and two, alone from the third).
 */
final class Strength
{
    public const int MAX_STARS = 6;

    /** The median of a group in which nothing is known. */
    public const float UNKNOWN = 300.0;

    /**
     * @param list<StrengthPerson> $people The whole group: the guesses depend on each other
     *
     * @return array<int,float> Strength by person id
     */
    public static function of(array $people): array {
        $known = [];
        $knownSum = $starSum = 0.0;
        foreach ($people as $person) {
            $value = $person->games > 0 && $person->averageSkill !== null ? $person->averageSkill : $person->rating;
            if ($value === null) {
                continue;
            }
            $known[] = $value;
            if ($person->stars !== null) {
                $knownSum += $value;
                $starSum += $person->stars;
            }
        }
        $median = self::median($known);
        $middle = (self::MAX_STARS + 1) / 2;

        $strength = [];
        foreach ($people as $person) {
            $guess = match (true) {
                $person->rating !== null => $person->rating,
                $person->stars === null => $median,
                $starSum > 0 => $knownSum / $starSum * $person->stars,
                // Nobody to compare with: a quarter above or below the median at the ends of the scale.
                default => $median * (1 + 0.25 * ($person->stars - $middle) / ($middle - 1)),
            };
            $weight = match (true) {
                $person->averageSkill === null || $person->games < 1 => 0.0,
                $person->games >= 3 => 1.0,
                default => $person->games / ($person->games + 1),
            };
            $strength[$person->id] = $weight * ($person->averageSkill ?? 0.0) + (1 - $weight) * $guess;
        }
        return $strength;
    }

    /**
     * @param list<float> $values
     */
    private static function median(array $values): float {
        if ($values === []) {
            return self::UNKNOWN;
        }
        sort($values);
        $count = count($values);
        return ($values[intdiv($count - 1, 2)] + $values[intdiv($count, 2)]) / 2;
    }
}
