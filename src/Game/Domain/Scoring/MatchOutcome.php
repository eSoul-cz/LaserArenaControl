<?php

declare(strict_types=1);

namespace App\Game\Domain\Scoring;

/** What a team of a tournament match gets points for */
enum MatchOutcome
{
    case Win;
    case Second;
    case Third;
    case Loss;
    case Draw;
}
