<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Cli\Commands\Games\AssignGameModesCommand;
use App\CQRS\Commands\ChangeStoredGameModeCommand;
use Generator;
use Lsr\Core\App;
use Lsr\CQRS\CommandBus;
use Lsr\Db\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Support\HandEdits\EditsStoredGames;

/**
 * {@see HandEditModeChangeTest} with the switch to the unified game tables on, with the faults repaired: one change of
 * type, teams, scores, bonus, places and skill at once; a refusal says why and changes nothing.
 */
final class HandEditUnifiedModeChangeTest extends TestCase
{
    use EditsStoredGames;

    private const array CHANGED = [200, ['message' => 'Game mode changed']];

    private const array SEND = ['SendStoredGame:false'];

    #[Test]
    public function a_team_game_made_solo_changes_at_once_with_places_by_the_new_scores_and_the_skill_of_the_import(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $before = $this->state('game');
        $this->cachePrint('game');

        self::assertSame(self::CHANGED, $this->post('game', 'changeMode', ['mode' => self::DEATHMATCH]));

        $after = $this->state('game');
        self::assertSame(['SOLO', self::DEATHMATCH], [$after['gameType'], $after['mode']['id']]);
        self::assertSame(array_fill_keys(array_keys($after['players']), 1), self::column($after, 'team'));
        self::assertSame([1 => 49100, 2 => 0], self::teamScores($after));
        self::assertSame(
            [1 => 1000, 2 => 1200, 3 => 17050, 4 => 6650, 5 => 300, 6 => 100, 7 => 1950, 8 => 350, 9 => 3900, 10 => 16350, 11 => 250],
            self::column($after, 'score'),
        );
        self::assertPlacesFollowScores($after);
        self::assertNotSame(self::column($before, 'skill'), self::column($after, 'skill'));
        self::assertFalse($after['sync']);
        self::assertSame(0, $this->cachedPrints());
        // The only thing left for the queue is the send, without the outbox
        self::assertSame(self::SEND, $this->runQueuedTasks());
        self::assertSame($after, $this->state('game'));
        $this->assertNoEvents();
    }

    /** @return Generator<string, array{string, int, int}> */
    public static function thereAndBack(): Generator {
        yield 'EVO-5 to solo' => [self::TEAM_EVO5, self::TEAM_DEATHMATCH, self::DEATHMATCH];
        yield 'EVO-6 to solo' => [self::TEAM_EVO6, self::TEAM_DEATHMATCH, self::DEATHMATCH];
        yield 'EVO-6 survival to solo survival' => [self::SURVIVAL_EVO6, self::TEAM_SURVIVAL, self::SURVIVAL];
        yield 'EVO-6 T.M.A to Barvičky' => [self::TMA_EVO6, self::TMA, self::BARVICKY];
    }

    #[Test]
    #[DataProvider('thereAndBack')]
    public function a_team_game_made_solo_and_back_is_the_game_it_was(string $fixture, int $team, int $solo): void {
        $this->arrange(['game' => $fixture]);
        $this->post('game', 'changeMode', ['mode' => $team]);
        $before = $this->state('game');

        self::assertSame(self::CHANGED, $this->post('game', 'changeMode', ['mode' => $solo]));
        $changed = $this->state('game');
        self::assertSame('SOLO', $changed['gameType']);
        self::assertPlacesFollowScores($changed);
        self::assertSame(self::CHANGED, $this->post('game', 'changeMode', ['mode' => $team]));

        $back = $this->state('game');
        foreach (['team', 'score', 'scoreBonus', 'scorePowers', 'skill', 'position'] as $key) {
            self::assertSame(self::column($before, $key), self::column($back, $key), $key);
        }
        self::assertSame($before['teams'], $back['teams']);
        self::assertSame($before['gameType'], $back['gameType']);
    }

    #[Test]
    public function a_team_survival_made_a_solo_survival_keeps_the_bonus_once_and_ranks_the_emptied_teams_last(): void {
        $this->arrange(['game' => self::SURVIVAL_EVO6]);
        $this->post('game', 'changeMode', ['mode' => self::TEAM_SURVIVAL]);

        self::assertSame(self::CHANGED, $this->post('game', 'changeMode', ['mode' => self::SURVIVAL]));

        $solo = $this->state('game');
        self::assertSame('SOLO', $solo['gameType']);
        // Vest 3 did not survive; nobody gets the bonus twice.
        self::assertSame(
            [1 => 1000, 2 => 1000, 3 => 0, 4 => 1000, 6 => 1000, 7 => 1000, 8 => 1000, 9 => 1000],
            self::column($solo, 'scoreBonus'),
        );
        self::assertSame([1 => 12250, 3 => 0, 4 => 0, 5 => 0], self::teamScores($solo));
        self::assertSame(1, $solo['teams'][1]['position']);
        self::assertPlacesFollowScores($solo);
    }

    #[Test]
    public function a_tma_made_barvicky_becomes_solo(): void {
        $this->arrange(['game' => self::TMA_EVO6]);

        self::assertSame(self::CHANGED, $this->post('game', 'changeMode', ['mode' => self::BARVICKY]));

        $after = $this->state('game');
        self::assertSame(['SOLO', self::BARVICKY], [$after['gameType'], $after['mode']['id']]);
        self::assertSame(array_fill_keys(array_keys($after['players']), 0), self::column($after, 'team'));
        self::assertSame([0 => 22050, 1 => 0, 2 => 0, 3 => 0, 4 => 0], self::teamScores($after));
        self::assertPlacesFollowScores($after);
    }

    /** @return Generator<string, array{string}> */
    public static function soloGames(): Generator {
        yield 'EVO-5' => [self::SOLO_EVO5];
        yield 'EVO-6' => [self::SOLO_EVO6];
    }

    #[Test]
    #[DataProvider('soloGames')]
    public function a_game_played_without_teams_is_refused_a_team_mode_with_the_reason(string $fixture): void {
        $this->arrange(['game' => $fixture]);
        $before = $this->state('game');
        $this->cachePrint('game');

        [$status, $answer] = $this->post('game', 'changeMode', ['mode' => self::TEAM_DEATHMATCH]);

        self::assertSame(
            [400, 'no_teams'],
            [$status, $answer['values']['reason']],
        );
        self::assertSame([], $this->runQueuedTasks());
        self::assertSame($before, $this->state('game'));
        self::assertSame(2, $this->cachedPrints());
        $this->assertNoEvents();
    }

    #[Test]
    public function between_team_modes_scores_places_print_and_the_unsent_mark_change_at_once(): void {
        $this->arrange(['game' => self::BASES_EVO5]);
        $before = $this->state('game');
        $this->cachePrint('game');

        self::assertSame(self::CHANGED, $this->post('game', 'changeMode', ['mode' => self::TMA]));

        $after = $this->state('game');
        self::assertSame(self::TMA, $after['mode']['id']);
        self::assertSame('3-TEAM-Zakladny', $after['modeName']);
        // A change between team modes keeps what the console counted, the power-ups too
        self::assertSame(self::column($before, 'score'), self::column($after, 'score'));
        self::assertSame(self::column($before, 'scorePowers'), self::column($after, 'scorePowers'));
        self::assertSame(self::column($before, 'team'), self::column($after, 'team'));
        self::assertPlacesFollowScores($after);
        self::assertFalse($after['sync']);
        self::assertSame(0, $this->cachedPrints());
        self::assertSame(self::SEND, $this->runQueuedTasks());
        self::assertSame($after, $this->state('game'));
    }

    /** @return Generator<string, array{string}> */
    public static function teamGames(): Generator {
        yield 'EVO-5' => [self::TEAM_EVO5];
        yield 'EVO-6' => [self::TEAM_EVO6];
    }

    #[Test]
    #[DataProvider('teamGames')]
    public function a_mode_the_arena_made_counts_as_a_team_game_with_team_mates_and_powers(string $fixture): void {
        $this->addMode(9101, 'Hand edit custom', 'evo5,evo6');
        $this->arrange(['game' => $fixture]);
        $before = $this->state('game');

        self::assertSame(self::CHANGED, $this->post('game', 'changeMode', ['mode' => 9101]));

        $after = $this->state('game');
        self::assertSame(['id' => 9101, 'name' => 'Hand edit custom', 'type' => 'TEAM'], $after['mode']);
        self::assertSame(self::column($before, 'score'), self::column($after, 'score'));
        self::assertSame(self::column($before, 'scorePowers'), self::column($after, 'scorePowers'));
        self::assertSame(self::teamScores($before), self::teamScores($after));
        self::assertSame(self::column($before, 'skill'), self::column($after, 'skill'));
    }

    #[Test]
    public function a_mode_the_arena_made_of_the_survival_base_mode_gives_the_survival_bonus(): void {
        $this->addMode(9101, 'Hand edit survivors', 'evo5,evo6');
        $this->mapModes([9101 => 'survival-team']);
        $this->arrange(['game' => self::TEAM_EVO5]);
        $before = $this->state('game');

        self::assertSame(self::CHANGED, $this->post('game', 'changeMode', ['mode' => 9101]));

        $after = $this->state('game');
        self::assertSame(array_fill_keys(array_keys($after['players']), 1000), self::column($after, 'scoreBonus'));
        self::assertSame(
            array_map(static fn (int $score): int => $score + 1000, self::column($before, 'score')),
            self::column($after, 'score'),
        );
        self::assertSame('survival-team', $this->row('game')->mode_code);
    }

    /** @return Generator<string, array{string, array<int, int>, array<int, int>}> */
    public static function teamSurvival(): Generator {
        yield 'EVO-5' => [self::TEAM_EVO5, [1 => 35350, 2 => 13250], [1 => 31350, 2 => 6250]];
        yield 'EVO-6' => [self::TEAM_EVO6, [0 => 19600, 1 => 2450], [0 => 15600, 1 => -1550]];
    }

    /**
     * @param array<int, int> $survival
     * @param array<int, int> $deathmatch
     */
    #[Test]
    public function the_command_naming_the_modes_keeps_the_catalogue_mode_a_game_has(): void {
        $this->addMode(9105, 'Hand edit own title', 'evo5,evo6');
        DB::insert('game_modes-names', ['id_mode' => 9105, 'sysName' => 'Hand edit own title']);
        $this->arrange(['game' => self::TEAM_EVO5]);
        $game = $this->row('game')->id;
        DB::delete('game_legacy_modes', ['[game_id] = %i', $game]);
        DB::update('games', ['mode_name' => 'Hand edit own title', 'mode_code' => 'csgo'], ['[id] = %i', $game]);

        $command = new CommandTester(App::getServiceByType(AssignGameModesCommand::class));
        self::assertSame(Command::SUCCESS, $command->execute([]));

        self::assertSame('csgo', $this->row('game')->mode_code);
        self::assertSame(9105, (int) DB::select('game_legacy_modes', '[mode_id]')->where('[game_id] = %i', $game)->fetchSingle(false));
    }

    #[Test]
    public function naming_the_modes_leaves_a_game_given_a_mode_meanwhile(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $before = $this->row('game')->meta;

        $response = App::getServiceByType(CommandBus::class)?->dispatch(
            new ChangeStoredGameModeCommand($this->world()->code('game'), self::TMA, nameOnly: true),
        );

        self::assertSame(['reason' => 'mode_already_set'], $response?->values);
        self::assertSame($before, $this->row('game')->meta);
        self::assertSame(1, (int) DB::select('game_legacy_modes', '[mode_id]')->where('[game_id] = %i', $this->row('game')->id)->fetchSingle(false));
    }

    #[Test]
    public function a_survival_given_its_mode_number_keeps_the_bonus_its_players_have(): void {
        $this->arrange(['game' => self::SURVIVAL_EVO5]);
        $game = $this->row('game')->id;
        DB::delete('game_legacy_modes', ['[game_id] = %i', $game]);
        // A player who got ammo during the game: the count of shots would give no bonus
        DB::update('games', ['ammo' => 1], ['[id] = %i', $game]);
        $before = self::column($this->state('game'), 'scoreBonus');

        self::assertSame(200, $this->post('game', 'changeMode', ['mode' => self::SURVIVAL])[0]);

        self::assertSame($before, self::column($this->state('game'), 'scoreBonus'));
    }

    #[Test]
    #[DataProvider('teamSurvival')]
    public function team_survival_gives_survivors_its_bonus_and_the_next_mode_takes_it_back(
        string $fixture,
        array  $survival,
        array  $deathmatch,
    ): void {
        $this->arrange(['game' => $fixture]);

        $this->post('game', 'changeMode', ['mode' => self::TEAM_SURVIVAL]);
        $bonus = $this->state('game');
        self::assertSame(array_fill_keys(array_keys($bonus['players']), 1000), self::column($bonus, 'scoreBonus'));
        self::assertSame($survival, self::teamScores($bonus));
        self::assertPlacesFollowScores($bonus);

        $this->post('game', 'changeMode', ['mode' => self::TEAM_DEATHMATCH]);

        $after = $this->state('game');
        self::assertSame(array_fill_keys(array_keys($after['players']), 0), self::column($after, 'scoreBonus'));
        self::assertSame($deathmatch, self::teamScores($after));
        self::assertPlacesFollowScores($after);
        self::assertFalse($after['sync']);
    }

    /** @return Generator<string, array{string, array<int, int>}> */
    public static function soloSurvival(): Generator {
        yield 'EVO-5' => [self::SOLO_EVO5, [1 => 7650, 2 => 4600, 3 => 7000, 4 => 2000, 5 => 6000, 6 => -200, 7 => -3700, 8 => 8800, 9 => 10350]];
        yield 'EVO-6' => [self::SOLO_EVO6, [1 => 3700, 2 => 1850, 3 => 6350, 4 => 1850, 5 => 2600]];
    }

    /** @param array<int, int> $scores */
    #[Test]
    #[DataProvider('soloSurvival')]
    public function a_solo_game_made_survival_gives_the_survivors_the_bonus(string $fixture, array $scores): void {
        $this->arrange(['game' => $fixture]);

        self::assertSame(self::CHANGED, $this->post('game', 'changeMode', ['mode' => self::SURVIVAL]));

        $after = $this->state('game');
        self::assertSame($scores, self::column($after, 'score'));
        self::assertPlacesFollowScores($after);
    }

    #[Test]
    public function a_survival_made_a_deathmatch_loses_the_bonus(): void {
        $this->arrange(['game' => self::SURVIVAL_EVO5]);
        $before = $this->state('game');
        self::assertSame(2, count(array_filter(self::column($before, 'scoreBonus'))));

        self::assertSame(self::CHANGED, $this->post('game', 'changeMode', ['mode' => self::DEATHMATCH]));

        $after = $this->state('game');
        self::assertSame(array_fill_keys(array_keys($after['players']), 0), self::column($after, 'scoreBonus'));
        self::assertSame(
            array_combine(
                array_keys($before['players']),
                array_map(static fn (int $score, int $bonus): int => $score - $bonus, self::column($before, 'score'), self::column($before, 'scoreBonus')),
            ),
            self::column($after, 'score'),
        );
        self::assertPlacesFollowScores($after);
    }
}
