<?php

declare(strict_types=1);

namespace Tests\Integration;

use Generator;
use Lsr\Db\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\HandEdits\EditsStoredGames;

/**
 * {@see HandEditRecalculationTest} with the switch to the unified game tables on: an untouched game keeps what the
 * console counted, the skill is the import's, and a game whose data cannot give a value says so.
 */
final class HandEditUnifiedRecalculationTest extends TestCase
{
    use EditsStoredGames;

    private const array SCORES = [200, ['message' => 'Scores recalculated']];

    private const array SKILLS = [200, ['message' => 'Skills recalculated']];

    /** @return Generator<string, array{string}> */
    public static function untouched(): Generator {
        yield 'EVO-5 team with power-ups' => [self::BASES_EVO5];
        yield 'EVO-5 team' => [self::TEAM_EVO5];
        yield 'EVO-5 solo' => [self::SOLO_EVO5];
        yield 'EVO-5 solo survival' => [self::SURVIVAL_EVO5];
        yield 'EVO-6 team' => [self::TEAM_EVO6];
        yield 'EVO-6 solo' => [self::SOLO_EVO6];
        yield 'EVO-6 team survival' => [self::SURVIVAL_EVO6];
        yield 'EVO-6 T.M.A' => [self::TMA_EVO6];
    }

    #[Test]
    #[DataProvider('untouched')]
    public function recalculating_an_untouched_game_keeps_the_scores_and_skill_of_the_import(string $fixture): void {
        $this->arrange(['game' => $fixture]);
        $imported = $this->state('game');
        $this->cachePrint('game');

        self::assertSame(self::SCORES, $this->post('game', 'recalcScores'));
        self::assertSame(self::SKILLS, $this->post('game', 'recalcSkill'));

        $after = $this->state('game');
        self::assertFalse($after['sync']);
        // The console ranks a survival before the bonus of the mode: those places alone are set anew
        if ($fixture === self::SURVIVAL_EVO5) {
            self::assertPlacesFollowScores($after);
            unset($imported['players'], $after['players']);
        }
        self::assertSame(array_replace($imported, ['sync' => false]), $after);
        self::assertSame(0, $this->cachedPrints());
        self::assertSame(['SendStoredGame:false', 'SendStoredGame:false'], $this->runQueuedTasks());
        $this->assertNoEvents();
    }

    #[Test]
    public function recalculating_the_skill_gives_the_import_s_value_again(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $imported = self::column($this->state('game'), 'skill');
        DB::update('game_players', ['skill' => 1], ['[game_id] = %i', $this->row('game')->id]);

        self::assertSame(self::SKILLS, $this->post('game', 'recalcSkill'));

        self::assertSame($imported, self::column($this->state('game'), 'skill'));
    }

    #[Test]
    public function places_that_do_not_follow_the_scores_are_set_anew(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $game = $this->row('game')->id;
        // What a change of mode by hand left in the old tables
        DB::query('UPDATE [game_players] SET [position] = 20 - [position] WHERE [game_id] = %i', $game);
        DB::query('UPDATE [game_teams] SET [position] = 3 - [position] WHERE [game_id] = %i', $game);

        self::assertSame(self::SCORES, $this->post('game', 'recalcScores'));

        self::assertPlacesFollowScores($this->state('game'));
    }

    /**
     * A migrated game does not know what a death by a team mate costs.
     */
    #[Test]
    public function a_game_that_does_not_record_a_value_it_needs_says_so_and_keeps_its_scores(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        DB::update('game_settings_evo5', ['scoring_death_own' => null], ['[game_id] = %i', $this->row('game')->id]);
        $before = $this->state('game');
        $this->cachePrint('game');

        [$status, $answer] = $this->post('game', 'recalcScores');

        self::assertSame(
            [400, 'The scores cannot be counted: the game does not record the points of a death by a team mate.'],
            [$status, $answer['title']],
        );
        self::assertSame($before, $this->state('game'));
        self::assertSame(2, $this->cachedPrints());
        self::assertSame([], $this->runQueuedTasks());
    }

    #[Test]
    public function such_a_game_is_still_made_solo_and_back(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        DB::update('game_settings_evo5', ['scoring_death_own' => null], ['[game_id] = %i', $this->row('game')->id]);
        $before = $this->state('game');

        self::assertSame(200, $this->post('game', 'changeMode', ['mode' => self::DEATHMATCH])[0]);
        self::assertSame(200, $this->post('game', 'changeMode', ['mode' => self::TEAM_DEATHMATCH])[0]);

        self::assertSame(self::column($before, 'score'), self::column($this->state('game'), 'score'));
    }

    #[Test]
    public function scores_the_data_of_the_game_cannot_give_are_left_as_they_are(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        DB::query('UPDATE [game_players] SET [score] = [score] + 25 WHERE [game_id] = %i AND [vest] = 1', $this->row('game')->id);
        $before = $this->state('game');

        [$status, $answer] = $this->post('game', 'recalcScores');

        self::assertSame(
            [400, 'The scores cannot be recalculated: the data of the game give other scores than it has for 1 players.'],
            [$status, $answer['title']],
        );
        self::assertSame($before, $this->state('game'));
    }

    /** @return Generator<string, array{string}> */
    public static function survival(): Generator {
        yield 'EVO-5 with the bonus of the import' => [self::SURVIVAL_EVO5];
        yield 'EVO-6' => [self::SOLO_EVO6];
    }

    #[Test]
    #[DataProvider('survival')]
    public function recalculating_twice_gives_the_same_game_and_never_a_second_bonus(string $fixture): void {
        $this->arrange(['game' => $fixture]);
        $this->post('game', 'changeMode', ['mode' => self::SURVIVAL]);
        self::assertSame(self::SCORES, $this->post('game', 'recalcScores'));
        $once = $this->state('game');
        self::assertGreaterThan(0, array_sum(self::column($once, 'scoreBonus')));
        self::assertPlacesFollowScores($once);

        self::assertSame(self::SCORES, $this->post('game', 'recalcScores'));

        self::assertSame($once, $this->state('game'));
    }
}
