<?php

declare(strict_types=1);

namespace App\Groups\Application;

/** What LAC recorded of a load of a session group, to link the imported game */
final readonly class LoadLink
{
    /**
     * @param array<int,int> $vests Person by vest
     * @param array<int,int> $teams Team by colour
     */
    public function __construct(
        public int   $groupId,
        public array $vests,
        public array $teams,
        public ?int  $queueId = null,
    ) {
    }
}
