<?php

declare(strict_types=1);

namespace App\Groups\Domain;

enum TeamAction
{
    /** Write the new people into the team (it has no game yet). */
    case Update;
    /** Retire the team and make a new one with these people that continues it. */
    case Replace;
    /** Retire the team: a fixed team with nobody left. */
    case Retire;
}
