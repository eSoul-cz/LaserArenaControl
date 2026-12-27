<?php

declare(strict_types=1);

namespace Tests\Unit\Game\Scoring;

use App\Game\Domain\Scoring\MatchOutcome;
use App\Game\Domain\Scoring\MatchOutcomes;
use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MatchOutcomesTest extends TestCase
{
    /** @return Generator<string,array{int,list<array{int,int}>,int|null,bool,list<MatchOutcome>}> Teams as [place, total] */
    public static function standings(): Generator {
        yield 'two teams, the winner of the mode' => [2, [[2, 100], [1, 200]], 1, false, [MatchOutcome::Loss, MatchOutcome::Win]];
        yield 'two teams, nobody won' => [2, [[1, 100], [2, 100]], null, false, [MatchOutcome::Draw, MatchOutcome::Draw]];
        yield 'two teams, typed places decide' => [2, [[2, 200], [1, 100]], 0, true, [MatchOutcome::Loss, MatchOutcome::Win]];
        yield 'three teams by place' => [3, [[1, 300], [2, 200], [3, 100]], 0, false, [MatchOutcome::Win, MatchOutcome::Second, MatchOutcome::Loss]];
        yield 'three teams, a shared first place' => [3, [[1, 300], [2, 300], [3, 100]], null, false, [MatchOutcome::Win, MatchOutcome::Win, MatchOutcome::Loss]];
        yield 'three teams, typed places share nothing' => [3, [[1, 300], [2, 300], [3, 100]], null, true, [MatchOutcome::Win, MatchOutcome::Second, MatchOutcome::Loss]];
        yield 'four teams by place' => [4, [[4, 100], [3, 200], [2, 300], [1, 400]], null, false, [MatchOutcome::Loss, MatchOutcome::Third, MatchOutcome::Second, MatchOutcome::Win]];
        yield 'four teams, a shared second place' => [4, [[1, 400], [2, 300], [3, 300], [4, 100]], null, false, [MatchOutcome::Win, MatchOutcome::Second, MatchOutcome::Second, MatchOutcome::Loss]];
    }

    /**
     * @param list<array{int,int}> $teams
     * @param list<MatchOutcome> $expected
     */
    #[Test]
    #[DataProvider('standings')]
    public function each_team_of_a_match_gets_its_outcome(int $teamsInGame, array $teams, ?int $winner, bool $byHand, array $expected): void {
        $standings = array_map(static fn (array $team): array => ['position' => $team[0], 'score' => $team[1]], $teams);

        self::assertSame($expected, array_values(MatchOutcomes::of($teamsInGame, $standings, $winner, $byHand)));
    }
}
