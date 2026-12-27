<?php

declare(strict_types=1);

namespace App\Groups\Domain;

enum DivideWho: string
{
    /** Everybody anew. */
    case All = 'all';
    /** Only people without a team. */
    case Free = 'free';
}
