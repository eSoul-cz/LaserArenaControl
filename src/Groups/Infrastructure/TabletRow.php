<?php

declare(strict_types=1);

namespace App\Groups\Infrastructure;

use DateTimeInterface;

/** A customers' tablet and the group sent to it */
final readonly class TabletRow
{
    public function __construct(
        public int                $id,
        public string             $name,
        public ?int               $groupId,
        public ?string            $token,
        public DateTimeInterface  $seenAt,
        public ?string            $groupName,
        /** The group is there and not in the archive */
        public bool               $groupActive,
        public int                $revision,
    ) {
    }
}
