<?php

declare(strict_types=1);

namespace Tests\Integration;

use Generator;
use Lsr\Db\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\HandEdits\EditsStoredGames;

/**
 * {@see HandEditSequenceTest} with the switch to the unified game tables on: changes that follow each other, and a
 * result file imported again, which keeps what the staff set.
 */
final class HandEditUnifiedSequenceTest extends TestCase
{
    use EditsStoredGames;

    #[Test]
    public function a_change_to_solo_after_a_change_of_team_mode_ends_solo_without_the_bonus(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);

        $this->post('game', 'changeMode', ['mode' => self::TEAM_SURVIVAL]);
        $this->post('game', 'changeMode', ['mode' => self::DEATHMATCH]);
        $this->runQueuedTasks();

        $after = $this->state('game');
        self::assertSame(['SOLO', self::DEATHMATCH], [$after['gameType'], $after['mode']['id']]);
        self::assertSame([1 => 49100, 2 => 0], self::teamScores($after));
        self::assertSame(array_fill_keys(array_keys($after['players']), 0), self::column($after, 'scoreBonus'));
    }

    #[Test]
    public function a_group_set_before_a_change_to_solo_stays(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $group = $this->newGroup('Hand edit group');

        $this->post('game', 'group', ['groupId' => $group]);
        $this->post('game', 'changeMode', ['mode' => self::DEATHMATCH]);

        $after = $this->state('game');
        self::assertSame(['SOLO', 'Hand edit group'], [$after['gameType'], $after['group']]);
        self::assertFalse($after['sync']);
    }

    /** @return Generator<string, array{string, int}> */
    public static function repeated(): Generator {
        yield 'made solo' => [self::TEAM_EVO5, self::DEATHMATCH];
        yield 'between team modes' => [self::TEAM_EVO5, self::TEAM_SURVIVAL];
        yield 'a bonus mode on a solo game' => [self::SOLO_EVO6, self::SURVIVAL];
    }

    #[Test]
    #[DataProvider('repeated')]
    public function the_same_mode_change_again_changes_nothing_but_marks_the_game_unsent(string $fixture, int $mode): void {
        $this->arrange(['game' => $fixture]);
        $this->post('game', 'changeMode', ['mode' => $mode]);
        $once = $this->state('game');
        $this->markSent('game');

        self::assertSame(200, $this->post('game', 'changeMode', ['mode' => $mode])[0]);

        self::assertSame(array_replace($once, ['sync' => false]), $this->state('game'));
    }

    /** @return Generator<string, array{string, int}> */
    public static function handModes(): Generator {
        yield 'EVO-5 made solo' => [self::TEAM_EVO5, self::DEATHMATCH];
        yield 'EVO-5 team survival' => [self::TEAM_EVO5, self::TEAM_SURVIVAL];
        yield 'EVO-6 T.M.A made Barvičky' => [self::TMA_EVO6, self::BARVICKY];
        yield 'EVO-6 team survival made a solo one' => [self::SURVIVAL_EVO6, self::SURVIVAL];
    }

    #[Test]
    #[DataProvider('handModes')]
    public function importing_the_file_again_keeps_the_mode_and_group_set_by_hand_and_the_scores_of_the_mode(
        string $fixture,
        int    $mode,
    ): void {
        $this->arrange(['game' => $fixture]);
        $imported = $this->state('game');
        $this->post('game', 'group', ['groupId' => $this->newGroup('Hand edit group')]);
        $this->post('game', 'changeMode', ['mode' => $mode]);
        $changed = $this->state('game');
        $this->markSent('game');
        $this->cachePrint('game');

        $this->importAgain('game', $fixture);

        $after = $this->state('game');
        self::assertSame(array_replace($changed, ['sync' => false]), $after);
        self::assertSame(0, $this->cachedPrints());

        // What the game had is remembered from the file, so a change back gives it
        if ($after['gameType'] === 'SOLO') {
            self::assertSame(200, $this->post('game', 'changeMode', ['mode' => $fixture === self::SURVIVAL_EVO6 ? self::TEAM_SURVIVAL : self::TMA])[0]);
            self::assertSame(self::column($imported, 'team'), self::column($this->state('game'), 'team'));
        }
    }

    /**
     * A change of a stored game never overwrites what another write of games stored meanwhile.
     */
    #[Test]
    #[Group('db-engine')]
    public function a_change_waits_for_another_write_and_keeps_what_it_wrote(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $group = $this->newGroup('Hand edit group');
        $other = $this->writeWhileHoldingTheGames('UPDATE games SET group_id = ' . $group . ' WHERE id = ' . $this->row('game')->id);

        self::assertSame(200, $this->post('game', 'changeMode', ['mode' => self::DEATHMATCH])[0]);

        $this->assertWaitedForTheOtherWrite();
        $this->finish($other);
        $after = $this->state('game');
        self::assertSame(['SOLO', 'Hand edit group'], [$after['gameType'], $after['group']]);
    }

    #[Test]
    public function a_stored_game_made_solo_stays_solo_when_its_team_mode_file_is_imported_again(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        // As the migration stores a game that looks solo: its mode is a team one
        DB::update('games', ['game_type' => 'SOLO'], ['[id] = %i', $this->row('game')->id]);

        $this->importAgain('game', self::TEAM_EVO5);

        self::assertSame('SOLO', $this->state('game')['gameType']);
    }

    #[Test]
    public function a_solo_game_of_a_team_mode_is_given_back_as_it_was_with_that_mode(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        // As the migration stores a game that looks solo: its mode is a team one
        DB::update('games', ['game_type' => 'SOLO'], ['[id] = %i', $this->row('game')->id]);
        $before = $this->state('game');

        $this->post('game', 'changeMode', ['mode' => self::DEATHMATCH]);
        self::assertSame(200, $this->post('game', 'changeMode', ['mode' => self::TEAM_DEATHMATCH])[0]);

        self::assertSame($before['gameType'], $this->state('game')['gameType']);
        self::assertSame(self::column($before, 'score'), self::column($this->state('game'), 'score'));
    }

    #[Test]
    public function a_file_that_cannot_take_the_stored_mode_is_imported_with_its_own_scores(): void {
        $this->arrange(['game' => self::SURVIVAL_EVO5]);
        $before = $this->state('game');
        // A team mode set where the file has a solo game with no teams to play in
        DB::update('games', ['game_type' => 'TEAM'], ['[id] = %i', $this->row('game')->id]);
        DB::query('REPLACE INTO [game_legacy_modes] ([game_id], [mode_id]) VALUES (%i, %i)', $this->row('game')->id, self::TEAM_DEATHMATCH);

        $this->importAgain('game', self::SURVIVAL_EVO5);

        $after = $this->state('game');
        self::assertSame(self::column($before, 'score'), self::column($after, 'score'));
        self::assertSame(self::column($before, 'scoreBonus'), self::column($after, 'scoreBonus'));
    }

    #[Test]
    public function importing_the_file_again_keeps_a_group_set_by_hand_when_the_file_names_none(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $this->post('game', 'group', ['groupId' => $this->newGroup('Hand edit group')]);

        $this->importAgain('game', self::TEAM_EVO5);

        self::assertSame('Hand edit group', $this->state('game')['group']);
    }

    #[Test]
    public function importing_the_file_again_keeps_a_game_taken_out_of_its_group_out(): void {
        $this->arrange(['game' => self::TEAM_EVO6]);
        $this->post('game', 'group', ['groupId' => 0]);

        $this->importAgain('game', self::TEAM_EVO6);

        self::assertNull($this->state('game')['group']);
    }
}
