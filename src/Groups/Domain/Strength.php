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
        throw new \LogicException('Not implemented.');
    }
}
