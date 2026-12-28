<?php

declare(strict_types=1);

namespace Tests\Unit\Groups;

use App\Groups\Domain\TeamAction;
use App\Groups\Domain\TeamChange;
use App\Groups\Domain\TeamState;
use PHPUnit\Framework\TestCase;

class TeamChangeTest extends TestCase
{
    public function test_a_team_without_a_game_is_changed(): void {
        $changes = TeamChange::plan([new TeamState(1, [10, 11])], [1 => [10, 12]]);

        self::assertEquals([new TeamChange(1, TeamAction::Update, [10, 12])], $changes);
    }

    public function test_a_fixed_team_is_continued_by_a_new_one(): void {
        $changes = TeamChange::plan([new TeamState(1, [10, 11], fixed: true)], [1 => [10, 11, 12]]);

        self::assertEquals([new TeamChange(1, TeamAction::Replace, [10, 11, 12])], $changes);
    }

    public function test_the_same_people_change_nothing(): void {
        self::assertSame([], TeamChange::plan([new TeamState(1, [10, 11], fixed: true)], [1 => [11, 10]]));
    }

    public function test_a_person_is_in_one_team_only(): void {
        $teams = [
            new TeamState(1, [10, 11], fixed: true),
            new TeamState(2, [20]),
            new TeamState(3, [30]),
        ];

        $changes = TeamChange::plan($teams, [2 => [20, 11]]);

        self::assertEquals(
            [new TeamChange(1, TeamAction::Replace, [10]), new TeamChange(2, TeamAction::Update, [20, 11])],
            $changes,
        );
    }

    public function test_people_going_into_a_new_team_leave_theirs(): void {
        $teams = [new TeamState(1, [10], fixed: true), new TeamState(2, [20, 21])];

        $changes = TeamChange::plan($teams, [], [10, 20]);

        self::assertEquals(
            [new TeamChange(1, TeamAction::Retire, []), new TeamChange(2, TeamAction::Update, [21])],
            $changes,
        );
    }

    public function test_an_emptied_team_without_a_game_stays(): void {
        self::assertEquals(
            [new TeamChange(1, TeamAction::Update, [])],
            TeamChange::plan([new TeamState(1, [10])], [1 => []]),
        );
    }

    public function test_a_side_with_a_few_others_is_the_team_and_one_with_mostly_others_is_not(): void {
        $team = [1, 2, 3, 4];
        $group = [1, 2, 3, 4, 5, 6, 7, 8];

        self::assertSame([1, 2, 3, 5], TeamChange::side($team, [1, 2, 3, 5], $group), 'one swapped');
        self::assertSame([1, 2, 5, 6], TeamChange::side($team, [1, 2, 5, 6], $group), 'half swapped');
        self::assertNull(TeamChange::side($team, [1, 5, 6, 7], $group), 'mostly others');
        self::assertNull(TeamChange::side($team, [5, 6], $group), 'nobody of the team');
        self::assertNull(TeamChange::side($team, [], $group), 'nobody known');
    }

    public function test_a_missing_person_or_a_stand_in_from_outside_the_group_changes_nothing(): void {
        $group = [1, 2, 3, 4];

        self::assertSame([1, 2, 3, 4], TeamChange::side([1, 2, 3, 4], [2, 1], $group), 'two sit out');
        self::assertSame([1, 2, 3, 4], TeamChange::side([1, 2, 3, 4], [1, 2, 3, 99], $group), 'a guest stands in');
    }

    public function test_a_paused_person_stays_in_a_team_that_swaps_somebody(): void {
        self::assertSame([1, 2, 5, 4], TeamChange::side([1, 2, 3, 4], [1, 2, 5], [1, 2, 3, 4, 5], paused: [4, 9]));
    }
}
