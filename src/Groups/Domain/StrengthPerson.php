<?php

declare(strict_types=1);

namespace App\Groups\Domain;

/**
 * What is known about a person's strength.
 */
final readonly class StrengthPerson
{
    /**
     * @param float|null $rating       LaserLiga rating
     * @param int|null   $stars        Set by hand, 1 to {@see Strength::MAX_STARS}. Always on that scale: where the operator
     *                                 works with three stars, they are stored as 2, 4 and 6
     * @param float|null $averageSkill Average skill over the person's finished games of the group
     * @param int        $games        The games that average is made of
     */
    public function __construct(
        public int $id,
        public ?float $rating = null,
        public ?int $stars = null,
        public ?float $averageSkill = null,
        public int $games = 0,
    ) {
    }
}
