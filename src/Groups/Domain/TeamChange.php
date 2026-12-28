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
     * Whether a side of a loaded game is a team although not all of its people are the team's. Up to as many others as
     * the team's own on the side are a swap: the team is then the side's people of the group. More of them: the side is
     * not this team. A person missing with nobody new from the group only sits this game out, and a paused one stays
     * in the team whoever else comes.
     *
     * @param list<int> $team   The team's people
     * @param list<int> $side   The people on the side's vests
     * @param list<int> $group  The people of the team's group
     * @param list<int> $paused People who do not play now
     *
     * @return list<int>|null The people the team has with this game; null when the side is not the team
     */
    public static function side(array $team, array $side, array $group, array $paused = []): ?array {
        // A guest of another group says nothing about which team the side is
        $side = array_values(array_intersect($side, $group));
        $own = array_intersect($side, $team);
        $others = array_diff($side, $team);
        if ($own === [] || count($others) > count($own)) {
            return null;
        }

        if ($others === []) {
            return $team;
        }

        return [...$side, ...array_diff(array_intersect($team, $paused), $side)];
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
        $moved = array_merge($taken, ...array_values($wanted));
        $changes = [];
        foreach ($teams as $team) {
            $people = $wanted[$team->id] ?? array_values(array_diff($team->people, $moved));
            if (count($people) === count($team->people) && array_diff($people, $team->people) === []) {
                continue;
            }
            $action = match (true) {
                ! $team->fixed => TeamAction::Update,
                $people === [] => TeamAction::Retire,
                default => TeamAction::Replace,
            };
            $changes[] = new self($team->id, $action, $people);
        }
        return $changes;
    }
}
