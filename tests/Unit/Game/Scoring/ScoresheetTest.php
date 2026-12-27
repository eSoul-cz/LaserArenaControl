<?php

declare(strict_types=1);

namespace Tests\Unit\Game\Scoring;

use App\Game\Domain\Scoring\Scoresheet;
use App\Game\Domain\Scoring\SheetPlayer;
use App\Game\Domain\Scoring\SheetTeam;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What the score of a finished game consists of through the changes of it: a mode changed and given back, a file written
 * again, a recalculation, a pairing with a tournament match, bonus points and a reset of the match.
 *
 * The game of the tests is a team survival as older versions stored it: team A's score lacks the bonus of its two
 * survivors, team B has 3000 points no player has, so B leads although A has more with its bonus.
 */
final class ScoresheetTest extends TestCase
{
    private const string A = 'c1';
    private const string B = 'c2';

    #[Test]
    public function a_team_lacking_the_survival_bonus_of_its_players_gets_it_and_moves_up(): void {
        $sheet = self::game()->recalculated();

        self::assertSame([self::A => 9000, self::B => 8000], self::scores($sheet));
        self::assertSame([self::A => 1, self::B => 2], self::places($sheet));
    }

    #[Test]
    public function a_change_of_the_players_scores_keeps_what_their_team_has_besides_them(): void {
        $sheet = self::game()->withPlayers(self::withoutBonus(), false);

        self::assertSame([self::A => 7000, self::B => 7000], self::scores($sheet));
        self::assertSame([self::B => 3000], $sheet->differences());
    }

    #[Test]
    public function a_game_that_changes_its_kind_counts_its_teams_from_their_players(): void {
        $sheet = self::game()->withPlayers(self::withoutBonus(), true);

        self::assertSame([self::A => 7000, self::B => 4000], self::scores($sheet));
    }

    #[Test]
    public function a_team_without_players_keeps_its_score(): void {
        $sheet = new Scoresheet(
            [self::A => new SheetTeam(100, position: 1), self::B => new SheetTeam(5000, position: 2)],
            [1 => new SheetPlayer(100, team: self::A)],
        )->withPlayers([1 => new SheetPlayer(300, team: self::A)], false);

        self::assertSame([self::A => 300, self::B => 5000], self::scores($sheet));
        self::assertSame([self::A => 1, self::B => 2], self::places($sheet));
    }

    #[Test]
    public function places_stay_where_no_total_changed(): void {
        // A console that ranks by more than the score
        $game = new Scoresheet(
            [self::A => new SheetTeam(100, position: 1), self::B => new SheetTeam(900, position: 2)],
            [1 => new SheetPlayer(100, team: self::A, position: 1), 2 => new SheetPlayer(900, team: self::B, position: 2)],
        );

        self::assertSame([self::A => 1, self::B => 2], self::places($game->withPlayers($game->players, false)));
        self::assertSame([self::A => 1, self::B => 2], self::places($game->withBonus([self::A => null])));
    }

    #[Test]
    public function the_game_given_back_keeps_the_bonus_points_and_typed_places_added_since(): void {
        $original = self::game();
        $changed = $original->withPlayers(self::withoutBonus(), false)->paired([
            self::A => ['score' => null, 'position' => 2],
            self::B => ['score' => 9000, 'position' => 1],
        ]);

        $back = $changed->restored($original);

        self::assertSame([self::A => 7000, self::B => 8000], self::scores($back));
        self::assertSame(2000, $back->teams[self::B]->bonus);
        self::assertSame([self::A => 2, self::B => 1], self::places($back));
    }

    #[Test]
    public function a_total_typed_on_pairing_is_kept_as_bonus_points_and_can_be_typed_back(): void {
        $paired = self::game()->paired(self::typed([self::A => 9000, self::B => 70000]));

        self::assertSame(70000, $paired->total(self::B));
        self::assertSame(8000, $paired->teams[self::B]->score);

        $again = $paired->paired(self::typed([self::A => 9000, self::B => 8000]));

        self::assertNull($again->teams[self::B]->bonus);
        self::assertSame(8000, $again->total(self::B));
    }

    #[Test]
    public function places_typed_and_confirmed_on_a_new_pairing_stay_typed(): void {
        $typed = self::game()->paired([self::A => ['score' => null, 'position' => 1], self::B => ['score' => null, 'position' => 2]]);
        $typed = $typed->paired([self::A => ['score' => null, 'position' => 2], self::B => ['score' => null, 'position' => 1]]);
        $confirmed = $typed->paired([self::A => ['score' => null, 'position' => 2], self::B => ['score' => null, 'position' => 1]]);

        self::assertSame([self::A => 2, self::B => 1], self::places($confirmed->recalculated()));
    }

    #[Test]
    public function a_file_written_again_keeps_the_bonus_points_and_typed_places(): void {
        $stored = self::game()->withBonus([self::B => 2000]);

        $again = $stored->importedAgain(self::file());

        self::assertSame([self::A => 9000, self::B => 8000], self::scores($again));
        self::assertSame(2000, $again->teams[self::B]->bonus);
        self::assertSame([self::A => 2, self::B => 1], self::places($again));
    }

    #[Test]
    public function a_reset_takes_the_bonus_points_and_typed_places_with_the_match(): void {
        $reset = self::game()->paired([self::A => ['score' => 40000, 'position' => 2], self::B => ['score' => null, 'position' => 1]])->withoutMatch();

        self::assertNull($reset->teams[self::A]->bonus);
        self::assertNull($reset->teams[self::A]->handPosition);
        self::assertSame([self::A => 1, self::B => 2], self::places($reset));
    }

    /**
     * Every two changes in both orders: what no player has stays with its team, places follow the totals unless typed,
     * bonus points and typed places stay until a reset or a new pairing says otherwise.
     */
    #[Test]
    public function any_two_changes_keep_what_a_score_consists_of(): void {
        $operations = ['change mode', 'give the mode back', 'import again', 'recalculate', 'pair', 'pair with places swapped', 'bonus', 'reset'];
        $violations = [];
        foreach ($operations as $first) {
            foreach ($operations as $second) {
                [$sheet, $bonus, $typed] = self::apply([$first, $second]);
                $name = "{$first}, then {$second}";
                if (($sheet->differences()[self::B] ?? 0) !== 3000) {
                    $violations[] = "{$name}: the points no player has are lost";
                }
                if ( ! in_array($sheet->differences()[self::A] ?? 0, [0, -2000], true)) {
                    $violations[] = "{$name}: the survival bonus is counted twice or not at all";
                }
                if ($sheet->teams[self::B]->bonus !== $bonus) {
                    $violations[] = "{$name}: bonus points";
                }
                $expected = $typed ?? ($sheet->total(self::A) > $sheet->total(self::B) ? [self::A => 1, self::B => 2] : [self::A => 2, self::B => 1]);
                // Teams with the same total keep the order they had
                if (self::places($sheet) !== $expected && ($typed !== null || $sheet->total(self::A) !== $sheet->total(self::B))) {
                    $violations[] = "{$name}: places " . json_encode(self::places($sheet)) . ' for totals ' . $sheet->total(self::A) . ' and ' . $sheet->total(self::B);
                }
            }
        }

        self::assertSame([], $violations);
    }

    /**
     * The changes as the application makes them: a change of mode counts from the game remembered before the first one,
     * a file written again is counted in the mode set by hand, a recalculation repairs the remembered game too.
     *
     * @param list<string> $operations
     *
     * @return array{Scoresheet,int|null,array<string,int>|null} The sheet, team B's bonus points and the typed places
     */
    private static function apply(array $operations): array {
        $sheet = self::game();
        $memory = null;
        $bonus = null;
        $typed = null;
        foreach ($operations as $operation) {
            switch ($operation) {
                case 'change mode':
                    $memory ??= $sheet;
                    $sheet = $sheet->restored($memory)->withPlayers(self::withoutBonus(), false);
                    break;
                case 'give the mode back':
                    $sheet = $memory === null ? $sheet : $sheet->restored($memory);
                    $memory = null;
                    break;
                case 'import again':
                    $sheet = $sheet->importedAgain(self::file());
                    if ($memory !== null) {
                        $memory = $sheet;
                        $sheet = $sheet->withPlayers(self::withoutBonus(), false);
                    }
                    break;
                case 'recalculate':
                    $sheet = $sheet->recalculated();
                    $memory = $memory?->recalculated();
                    break;
                case 'pair':
                    $sheet = $sheet->paired(self::typed([self::A => $sheet->total(self::A), self::B => $sheet->total(self::B)]));
                    break;
                case 'pair with places swapped':
                    $typed = [self::A => 3 - $sheet->teams[self::A]->position, self::B => 3 - $sheet->teams[self::B]->position];
                    $sheet = $sheet->paired([
                        self::A => ['score' => null, 'position' => $typed[self::A]],
                        self::B => ['score' => null, 'position' => $typed[self::B]],
                    ]);
                    break;
                case 'bonus':
                    $sheet = $sheet->withBonus([self::B => 500]);
                    $bonus = 500;
                    break;
                case 'reset':
                    $sheet = $sheet->withoutMatch();
                    $bonus = null;
                    $typed = null;
                    break;
            }
        }

        return [$sheet, $bonus, $typed];
    }

    private static function game(): Scoresheet {
        return new Scoresheet(
            [self::A => new SheetTeam(7000, position: 2), self::B => new SheetTeam(8000, position: 1)],
            [
                1 => new SheetPlayer(5000, 1000, self::A, 1),
                2 => new SheetPlayer(4000, 1000, self::A, 2),
                3 => new SheetPlayer(3000, 0, self::B, 3),
                4 => new SheetPlayer(2000, 1000, self::B, 4),
            ],
        );
    }

    /** The file of the game as the console's import reads it now: the bonus in the teams' scores too */
    private static function file(): Scoresheet {
        return new Scoresheet(
            [self::A => new SheetTeam(9000, position: 1), self::B => new SheetTeam(8000, position: 2)],
            self::game()->players,
        );
    }

    /** @return array<int,SheetPlayer> The players as a mode without the survival bonus counts them */
    private static function withoutBonus(): array {
        return [
            1 => new SheetPlayer(4000, 0, self::A, 1),
            2 => new SheetPlayer(3000, 0, self::A, 2),
            3 => new SheetPlayer(3000, 0, self::B, 3),
            4 => new SheetPlayer(1000, 0, self::B, 4),
        ];
    }

    /**
     * @param array<string,int> $scores
     *
     * @return array<string,array{score:int,position:int|null}>
     */
    private static function typed(array $scores): array {
        return array_map(static fn (int $score): array => ['score' => $score, 'position' => null], $scores);
    }

    /** @return array<string,int> */
    private static function scores(Scoresheet $sheet): array {
        return array_map(static fn (SheetTeam $team): int => $team->score, $sheet->teams);
    }

    /** @return array<string,int> */
    private static function places(Scoresheet $sheet): array {
        return array_map(static fn (SheetTeam $team): int => $team->position, $sheet->teams);
    }
}
