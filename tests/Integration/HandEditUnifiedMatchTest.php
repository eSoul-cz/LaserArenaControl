<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\CQRS\Commands\PairStoredMatchCommand;
use App\CQRS\Commands\ResetMatchCommand;
use DateTimeImmutable;
use Dibi\Event;
use Lsr\Caching\Cache;
use Lsr\CQRS\CommandBus;
use Lsr\Db\DB;
use Lsr\Orm\ModelRepository;
use Nette\Caching\Storages\DevNullStorage;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\HandEdits\EditsStoredGames;
use Tests\Support\InProcessClient;

/**
 * The hand edits of a tournament match with the switch to the unified game tables on: pairing a game by hand, bonus
 * points, a change of the mode of its game, and taking the result back to play the match again.
 */
final class HandEditUnifiedMatchTest extends TestCase
{
    use EditsStoredGames;

    private int $tournament = 0;

    private int $match = 0;

    /** @var array<int,int> Tournament team by colour of the game's team */
    private array $teams = [];

    /** @var array<int,int> Slot of the match by colour */
    private array $slots = [];

    private int $player = 0;

    protected function tearDown(): void {
        if ($this->tournament !== 0) {
            DB::delete('tournament_game_teams', ['[id_game] = %i', $this->match]);
            foreach (['tournament_games', 'tournament_players', 'tournament_teams', 'tournaments'] as $table) {
                DB::delete($table, ['[id_tournament] = %i', $this->tournament]);
            }
            $this->tournament = 0;
        }
        $this->tearDownHandEdits();
    }

    #[Test]
    public function a_paired_game_gives_the_match_its_result_and_the_teams_their_bonus_and_mode(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $this->addMatch();
        self::assertSame(302, $this->pair());

        self::assertSame([[1 => 31350, 2 => 6250], [1 => 1, 2 => 2]], [$this->slot('score'), $this->slot('position')]);
        self::assertSame([1 => 3, 2 => 0], $this->slot('points'));
        self::assertSame([1 => 3, 2 => 0], $this->points());
        self::assertSame($this->player, (int) DB::select('game_players', '[tournament_player_id]')->where('[game_id] = %i AND [vest] = 1', $this->row('game')->id)->fetchSingle(false));
        self::assertFalse($this->state('game')['sync']);
        $this->markSent('game');
        $this->cachePrint('game');

        // Bonus points turn the match
        [$status, $answer] = $this->web('play/' . $this->match . '/bonus', ['bonus' => [$this->teams[2] => 30000]]);
        self::assertSame([200, ['success' => true]], [$status, $answer]);
        self::assertSame([1 => 31350, 2 => 36250], $this->slot('score'));
        self::assertSame([1 => 2, 2 => 1], $this->slot('position'));
        self::assertSame([1 => 0, 2 => 3], $this->points());
        self::assertFalse($this->state('game')['sync']);
        self::assertSame(0, $this->cachedPrints());

        // The survival bonus of another mode counts for the match, on top of the bonus points
        self::assertSame(200, $this->post('game', 'changeMode', ['mode' => self::TEAM_SURVIVAL])[0]);
        self::assertSame([1 => 35350, 2 => 43250], $this->slot('score'));
        self::assertSame([1 => 0, 2 => 3], $this->points());
    }

    #[Test]
    public function a_score_typed_on_pairing_is_the_team_s_result_and_the_difference_its_bonus(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $this->addMatch();
        $teams = DB::select('game_teams', '[color], [id]')->where('[game_id] = %i', $this->row('game')->id)->fetchPairs('color', 'id', false);
        // As the form shows the scores, but the second one typed over
        $this->pair(['score' => [$teams[1] => 31350, $teams[2] => 7000]]);

        self::assertSame([1 => 31350, 2 => 6250], self::teamScores($this->state('game')));
        self::assertSame([1 => 31350, 2 => 7000], $this->slot('score'));
        self::assertSame([2 => 750], array_filter(DB::select('game_teams', '[color], [bonus]')->where('[game_id] = %i', $this->row('game')->id)->fetchPairs('color', 'bonus', false)));
        // It stays on top of the scores of another mode
        self::assertSame(200, $this->post('game', 'changeMode', ['mode' => self::TEAM_SURVIVAL])[0]);
        self::assertSame([1 => 35350, 2 => 14000], $this->slot('score'));
    }

    #[Test]
    public function an_older_survival_paired_with_its_scores_as_shown_gives_the_match_the_sum_of_its_players(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $this->post('game', 'changeMode', ['mode' => self::TEAM_SURVIVAL]);
        $game = $this->row('game')->id;
        // As older versions stored it: the bonus is in the players' scores, not in the teams'
        DB::query('UPDATE [game_teams] [t] SET [score] = [score] - 1000 * (SELECT COUNT(*) FROM [game_players] [p] WHERE [p.team_id] = [t.id]) WHERE [t.game_id] = %i', $game);
        DB::update('games', ['meta' => null], ['[id] = %i', $game]);
        $shown = DB::select('game_teams', '[id], [score]')->where('[game_id] = %i', $game)->fetchPairs('id', 'score', false);
        $this->addMatch();

        $this->pair(['score' => $shown]);

        self::assertSame([1 => 35350, 2 => 13250], $this->slot('score'));
        self::assertSame([1 => 35350, 2 => 13250], self::teamScores($this->state('game')));
        self::assertSame(0, (int) DB::select('game_teams', 'COUNT([bonus])')->where('[game_id] = %i', $game)->fetchSingle(false));
    }

    #[Test]
    public function pairing_keeps_a_team_score_that_is_not_the_sum_of_its_players(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $this->addMatch();
        $game = $this->row('game')->id;
        DB::query('UPDATE [game_teams] SET [score] = [score] + 1200 WHERE [game_id] = %i AND [color] = 1', $game);
        $shown = DB::select('game_teams', '[id], [score]')->where('[game_id] = %i', $game)->fetchPairs('id', 'score', false);

        $this->pair(['score' => $shown]);

        self::assertSame([1 => 32550, 2 => 6250], $this->slot('score'));
        self::assertSame([1 => 32550, 2 => 6250], self::teamScores($this->state('game')));
    }

    #[Test]
    public function a_match_of_three_teams_keeps_the_points_of_the_places_when_the_file_is_imported_again(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $this->addMatch();
        DB::update('tournaments', ['teams_in_game' => 3], ['[id_tournament] = %i', $this->tournament]);
        $this->pair();
        self::assertSame([1 => 3, 2 => 2], $this->points());

        $this->importAgain('game', self::TEAM_EVO5);

        self::assertSame([1 => 3, 2 => 2], $this->points());
    }

    #[Test]
    public function a_team_that_gets_its_bonus_on_pairing_takes_the_place_and_points_of_its_score(): void {
        $this->arrangeOldSurvivalOfSwappedPlaces();
        $this->addMatch();
        $game = $this->row('game')->id;
        $teams = DB::select('game_teams', '[id], [score], [position]')->where('[game_id] = %i', $game)->fetchAssoc('id', false);

        // As the form shows the teams
        $this->pair(['score' => array_column($teams, 'score', 'id'), 'position' => array_column($teams, 'position', 'id')]);

        self::assertSame([1 => 1, 2 => 2], $this->slot('position'));
        self::assertSame([1 => 3, 2 => 0], $this->points());
    }

    #[Test]
    public function bonus_points_do_not_come_back_with_a_match_played_again(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $this->addMatch();
        $this->pair();
        self::assertSame(200, $this->web('play/' . $this->match . '/bonus', ['bonus' => [$this->teams[2] => 30000]])[0]);
        self::assertSame(200, $this->web('play/' . $this->match . '/reset', [])[0]);
        $game = $this->row('game')->id;

        $this->pair(['score' => DB::select('game_teams', '[id], [score]')->where('[game_id] = %i', $game)->fetchPairs('id', 'score', false)]);

        self::assertSame([1 => 31350, 2 => 6250], $this->slot('score'));
    }

    #[Test]
    public function a_score_typed_wrong_on_pairing_is_shown_and_can_be_typed_again(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $this->addMatch();
        $teams = DB::select('game_teams', '[color], [id]')->where('[game_id] = %i', $this->row('game')->id)->fetchPairs('color', 'id', false);
        $this->pair(['score' => [$teams[1] => 31350, $teams[2] => 70000]]);
        self::assertSame(70000, $this->slot('score')[2]);

        // The form of the next pairing shows what the match has
        $page = InProcessClient::send('GET', '/tournament/' . $this->tournament . '/ops?result=' . $this->world()->code('game') . '&tournament_game=' . $this->match);
        self::assertMatchesRegularExpression('/name="score\[' . $teams[2] . '\]"[^>]*value="70000"/', (string) $page->getBody());
        $this->pair(['score' => [$teams[1] => 31350, $teams[2] => 6250], 'overwrite' => '1']);

        self::assertSame([1 => 31350, 2 => 6250], $this->slot('score'));
        self::assertSame(0, (int) DB::select('game_teams', 'COUNT([bonus])')->where('[game_id] = %i', $this->row('game')->id)->fetchSingle(false));
    }

    #[Test]
    public function places_typed_by_the_staff_stay_when_the_file_is_imported_again(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $this->addMatch();
        $teams = DB::select('game_teams', '[color], [id]')->where('[game_id] = %i', $this->row('game')->id)->fetchPairs('color', 'id', false);
        // A team disqualified by the staff
        $this->pair(['position' => [$teams[1] => 2, $teams[2] => 1]]);
        self::assertSame([1 => 0, 2 => 3], $this->points());

        $this->importAgain('game', self::TEAM_EVO5);

        self::assertSame([1 => 2, 2 => 1], $this->slot('position'));
        self::assertSame([1 => 0, 2 => 3], $this->points());
    }

    #[Test]
    public function a_result_corrected_on_the_match_stays_when_the_file_is_imported_again(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $this->addMatch();
        $this->pair();
        self::assertSame(200, $this->web('play/' . $this->match . '/results', [
            'teams' => [$this->slots[1] => ['score' => '100', 'points' => '0'], $this->slots[2] => ['score' => '200', 'points' => '3']],
        ])[0]);

        $this->importAgain('game', self::TEAM_EVO5);

        self::assertSame([1 => 100, 2 => 200], $this->slot('score'));
        self::assertSame([1 => 0, 2 => 3], $this->points());
    }

    #[Test]
    public function a_result_corrected_for_a_team_of_the_match_without_a_team_of_the_game_is_written(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $this->addMatch();
        $teams = DB::select('game_teams', '[color], [id]')->where('[game_id] = %i', $this->row('game')->id)->fetchPairs('color', 'id', false);
        // The second team of the game is left unpaired
        $this->pair(['team_map' => [$teams[1] => $this->slots[1], $teams[2] => '']]);
        self::assertSame($this->world()->code('game'), $this->matchCode());

        self::assertSame(200, $this->web('play/' . $this->match . '/results', [
            'teams' => [$this->slots[1] => ['score' => '100', 'points' => '3'], $this->slots[2] => ['score' => '50', 'points' => '1']],
        ])[0]);

        self::assertSame([1 => 100, 2 => 50], $this->slot('score'));
        self::assertSame([1 => 3, 2 => 1], $this->points());
    }

    /**
     * A match has one game: results corrected on it are kept with the game it has when they are written.
     */
    #[Test]
    #[Group('db-engine')]
    public function a_result_corrected_while_the_match_is_paired_anew_is_kept_with_the_new_game(): void {
        $this->arrange(['game' => self::TEAM_EVO5, 'other' => self::BASES_EVO5]);
        $this->addMatch();
        $this->pair();
        $other = $this->writeWhileHoldingTheGames($this->codeOfMatch('other'));

        self::assertSame(200, $this->web('play/' . $this->match . '/results', [
            'teams' => [$this->slots[1] => ['score' => '100', 'points' => '0'], $this->slots[2] => ['score' => '200', 'points' => '3']],
        ])[0]);

        $this->assertWaitedForTheOtherWrite();
        $this->finish($other);
        self::assertSame([1 => 100, 2 => 200], $this->slot('score'));
        self::assertStringContainsString('"match"', (string) $this->row('other')->meta);
        self::assertStringNotContainsString('"match"', (string) $this->row('game')->meta);
    }

    #[Test]
    public function the_game_of_a_match_is_refused_a_solo_mode(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $this->addMatch();
        $this->pair();
        $before = $this->state('game');

        [$status, $answer] = $this->post('game', 'changeMode', ['mode' => self::DEATHMATCH]);

        self::assertSame(
            [400, 'tournament_not_solo'],
            [$status, $answer['values']['reason']],
        );
        self::assertSame($before, $this->state('game'));
        self::assertSame([1 => 3, 2 => 0], $this->points());
    }

    #[Test]
    public function a_reset_match_and_its_game_forget_each_other(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $this->addMatch();
        $this->pair();
        $this->markSent('game');

        [$status, $answer] = $this->web('play/' . $this->match . '/reset', []);

        self::assertSame([200, ['status' => 'ok']], [$status, $answer]);
        self::assertSame([1 => null, 2 => null], $this->slot('score'));
        self::assertSame([1 => 0, 2 => 0], $this->points());
        self::assertNull(DB::select('tournament_games', '[code]')->where('[id_game] = %i', $this->match)->fetchSingle(false));
        $game = $this->row('game')->id;
        self::assertSame(0, (int) DB::select('game_teams', 'COUNT([tournament_team_id])')->where('[game_id] = %i', $game)->fetchSingle(false));
        self::assertSame(0, (int) DB::select('game_players', 'COUNT([tournament_player_id])')->where('[game_id] = %i', $game)->fetchSingle(false));
        self::assertFalse($this->state('game')['sync']);
        self::assertSame([200, ['status' => 'No results']], $this->web('play/' . $this->match . '/reset', []));
    }

    #[Test]
    public function a_pairing_and_bonus_points_stay_when_the_file_is_imported_again(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $this->addMatch();
        $this->pair();
        $this->web('play/' . $this->match . '/bonus', ['bonus' => [$this->teams[2] => 30000]]);

        $this->importAgain('game', self::TEAM_EVO5);

        $game = $this->row('game')->id;
        self::assertSame(
            [1 => $this->teams[1], 2 => $this->teams[2]],
            DB::select('game_teams', '[color], [tournament_team_id]')->where('[game_id] = %i', $game)->orderBy('color')->fetchPairs('color', 'tournament_team_id', false),
        );
        self::assertSame([2 => 30000], array_filter(DB::select('game_teams', '[color], [bonus]')->where('[game_id] = %i', $game)->fetchPairs('color', 'bonus', false)));
        self::assertSame($this->player, (int) DB::select('game_players', '[tournament_player_id]')->where('[game_id] = %i AND [vest] = 1', $game)->fetchSingle(false));
        self::assertSame([1 => 31350, 2 => 36250], $this->slot('score'));
        self::assertSame([1 => 0, 2 => 3], $this->points());
        self::assertSame([1 => 2, 2 => 1], array_map(static fn (array $team): int => $team['position'], $this->state('game')['teams']));
    }

    #[Test]
    public function a_match_taken_back_stays_taken_back_when_its_file_names_it(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $this->addMatch();
        // The console writes the file again with the match the game was loaded for
        $meta = ['tournament' => $this->tournament, 'tournament_game' => $this->match, 't1tournament' => $this->slots[1], 't2tournament' => $this->slots[2], 'p1tournament' => $this->player];
        $named = static function (string $content) use ($meta): string {
            $group = 'GROUP{,' . base64_encode((string) gzdeflate((string) gzdeflate(json_encode($meta, JSON_THROW_ON_ERROR)))) . '}#';
            return (string) preg_replace('/^GROUP\{[^}#]*\}#/m', $group, $content);
        };
        $this->importAgain('game', self::TEAM_EVO5, $named);
        $this->pair();
        self::assertSame(200, $this->web('play/' . $this->match . '/reset', [])[0]);

        $this->importAgain('game', self::TEAM_EVO5, $named);

        self::assertNull($this->matchCode());
        $game = $this->row('game')->id;
        self::assertSame(0, (int) DB::select('game_teams', 'COUNT([tournament_team_id])')->where('[game_id] = %i', $game)->fetchSingle(false));
        self::assertSame(0, (int) DB::select('game_players', 'COUNT([tournament_player_id])')->where('[game_id] = %i', $game)->fetchSingle(false));
        self::assertSame([1 => 0, 2 => 0], $this->points());
    }

    /**
     * A match has one game: a pairing decides from the match as it is once no other write runs.
     */
    #[Test]
    #[Group('db-engine')]
    public function a_match_paired_while_a_pairing_waits_is_not_taken_over(): void {
        $this->arrange(['game' => self::TEAM_EVO5, 'other' => self::BASES_EVO5]);
        $this->addMatch();
        $other = $this->writeWhileHoldingTheGames($this->codeOfMatch('other'));

        $response = $this->pairByCommand();

        $this->assertWaitedForTheOtherWrite();
        $this->finish($other);
        self::assertFalse($response);
        self::assertSame($this->world()->code('other'), $this->matchCode());
    }

    /**
     * A reset takes back the game the match has when it writes, never one it had before: no game keeps links of a match that is not its own.
     */
    #[Test]
    #[Group('db-engine')]
    public function a_reset_that_waits_for_a_new_pairing_takes_that_one_back(): void {
        $this->arrange(['game' => self::TEAM_EVO5, 'other' => self::BASES_EVO5]);
        $this->addMatch();
        $this->pair();
        $otherGame = $this->row('other')->id;
        $other = $this->writeWhileHoldingTheGames(
            $this->codeOfMatch('other'),
            'UPDATE game_teams SET tournament_team_id = ' . $this->teams[1] . ' WHERE game_id = ' . $otherGame . ' AND color = 1',
        );

        App::getServiceByType(CommandBus::class)?->dispatch(new ResetMatchCommand($this->match));

        $this->assertWaitedForTheOtherWrite();
        $this->finish($other);
        self::assertNull($this->matchCode());
        self::assertSame(0, (int) DB::select('game_teams', 'COUNT([tournament_team_id])')->where('[game_id] = %i', $otherGame)->fetchSingle(false));
    }

    #[Test]
    public function the_tournament_pages_are_forgotten_again_after_the_change_is_committed(): void {
        $cache = new class (new DevNullStorage(), null, false) extends Cache {
            /** @var list<string> The tags cleaned, and where the games were let go */
            public array $log = [];

            public function clean(?array $conditions = null): void {
                array_push($this->log, ...($conditions[self::Tags] ?? []));
                parent::clean($conditions);
            }
        };
        $this->replace(Cache::class, $cache);
        $this->rebuildApplication();
        $this->arrange(['game' => self::TEAM_EVO5]);
        $this->addMatch();
        $this->pair();
        $listening = true;
        DB::getConnection()->connection->onEvent[] = static function (Event $event) use (&$listening, $cache): void {
            if ($listening && str_contains($event->sql, 'RELEASE_LOCK')) {
                $cache->log[] = 'committed';
            }
        };

        foreach (['bonus' => ['bonus' => [$this->teams[2] => 100]], 'reset' => []] as $action => $body) {
            $cache->log = [];
            self::assertSame(200, $this->web('play/' . $this->match . '/' . $action, $body)[0]);
            // A page read between a clean inside the write and its commit keeps what it read
            $commit = array_search('committed', $cache->log, true);
            self::assertIsInt($commit, $action);
            $after = array_slice($cache->log, $commit);
            foreach (['tournament/' . $this->tournament . '/players/results', 'tournament_games', 'tournament_games/' . $this->match] as $tag) {
                self::assertContains($tag, $after, $action);
            }
        }
        $listening = false;
    }

    #[Test]
    public function a_reset_of_a_match_whose_game_is_gone_answers_that_there_are_no_results(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $this->addMatch();
        DB::update('tournament_games', ['code' => 'ggone'], ['[id_game] = %i', $this->match]);

        self::assertSame([200, ['status' => 'No results']], $this->web('play/' . $this->match . '/reset', []));
    }

    /** Another request pairs the game with the match */
    private function codeOfMatch(string $game): string {
        return "UPDATE tournament_games SET code = '" . $this->world()->code($game) . "' WHERE id_game = " . $this->match;
    }

    private function matchCode(): ?string {
        $code = DB::select('tournament_games', '[code]')->where('[id_game] = %i', $this->match)->fetchSingle(false);
        return $code === null ? null : (string) $code;
    }

    /** @return bool Whether the pairing of the game `game`, without overwriting, was made */
    private function pairByCommand(): bool {
        $teams = [];
        foreach (DB::select('game_teams', '[id], [color]')->where('[game_id] = %i', $this->row('game')->id)->fetchPairs('id', 'color', false) as $team => $color) {
            $teams[$team] = $this->slots[$color];
        }
        try {
            $response = App::getServiceByType(CommandBus::class)?->dispatch(
                new PairStoredMatchCommand($this->tournament, $this->world()->code('game'), $this->match, $teams, [], [], [], false),
            );
        } catch (RuntimeException) {
            return false;
        }

        return $response?->success === true;
    }

    private function addMatch(): void {
        DB::insert('tournaments', ['name' => 'Hand edit', 'format' => 'TEAM', 'start' => new DateTimeImmutable()]);
        $this->tournament = (int) DB::getInsertId();
        DB::insert('tournament_games', ['id_tournament' => $this->tournament, 'start' => new DateTimeImmutable()]);
        $this->match = (int) DB::getInsertId();
        foreach ([1, 2] as $color) {
            DB::insert('tournament_teams', ['id_tournament' => $this->tournament, 'name' => 'Team ' . $color, 'points' => 0]);
            $this->teams[$color] = (int) DB::getInsertId();
            DB::insert('tournament_game_teams', ['id_game' => $this->match, 'key' => $color, 'id_team' => $this->teams[$color]]);
            $this->slots[$color] = (int) DB::getInsertId();
        }
        DB::insert('tournament_players', ['id_tournament' => $this->tournament, 'id_team' => $this->teams[1], 'nickname' => 'One']);
        $this->player = (int) DB::getInsertId();
        ModelRepository::clearInstances();
    }

    /**
     * Pairs the game with the match as the operations page of the tournament does.
     *
     * @param array<string,mixed> $typed Fields of the form besides the pairs
     */
    private function pair(array $typed = []): int {
        $game = $this->row('game')->id;
        $teams = [];
        foreach (DB::select('game_teams', '[id], [color]')->where('[game_id] = %i', $game)->fetchPairs('id', 'color', false) as $team => $color) {
            $teams[$team] = $this->slots[$color];
        }
        $player = (int) DB::select('game_players', '[id]')->where('[game_id] = %i AND [vest] = 1', $game)->fetchSingle(false);
        [$status] = $this->web('ops/pair', array_replace([
            'result_code'     => $this->world()->code('game'),
            'tournament_game' => $this->match,
            'team_map'        => $teams,
            'player_map'      => [$player => $this->player],
        ], $typed));

        return $status;
    }

    /**
     * @param array<string,mixed> $body
     *
     * @return array{int, array<array-key,mixed>|null}
     */
    private function web(string $path, array $body): array {
        ModelRepository::clearInstances();
        $response = InProcessClient::send('POST', '/tournament/' . $this->tournament . '/' . $path, json_encode($body, JSON_THROW_ON_ERROR));
        ModelRepository::clearInstances();
        // The save of a match prints what it saves (App\Competition\Models\Game::saveTeams())
        $json = json_decode((string) $response->getBody(), true);

        return [$response->getStatusCode(), is_array($json) ? $json : null];
    }

    /** @return array<int,int|null> A column of the slots of the match, by colour */
    private function slot(string $column): array {
        $values = [];
        foreach ($this->slots as $color => $slot) {
            $value = DB::select('tournament_game_teams', '%n', $column)->where('[id_game_team] = %i', $slot)->fetchSingle(false);
            $values[$color] = $value === null ? null : (int) $value;
        }

        return $values;
    }

    /** @return array<int,int> Points of the tournament teams, by colour */
    private function points(): array {
        return array_map(
            static fn (int $team): int => (int) DB::select('tournament_teams', '[points]')->where('[id_team] = %i', $team)->fetchSingle(false),
            $this->teams,
        );
    }
}
