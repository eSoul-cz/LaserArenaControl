<?php

declare(strict_types=1);

namespace App\Groups\Application;

/** What LAC recorded of a load of a session group, to link the imported game */
final readonly class LoadLink
{
    /**
     * @param array<int,int>       $vests Person by vest
     * @param array<int,list<int>> $teams Vests of each team: the side of a team is the one its vests played on, whatever
     *                                    colour the mode gave them
     */
    public function __construct(
        public int   $groupId,
        public array $vests,
        public array $teams,
        /** By which payments of the running game are known */
        public ?string $loadId = null,
        /** The prepared game the form came from */
        public ?int  $queueId = null,
    ) {
    }

    /**
     * @param array<int,int|null> $colors Colour by vest of the game
     *
     * @return array<int,int> Team by the colour it played as
     */
    public function teamColors(array $colors): array {
        $teams = [];
        foreach ($this->teams as $teamId => $vests) {
            foreach ($vests as $vest) {
                if (isset($colors[$vest])) {
                    $teams[$colors[$vest]] = $teamId;
                    break;
                }
            }
        }

        return $teams;
    }
}
