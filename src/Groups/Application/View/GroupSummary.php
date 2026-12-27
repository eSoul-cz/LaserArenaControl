<?php

declare(strict_types=1);

namespace App\Groups\Application\View;

/** A group in the list of the drawer */
readonly class GroupSummary
{
    public function __construct(
        public int     $id,
        public string  $name,
        /** `active` or `archived` */
        public string  $state,
        public int     $people,
        public int     $games,
        public int     $unpaidPeople,
        public bool    $playing,
        public ?string $lastActivity,
        public bool    $resultsHidden,
    ) {
    }
}
