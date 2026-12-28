<?php

declare(strict_types=1);

namespace App\Groups\Application\Tablet;

use App\Groups\Application\View\Suggested;

/** The two teams LAC would set against each other next, and why */
final readonly class TabletSuggestion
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

    public static function of(Suggested $suggestion): self {
        return new self(
            $suggestion->teamIds,
            ['waitingMinutes' => $suggestion->reason['waitingMinutes'], 'met' => $suggestion->reason['met']],
        );
    }
}
