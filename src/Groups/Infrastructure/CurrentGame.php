<?php

declare(strict_types=1);

namespace App\Groups\Infrastructure;

use DateTimeInterface;

/** A game on a console: loaded or playing, not stored yet. */
final readonly class CurrentGame
{
    /**
     * @param list<array{vest:int,name:string,color:int|null,code:string|null}> $players
     * @param array<int,string>                                                $teams   Names by colour
     */
    public function __construct(
        /** `<system>-loaded` or `<system>-playing`: an unstored game has no code of its own */
        public string             $code,
        public string             $system,
        /** `loaded` or `playing` */
        public string             $state,
        public ?DateTimeInterface $start,
        public ?DateTimeInterface $loadedAt,
        public string             $mode,
        public bool               $solo,
        public ?int               $groupId,
        public ?string            $loadId,
        public array              $players,
        public array              $teams,
    ) {
    }
}
