<?php

declare(strict_types=1);

namespace App\Groups\Domain;

/**
 * What happens to one team when people move. A team is fixed with its first game: other people make a new team that
 * continues it. The new team takes over name, colour, pause and sort; prepared games follow it.
 */
final readonly class TeamChange
{
    /**
     * @param list<int> $people The people after the change
     */
    public function __construct(
        public int $teamId,
        public TeamAction $action,
        public array $people,
    ) {
    }

    /**
     * A person is in one team only: who is wanted in one team (or in a new one) leaves the others.
     *
     * @param list<TeamState>      $teams  All teams of the group that aren't retired
     * @param array<int,list<int>> $wanted The people of the teams that are being set, by team id
     * @param list<int>            $taken  People going into teams that don't exist yet
     *
     * @return list<self> Only the teams whose people change
     */
    public static function plan(array $teams, array $wanted, array $taken = []): array {
        throw new \LogicException('Not implemented.');
    }
}
