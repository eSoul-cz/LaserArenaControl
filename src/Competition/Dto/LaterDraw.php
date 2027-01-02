<?php

declare(strict_types=1);

namespace App\Competition\Dto;

use App\Competition\Models\Group;
use App\Competition\Models\Team;

/** A group that was filled from wrong results. The recount leaves it: a person decides. */
final readonly class LaterDraw
{
    /**
     * @param list<Group>     $from
     * @param list<Team>      $seated The teams the group got from this progression
     * @param list<Team>|null $right  The teams the right points would have sent; null when the groups it was filled
     *                                from have wrong teams themselves
     * @param int             $played Its matches that were played already
     */
    public function __construct(
        public Group  $group,
        public array  $from,
        public array  $seated,
        public ?array $right,
        public int    $played,
    ) {
    }
}
