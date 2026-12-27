<?php

declare(strict_types=1);

namespace App\Groups\Application\View;

final readonly class QueuedGame
{
    /**
     * @param list<array{color:int,teamId:int|null,people:list<int>}> $sides
     */
    public function __construct(
        public int    $id,
        public int    $sort,
        /** `teams`, `people` or `rotation` */
        public string $origin,
        public string $addedBy,
        public bool   $solo,
        public array  $sides,
    ) {
    }
}
