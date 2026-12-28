<?php

declare(strict_types=1);

namespace App\Groups\Application\Tablet;

use App\Groups\Application\View\Person;

/** A person on the tablet: no account's code, only that there is one; no money, free play or strength */
final readonly class TabletPerson
{
    public function __construct(
        public int    $id,
        public string $displayName,
        public bool   $registered,
        public ?int   $stars,
        public ?int   $preferredVest,
        public bool   $paused,
        public ?int   $teamId,
        public int    $played,
        public int    $queued,
        public bool   $playing,
        public bool   $onTurn,
        public ?int    $round,
        public ?string $last,
    ) {
    }

    public static function of(Person $person): self {
        return new self(
            $person->id,
            $person->displayName,
            $person->code !== null,
            $person->stars,
            $person->preferredVest,
            $person->paused,
            $person->teamId,
            $person->played,
            $person->queued,
            $person->playing,
            $person->onTurn,
            $person->round,
            $person->last,
        );
    }
}
