<?php

declare(strict_types=1);

namespace Tests\Unit\Groups;

use App\Groups\Domain\NextPair;
use App\Groups\Domain\NextPairTeam;
use App\Groups\Domain\Suggestion;
use PHPUnit\Framework\TestCase;

class NextPairTest extends TestCase
{
    public function test_the_longest_waiting_pair(): void {
        $teams = [new NextPairTeam(1, 5), new NextPairTeam(2, 30), new NextPairTeam(3, 20)];

        self::assertEquals(new Suggestion([2, 3], [30, 20], 0), NextPair::suggest($teams, []));
    }

    public function test_who_has_not_met_goes_first(): void {
        $teams = [new NextPairTeam(1, 50), new NextPairTeam(2, 40), new NextPairTeam(3, 1)];

        self::assertEquals(new Suggestion([1, 3], [50, 1], 0), NextPair::suggest($teams, [[1, 2]]));
    }

    public function test_prepared_games_count_and_their_teams_come_last(): void {
        $teams = [new NextPairTeam(1, 50), new NextPairTeam(2, 40), new NextPairTeam(3, 1), new NextPairTeam(4, 0)];

        self::assertEquals(new Suggestion([3, 4], [1, 0], 0), NextPair::suggest($teams, [], [[1, 2]]));
    }

    public function test_a_pair_that_met_is_suggested_again_when_nothing_else_is_left(): void {
        $teams = [new NextPairTeam(1, 3), new NextPairTeam(2, 4)];

        self::assertEquals(new Suggestion([1, 2], [3, 4], 2), NextPair::suggest($teams, [[1, 2]], [[2, 1]]));
    }

    public function test_the_order_of_the_teams_decides_between_equals(): void {
        $teams = [new NextPairTeam(3, 5), new NextPairTeam(1, 5), new NextPairTeam(2, 5)];

        self::assertSame([3, 1], NextPair::suggest($teams, [])?->teamIds);
    }

    public function test_a_paused_team_is_not_suggested(): void {
        $teams = [new NextPairTeam(1, 90, paused: true), new NextPairTeam(2, 1), new NextPairTeam(3, 2)];

        self::assertSame([2, 3], NextPair::suggest($teams, [])?->teamIds);
    }

    public function test_nothing_with_one_team(): void {
        self::assertNull(NextPair::suggest([new NextPairTeam(1, 1), new NextPairTeam(2, 1, paused: true)], []));
    }
}
