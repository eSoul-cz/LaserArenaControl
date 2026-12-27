<?php

declare(strict_types=1);

namespace App\Groups\Infrastructure;

use DateTimeInterface;

/** A group of `game_groups` with what LAC keeps of it beside */
final readonly class GroupRow
{
    public function __construct(
        public int                $id,
        public string             $name,
        public bool               $active,
        public DateTimeInterface  $createdAt,
        /** Whether it is a session group already, with a row in `session_groups` and a state */
        public bool               $adopted,
        public int                $revision,
        public ?DateTimeInterface $lastActivity,
        public bool               $resultsHidden,
    ) {
    }
}
