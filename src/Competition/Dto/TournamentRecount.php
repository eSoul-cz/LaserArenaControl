<?php

declare(strict_types=1);

namespace App\Competition\Dto;

use App\Competition\Models\Tournament;

final readonly class TournamentRecount
{
    /**
     * @param list<RecountedMatch> $matches
     * @param list<LaterDraw>      $laterDraws
     */
    public function __construct(
        public Tournament $tournament,
        public array      $matches,
        public array      $laterDraws,
    ) {
    }
}
