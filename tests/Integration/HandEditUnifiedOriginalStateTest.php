<?php

declare(strict_types=1);

namespace Tests\Integration;

use Lsr\Db\DB;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\HandEdits\EditsStoredGames;

/**
 * A change of mode there and back gives the game that was there: the game remembers what it had before its first change
 * by hand, whatever that change was. The team score is the sum of the players' scores.
 */
final class HandEditUnifiedOriginalStateTest extends TestCase
{
    use EditsStoredGames;

    #[Test]
    public function an_older_survival_whose_team_score_lacks_the_bonus_takes_the_sum_of_its_players_in_another_mode(): void {
        $this->arrangeOldSurvival();
        $old = $this->state('game');
        self::assertNotSame(self::sums($old), self::teamScores($old));

        self::assertSame(200, $this->post('game', 'changeMode', ['mode' => self::TEAM_DEATHMATCH])[0]);

        $changed = $this->state('game');
        self::assertSame(self::sums($changed), self::teamScores($changed));
        self::assertPlacesFollowScores($changed);

        self::assertSame(200, $this->post('game', 'changeMode', ['mode' => self::TEAM_SURVIVAL])[0]);
        self::assertSame(self::results($old), self::results($this->state('game')));
    }

    #[Test]
    public function recalculating_an_older_survival_gives_the_teams_the_sum_of_their_players(): void {
        $this->arrangeOldSurvival();

        self::assertSame(200, $this->post('game', 'recalcScores')[0]);

        $after = $this->state('game');
        self::assertSame(self::sums($after), self::teamScores($after));
    }

    #[Test]
    public function an_arena_survival_without_the_bonus_is_given_back_as_it_was(): void {
        $this->addMode(9101, 'Hand edit survivors', 'evo5,evo6');
        $this->mapModes([9101 => 'survival-team']);
        $this->arrange(['game' => self::TEAM_EVO5]);
        // As the legacy import stored it: the arena's own mode, and no bonus
        DB::update('game_legacy_modes', ['mode_id' => 9101], ['[game_id] = %i', $this->row('game')->id]);
        $before = $this->state('game');

        $this->post('game', 'changeMode', ['mode' => self::DEATHMATCH]);
        $this->post('game', 'changeMode', ['mode' => 9101]);

        self::assertSame(self::results($before), self::results($this->state('game')));
    }

    #[Test]
    public function an_imported_game_of_an_arena_survival_gets_the_bonus_the_mode_gives_by_hand(): void {
        $this->addMode(9101, 'Hand edit survivors', 'evo5,evo6');
        DB::insert('game_modes-names', ['id_mode' => 9101, 'sysName' => 'T-SURVIVAL']);
        $this->mapModes([9101 => 'survival-team']);

        $this->arrange(['game' => self::SURVIVAL_EVO6]);

        $imported = $this->state('game');
        self::assertSame(9101, $imported['mode']['id']);
        self::assertGreaterThan(0, array_sum(self::column($imported, 'scoreBonus')));
        self::assertSame(self::sums($imported), self::teamScores($imported));

        // There and back, and written again by the console: the same game
        $this->post('game', 'changeMode', ['mode' => self::TEAM_DEATHMATCH]);
        $this->post('game', 'changeMode', ['mode' => 9101]);
        self::assertSame(self::results($imported), self::results($this->state('game')));
        $this->importAgain('game', self::SURVIVAL_EVO6);
        self::assertSame(self::results($imported), self::results($this->state('game')));
    }

    #[Test]
    public function an_older_game_of_an_arena_survival_imported_again_gets_the_bonus(): void {
        $this->addMode(9101, 'Hand edit survivors', 'evo5,evo6');
        DB::insert('game_modes-names', ['id_mode' => 9101, 'sysName' => 'T-SURVIVAL']);
        // Imported before the arena's mode was one of a survival
        $this->arrange(['game' => self::SURVIVAL_EVO6]);
        self::assertSame(0, array_sum(self::column($this->state('game'), 'scoreBonus')));
        $this->mapModes([9101 => 'survival-team']);

        $this->importAgain('game', self::SURVIVAL_EVO6);

        $again = $this->state('game');
        self::assertGreaterThan(0, array_sum(self::column($again, 'scoreBonus')));
        self::assertSame(self::sums($again), self::teamScores($again));
    }

    #[Test]
    public function a_bonus_given_by_the_ammo_left_comes_back_with_the_survival(): void {
        $this->arrange(['game' => self::SURVIVAL_EVO5]);
        // A player who got ammo during the game: the old import gave the bonus, the count of shots would not
        DB::update('games', ['ammo' => 1], ['[id] = %i', $this->row('game')->id]);
        $before = $this->state('game');
        self::assertGreaterThan(0, array_sum(self::column($before, 'scoreBonus')));

        $this->post('game', 'changeMode', ['mode' => self::DEATHMATCH]);
        $this->post('game', 'changeMode', ['mode' => self::SURVIVAL]);

        self::assertSame(self::results($before), self::results($this->state('game')));
    }

    #[Test]
    public function a_team_without_a_colour_is_given_its_players_back(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        DB::update('game_teams', ['color' => null], ['[game_id] = %i AND [color] = 2', $this->row('game')->id]);
        $before = $this->teamsOfPlayers();
        $scores = self::column($this->state('game'), 'score');

        $this->post('game', 'changeMode', ['mode' => self::DEATHMATCH]);
        self::assertNotSame($before, $this->teamsOfPlayers());
        $this->post('game', 'changeMode', ['mode' => self::TEAM_DEATHMATCH]);

        self::assertSame($before, $this->teamsOfPlayers());
        self::assertSame($scores, self::column($this->state('game'), 'score'));
    }

    #[Test]
    public function a_player_the_file_lost_is_given_back_to_the_team_after_a_change_back(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $before = $this->state('game');
        $this->post('game', 'changeMode', ['mode' => self::DEATHMATCH]);

        $this->importAgain('game', self::TEAM_EVO5, static function (string $content): string {
            $fewer = (string) preg_replace('/^(PACK[XYZ]?|HITS)\{5,[^\r\n]*\R/m', '', $content);
            return (string) preg_replace('/^(HITS\{\d+(?:,\d+){3}),\d+,/m', '$1,', $fewer);
        });
        $this->post('game', 'changeMode', ['mode' => self::TEAM_DEATHMATCH]);

        $back = $this->state('game');
        self::assertSame($before['players'][5]['team'], $back['players'][5]['team']);
        self::assertSame($before['players'][5]['score'], $back['players'][5]['score']);
    }

    #[Test]
    public function a_survival_without_a_mode_number_loses_its_bonus_in_another_mode(): void {
        $this->arrange(['game' => self::SURVIVAL_EVO5]);
        DB::delete('game_legacy_modes', ['[game_id] = %i', $this->row('game')->id]);

        $this->post('game', 'changeMode', ['mode' => self::DEATHMATCH]);

        self::assertSame(0, array_sum(self::column($this->state('game'), 'scoreBonus')));
    }

    #[Test]
    public function a_score_the_data_do_not_explain_keeps_the_difference_in_the_other_kind(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $this->post('game', 'changeMode', ['mode' => self::DEATHMATCH]);
        $solo = self::column($this->state('game'), 'score');
        $this->post('game', 'changeMode', ['mode' => self::TEAM_DEATHMATCH]);
        DB::query('UPDATE [game_players] SET [score] = [score] + 25 WHERE [game_id] = %i AND [vest] = 1', $this->row('game')->id);
        $before = self::column($this->state('game'), 'score');

        $this->post('game', 'changeMode', ['mode' => self::DEATHMATCH]);
        self::assertSame(array_replace($solo, [1 => $solo[1] + 25]), self::column($this->state('game'), 'score'));
        $this->post('game', 'changeMode', ['mode' => self::TEAM_DEATHMATCH]);

        self::assertSame($before, self::column($this->state('game'), 'score'));
    }

    #[Test]
    public function the_catalogue_mode_of_the_game_comes_back_with_its_mode(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        // As the import finds it by the title, which a change by hand does not
        DB::update('games', ['mode_code' => 'csgo'], ['[id] = %i', $this->row('game')->id]);

        $this->post('game', 'changeMode', ['mode' => self::TMA]);
        $this->post('game', 'changeMode', ['mode' => self::TEAM_DEATHMATCH]);

        self::assertSame('csgo', $this->row('game')->mode_code);
    }

    #[Test]
    public function a_game_goes_back_to_its_own_mode_even_where_the_mode_no_longer_names_its_system(): void {
        $this->addMode(9103, 'Hand edit EVO-5 only', 'evo5');
        $this->arrange(['game' => self::TEAM_EVO6]);
        // As an arena has it: a mode of the game whose row lists the other system only
        DB::query('REPLACE INTO [game_legacy_modes] ([game_id], [mode_id]) VALUES (%i, 9103)', $this->row('game')->id);
        $before = $this->state('game');

        self::assertSame(200, $this->post('game', 'changeMode', ['mode' => self::DEATHMATCH])[0]);
        self::assertSame(200, $this->post('game', 'changeMode', ['mode' => 9103])[0]);

        self::assertSame(self::results($before), self::results($this->state('game')));
    }

    #[Test]
    public function a_team_score_that_is_not_the_sum_of_its_players_keeps_the_difference(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        // Points no stored player has, and a row of a player left from an earlier import
        DB::query('UPDATE [game_teams] SET [score] = [score] + IF([color] = 1, 1200, -900) WHERE [game_id] = %i', $this->row('game')->id);
        $before = $this->state('game');
        self::assertSame([1 => 32550, 2 => 5350], self::teamScores($before));

        [$status, $answer] = $this->post('game', 'recalcScores');
        self::assertSame(200, $status);
        self::assertStringContainsString('+1200, -900', json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame([1 => 32550, 2 => 5350], self::teamScores($this->state('game')));

        [$status, $answer] = $this->post('game', 'changeMode', ['mode' => self::TEAM_SURVIVAL]);
        self::assertSame(200, $status);
        self::assertStringContainsString('+1200, -900', json_encode($answer, JSON_THROW_ON_ERROR));
        // The survival bonus of the players is added to what the teams had
        self::assertSame([1 => 36550, 2 => 12350], self::teamScores($this->state('game')));

        self::assertSame(200, $this->post('game', 'changeMode', ['mode' => self::DEATHMATCH])[0]);
        self::assertSame(200, $this->post('game', 'changeMode', ['mode' => 1])[0]);
        self::assertSame(self::results($before), self::results($this->state('game')));
    }

    #[Test]
    public function a_survival_made_a_deathmatch_and_another_survival_holds_its_bonus_once(): void {
        $this->addMode(9104, 'Hand edit other survival', 'evo5,evo6');
        $this->mapModes([9104 => 'survival-team']);
        $this->arrange(['game' => self::TEAM_EVO5]);
        $this->post('game', 'changeMode', ['mode' => self::TEAM_SURVIVAL]);
        // As a console's survival is imported: the bonus is in the scores of the players and of their teams
        DB::update('games', ['meta' => null], ['[id] = %i', $this->row('game')->id]);
        self::assertGreaterThan(0, array_sum(self::column($this->state('game'), 'scoreBonus')));

        foreach ([self::TEAM_DEATHMATCH, 9104] as $mode) {
            self::assertSame(200, $this->post('game', 'changeMode', ['mode' => $mode])[0]);
            $changed = $this->state('game');
            self::assertSame(self::sums($changed), self::teamScores($changed), (string) $mode);
        }
    }

    #[Test]
    public function a_bonus_that_a_recalculation_adds_to_a_team_moves_it_up_and_stays_after_a_change_back(): void {
        $this->arrangeOldSurvivalOfSwappedPlaces();

        $this->post('game', 'changeMode', ['mode' => self::TEAM_DEATHMATCH]);
        self::assertSame(200, $this->post('game', 'recalcScores')[0]);
        $this->post('game', 'changeMode', ['mode' => self::TEAM_SURVIVAL]);

        self::assertSame([1 => 1, 2 => 2], $this->teamPositions());
    }

    #[Test]
    public function the_catalogue_mode_comes_back_after_the_file_was_imported_again(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        DB::update('games', ['mode_code' => 'tdm'], ['[id] = %i', $this->row('game')->id]);

        $this->post('game', 'changeMode', ['mode' => self::DEATHMATCH]);
        $this->importAgain('game', self::TEAM_EVO5);
        $this->post('game', 'changeMode', ['mode' => self::TEAM_DEATHMATCH]);

        self::assertSame('tdm', $this->row('game')->mode_code);
    }

    /** A team survival as older versions stored it: the bonus is in the players' scores, not in the teams' */
    private function arrangeOldSurvival(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $this->post('game', 'changeMode', ['mode' => self::TEAM_SURVIVAL]);
        $game = $this->row('game')->id;
        DB::query(
            'UPDATE [game_teams] [t] SET [score] = [score] - 1000 * (SELECT COUNT(*) FROM [game_players] [p] WHERE [p.team_id] = [t.id]) WHERE [t.game_id] = %i',
            $game,
        );
        DB::update('games', ['meta' => null], ['[id] = %i', $game]);
        $this->markSent('game');
        $this->runQueuedTasks();
    }

    /** @return array<int,int> Place of each team by colour */
    private function teamPositions(): array {
        return array_map(
            intval(...),
            DB::select('game_teams', '[color], [position]')->where('[game_id] = %i', $this->row('game')->id)->orderBy('color')->fetchPairs('color', 'position', false),
        );
    }

    /** @return array<int,int|null> Team row of each player by vest */
    private function teamsOfPlayers(): array {
        return DB::select('game_players', '[vest], [team_id]')
            ->where('[game_id] = %i', $this->row('game')->id)
            ->orderBy('vest')
            ->fetchPairs('vest', 'team_id', false);
    }

    /** @return array<int,int> Sum of the players' scores by the colour of their team */
    private static function sums(array $state): array {
        $sums = array_fill_keys(array_keys($state['teams']), 0);
        foreach ($state['players'] as $player) {
            $sums[$player['team']] += $player['score'];
        }

        return $sums;
    }

    /** What a change of mode can change of a game */
    private static function results(array $state): array {
        unset($state['sync']);
        foreach ($state['players'] as &$player) {
            unset($player['skill']);
        }

        return $state;
    }
}
