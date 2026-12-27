<?php

declare(strict_types=1);

namespace App\Groups\Application\View;

/** The two teams that should play next, and why */
final readonly class Suggested
{
    /**
     * @param array{int,int}                               $teamIds
     * @param array{waitingMinutes:array{int,int},met:int} $reason
     */
    public function __construct(
        public array $teamIds,
        public array $reason,
    ) {
    }
}
