<?php

declare(strict_types=1);

namespace Tests\Unit\Groups;

use App\Groups\Domain\RankedPerson;
use App\Groups\Domain\RankedTeam;
use App\Groups\Domain\Ranking;
use App\Groups\Domain\RankingGame;
use App\Groups\Domain\RankingPlayer;
use App\Groups\Domain\RankingSide;
use App\Groups\Domain\RankingTeam;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** The ranking of a group, by the rules of LaserLiga's group page */
final class RankingTest extends TestCase
{
    #[Test]
    public function people_are_ranked_by_the_mean_skill_of_their_games_however_few(): void {
        $ranking = Ranking::of([
            // The newest game first, as LaserLiga reads them: equal skills keep its people first
            $this->game([$this->player(4, 'Dan', 401), $this->player(1, 'Adam', 300), $this->player(2, 'Bára', 400)]),
            $this->game([$this->player(1, 'Adam', 501), $this->player(3, 'Cyril', 400)]),
        ], []);

        self::assertSame(
            [[1, 'Dan', 401, 1], [2, 'Adam', 401, 2], [3, 'Bára', 400, 1], [4, 'Cyril', 400, 1]],
            array_map(static fn (RankedPerson $p) => [$p->place, $p->name, $p->skill, $p->games], $ranking->people),
        );
        self::assertSame([], $ranking->teams);
    }

    #[Test]
    public function teams_get_three_points_for_a_win_and_one_for_a_draw_then_their_scores_decide(): void {
        $teams = [new RankingTeam(10, 'Draci', 0, [1 => 'A'], null), new RankingTeam(11, 'Sokoli', 1, [2 => 'B'], null), new RankingTeam(12, 'Rysi', 2, [3 => 'C'], null)];
        $players = [$this->player(1, 'A', 1, 0), $this->player(2, 'B', 1, 1), $this->player(3, 'C', 1, 2)];

        $ranking = Ranking::of([
            // Two teams with the same total: a draw, although one has more without the bonus
            $this->game([$players[0], $players[1]], [new RankingSide(0, 'Red', 10, 500, 0), new RankingSide(1, 'Green', 11, 400, 100)]),
            $this->game([$players[0], $players[2]], [new RankingSide(0, 'Red', 10, 100, 0), new RankingSide(2, 'Blue', 12, 900, 0)]),
        ], $teams);

        self::assertSame(
            [[1, 'Rysi', 3, 1, 0, 0, 900], [2, 'Draci', 1, 0, 1, 1, 600], [3, 'Sokoli', 1, 0, 1, 0, 400]],
            array_map(
                static fn (RankedTeam $t) => [$t->place, $t->name, $t->points, $t->wins, $t->draws, $t->losses, $t->score],
                $ranking->teams,
            ),
        );
    }

    #[Test]
    public function a_team_that_continues_another_one_adds_up_and_carries_its_newest_name_and_people(): void {
        $teams = [
            new RankingTeam(10, 'Draci', 0, [1 => 'A', 2 => 'B'], null),
            new RankingTeam(12, 'Draci II', 3, [1 => 'A', 3 => 'C'], 10),
            new RankingTeam(13, 'Sokoli', 1, [4 => 'D'], null),
        ];
        $win = [new RankingSide(0, 'Red', 10, 500, 0), new RankingSide(1, 'Green', 13, 400, 0)];

        $ranking = Ranking::of([
            $this->game(
                [$this->player(1, 'A', 1, 0), $this->player(3, 'C', 1, 0), $this->player(4, 'D', 1, 1)],
                [new RankingSide(0, 'Red', 12, 300, 0), new RankingSide(1, 'Green', 13, 200, 0)],
            ),
            $this->game([$this->player(1, 'A', 1, 0), $this->player(2, 'B', 1, 0), $this->player(4, 'D', 1, 1)], $win),
        ], $teams);

        self::assertEquals(
            new RankedTeam(1, 12, 'Draci II', 3, ['A', 'C'], 6, 2, 0, 0, 800, 2),
            $ranking->teams[0],
        );
        self::assertCount(2, $ranking->teams);
    }

    #[Test]
    public function sides_of_no_team_of_the_group_are_one_team_by_their_people(): void {
        $teams = [new RankingTeam(10, 'Draci', 0, [1 => 'A', 2 => 'B'], null)];
        $solo = $this->game([$this->player(1, 'A', 900)], solo: true);
        $game = fn (string $first, string $second, int $score) => $this->game(
            [
                $this->player(1, 'A', 1, 0),
                $this->player(2, 'B', 1, 0),
                $this->player(3, 'C', 1, 1),
                new RankingPlayer('nhost', null, 'Host', 1, 1),
            ],
            [new RankingSide(0, $first, null, $score, 0), new RankingSide(1, $second, null, 0, 0)],
        );

        $ranking = Ranking::of([$solo, $game('Red team', 'Green team', 100), $game('Piráti', 'Žraloci', 200)], $teams);

        self::assertSame(
            [[10, 'Draci', ['A', 'B'], 6, 2], [null, 'Žraloci', ['C', 'Host'], 0, 2]],
            array_map(
                static fn (RankedTeam $t) => [$t->teamId, $t->name, $t->people, $t->points, $t->games],
                $ranking->teams,
            ),
        );
    }

    #[Test]
    public function in_counter_strike_the_team_still_alive_wins_whatever_the_score(): void {
        $teams = [new RankingTeam(10, 'Draci', 0, [1 => 'A'], null), new RankingTeam(11, 'Sokoli', 1, [2 => 'B'], null)];

        $ranking = Ranking::of([
            $this->game(
                [new RankingPlayer('p1', 1, 'A', 1, 0, hits: 9, deaths: 3), new RankingPlayer('p2', 2, 'B', 1, 1, hits: 1, deaths: 2)],
                [new RankingSide(0, 'Red', 10, 900, 0), new RankingSide(1, 'Green', 11, 100, 0)],
                lives: 3,
            ),
        ], $teams);

        self::assertSame(['Sokoli', 'Draci'], array_column($ranking->teams, 'name'));
        self::assertSame([3, 0], array_column($ranking->teams, 'points'));
    }

    /**
     * @param list<RankingPlayer> $players
     * @param list<RankingSide>   $sides
     */
    private function game(array $players, array $sides = [], bool $solo = false, ?int $lives = null): RankingGame {
        return new RankingGame($solo, $players, $sides, $lives);
    }

    private function player(int $id, string $name, int $skill, int $color = 0): RankingPlayer {
        return new RankingPlayer('p' . $id, $id, $name, $skill, $color);
    }
}
