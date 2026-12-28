<?php

declare(strict_types=1);

namespace App\Groups\Application\View;

use App\Groups\Domain\Ranking;

/** A group with everything the drawer shows of it */
final readonly class GroupDetail extends GroupSummary
{
    /**
     * @param list<Person>     $persons
     * @param list<Team>       $teams
     * @param list<GroupGame>  $gamesPlayed
     * @param list<QueuedGame> $queue
     * @param list<Payment>    $payments
     * @param array{round:int} $rotation
     * @param Ranking          $ranking  As LaserLiga ranks the people and teams of the group
     */
    public function __construct(
        int                $id,
        string             $name,
        string             $state,
        int                $people,
        int                $games,
        int                $unpaidPeople,
        bool               $playing,
        ?string            $lastActivity,
        bool               $resultsHidden,
        public int         $revision,
        public array       $persons,
        public array       $teams,
        public array       $gamesPlayed,
        public array       $queue,
        public array       $payments,
        public ?Suggested  $suggestion,
        public array       $rotation,
        public Ranking     $ranking,
        public bool        $phone,
    ) {
        parent::__construct($id, $name, $state, $people, $games, $unpaidPeople, $playing, $lastActivity, $resultsHidden);
    }
}
