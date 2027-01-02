<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Cli\Commands\Tournament\RecountCommand;
use App\Competition\Models\Group;
use App\Competition\Models\Team;
use App\Competition\Models\Tournament;
use App\Competition\Services\MatchRecount;
use App\Competition\Services\StoredMatchResults;
use App\Competition\Services\TournamentProvider;
use App\Core\App;
use App\Game\Application\GameWriteLock;
use App\Game\Application\UnifiedGamesSwitch;
use App\Game\Application\View\GameViews;
use App\Game\Infrastructure\ReadOnlyRun;
use Closure;
use DateTimeImmutable;
use Lsr\Caching\Cache;
use Lsr\Db\DB;
use Lsr\Orm\ModelRepository;
use Nette\Caching\Cache as NetteCache;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `tournament:recount` on matches stored as a draw although one team won, on both kinds of game tables.
 *
 * The tournament: teams X, Y and Z play each other, the best of them goes to the final against W. X wins both of its
 * matches narrowly and Y beats Z by far, so with a draw everywhere Y leads by score and gets the final instead of X.
 * Beside them a real draw, and a draw over other scores than the game's, which somebody typed.
 *
 * Needs an installed database made for tests and Redis; run with `composer test:db`. What it writes it deletes.
 */
final class TournamentRecountTest extends TestCase
{
    private ?int $tournament = null;
    /** @var array<string,int> */
    private array $teams = [];
    /** @var array<string,int> */
    private array $groups = [];
    /** @var array<string,int> */
    private array $matches = [];
    /** @var list<string> */
    private array $codes = [];
    private bool $unified = false;

    protected function setUp(): void {
        if (getenv('LAC_TEST_DB') !== '1') {
            self::markTestSkipped('Needs an installed database, run with composer test:db.');
        }
    }

    protected function tearDown(): void {
        if ($this->tournament !== null) {
            DB::delete(Tournament::TABLE, ['[id_tournament] = %i', $this->tournament]);
        }
        if ($this->codes !== []) {
            DB::delete($this->unified ? 'games' : 'evo6_games', ['[code] IN %in', $this->codes]);
        }
        self::forget();
    }

    /** @return iterable<string, array{bool}> */
    public static function tables(): iterable {
        yield 'per-system game tables' => [false];
        yield 'unified game tables' => [true];
    }

    /** @return iterable<string, array{bool,string}> */
    public static function failures(): iterable {
        foreach (self::tables() as $name => [$unified]) {
            yield $name . ', the points of a match' => [$unified, 'tournament_game_teams'];
            yield $name . ', the total of a team' => [$unified, Team::TABLE];
        }
    }

    #[Test]
    #[DataProvider('tables')]
    public function wrong_matches_are_listed_and_stored_only_when_asked(bool $unified): void {
        $this->unified = $unified;
        $this->arrange();
        DB::update(Tournament::TABLE, ['id_public' => 123456], ['[id_tournament] = %i', $this->tournament]);
        $stored = $this->points();

        $listed = $this->recount([]);

        self::assertSame($stored, $this->points(), 'Nothing is written without --write');
        foreach (['XY' => [3, 0], 'XZ' => [3, 0], 'YZ' => [3, 0], 'final' => [0, 3]] as $match => [$first, $second]) {
            self::assertMatchesRegularExpression($this->row($match, $first, $second), $listed, $match);
        }
        self::assertStringNotContainsString('| ' . $this->matches['real'] . ' ', $listed, 'A real draw is no fault');
        self::assertStringContainsString('typed by hand', $listed);
        self::assertStringContainsString('also after the move to the unified tables', $listed);
        // The final got Y, by the right points it is X's
        self::assertStringContainsString(
            'Drawn from wrong results: group Final (matches played: 1) got Team Y from A; the right results send Team X.',
            $listed,
        );
        self::assertStringContainsString('Matches with wrong points: 4, left as they are: 1, later rounds to decide about: 1.', $listed);

        $final = $this->finalists();
        $written = $this->recount(['--write' => true]);
        // LaserLiga is not sent anything by the command: it names the request that does
        self::assertStringContainsString('POST /api/tournament/' . $this->tournament . '/sync/games', $written);

        self::assertSame(
            ['XY' => [3, 0], 'XZ' => [3, 0], 'YZ' => [3, 0], 'final' => [0, 3], 'real' => [1, 1], 'typed' => [1, 1]],
            $this->points(),
        );
        // X: two wins. Y: a win and the typed draw. Z: the real draw. W: the final, the real draw and the typed one.
        self::assertSame(['X' => 6, 'Y' => 4, 'Z' => 1, 'W' => 5], $this->standings());
        self::assertSame($final, $this->finalists(), 'A later round is never drawn again');

        $again = $this->recount([]);
        self::assertStringContainsString('Matches with wrong points: 0, left as they are: 1, later rounds to decide about: 0.', $again);
    }

    /** A failed save of either kind leaves all the points and totals as they were */
    #[Test]
    #[DataProvider('failures')]
    public function nothing_is_stored_when_a_save_fails(bool $unified, string $table): void {
        $this->unified = $unified;
        $this->arrange();
        $points = $this->points();
        $standings = $this->standings();
        // The second match of the list, or the last team: something is saved before it
        $row = $table === Team::TABLE
            ? 'NEW.id_team = ' . $this->teams['W']
            : 'NEW.id_game = ' . $this->matches['XZ'];
        DB::getConnection()->query(
            'CREATE TRIGGER recount_refused BEFORE UPDATE ON %n FOR EACH ROW IF ' . $row
            . " THEN SIGNAL SQLSTATE '45000'; END IF",
            $table,
        );
        try {
            $written = $this->recount(['--write' => true], Command::FAILURE);
        } finally {
            DB::getConnection()->query('DROP TRIGGER recount_refused');
        }

        self::assertStringContainsString('Nothing was stored', $written);
        self::assertStringNotContainsString('are stored', $written);
        self::assertSame($points, $this->points());
        self::assertSame($standings, $this->standings());
    }

    #[Test]
    #[DataProvider('tables')]
    public function a_match_changed_after_it_was_listed_is_left(bool $unified): void {
        $this->unified = $unified;
        $this->arrange();
        // The staff reset one match and correct the score of another between the list and the write
        $output = new class (function (): void {
            DB::update('tournament_games', ['code' => null], ['[id_game] = %i', $this->matches['XY']]);
            DB::update('tournament_game_teams', ['score' => null, 'points' => null], ['[id_game] = %i', $this->matches['XY']]);
            DB::update(
                'tournament_game_teams',
                ['score' => 1100],
                ['[id_game] = %i AND [id_team] = %i', $this->matches['XZ'], $this->teams['X']],
            );
        }) extends BufferedOutput {
            public function __construct(private readonly Closure $listed) {
                parent::__construct();
            }

            protected function doWrite(string $message, bool $newline): void {
                parent::doWrite($message, $newline);
                if (str_starts_with($message, 'Matches with wrong points')) {
                    ($this->listed)();
                }
            }
        };

        self::forget();
        $code = $this->command()->run(
            new ArrayInput(['--write' => true, '--tournament' => (string) $this->tournament]),
            $output,
        );
        $written = $output->fetch();
        self::forget();

        self::assertSame(Command::SUCCESS, $code, $written);
        self::assertStringContainsString(
            sprintf('matches #%d, #%d.', $this->matches['XY'], $this->matches['XZ']),
            $written,
        );
        $points = $this->points();
        self::assertSame([0, 0], $points['XY'], 'A reset match gets no points');
        self::assertSame([1, 1], $points['XZ']);
        self::assertSame([3, 0], $points['YZ']);
        self::assertSame([0, 3], $points['final']);
        // X: only the corrected match left as it was. Y: a win and the typed draw. Z: that match and the real draw.
        self::assertSame(['X' => 1, 'Y' => 4, 'Z' => 2, 'W' => 5], $this->standings());
    }

    #[Test]
    #[DataProvider('tables')]
    public function a_draw_by_a_bonus_is_no_fault(bool $unified): void {
        $this->unified = $unified;
        $this->arrange();
        $this->match('bonus', 'Side', 'Z', 'W', [1000, 900]);
        $game = DB::select($unified ? 'games' : 'evo6_games', $unified ? '[id]' : '[id_game]')
            ->where('[code] = %s', 'recount-bonus')
            ->fetchSingle(false);
        DB::update(
            $unified ? 'game_teams' : 'evo6_teams',
            ['bonus' => 100],
            ['%n = %i AND [color] = 1', $unified ? 'game_id' : 'id_game', $game],
        );
        DB::update(
            'tournament_game_teams',
            ['score' => 1000],
            ['[id_game] = %i AND [id_team] = %i', $this->matches['bonus'], $this->teams['W']],
        );

        $written = $this->recount(['--write' => true]);

        self::assertStringNotContainsString('| ' . $this->matches['bonus'] . ' ', $written);
        self::assertSame(
            [1, 1],
            array_map(intval(...), array_values(DB::select('tournament_game_teams', '[id_game_team], [points]')
                ->where('[id_game] = %i', $this->matches['bonus'])
                ->orderBy('key')
                ->fetchPairs('id_game_team', 'points', false))),
        );
    }

    /** Only the unified tables keep the mark of a result corrected on the match */
    #[Test]
    public function a_result_the_staff_typed_for_the_match_is_left(): void {
        $this->unified = true;
        $this->arrange();
        $slots = DB::select('tournament_game_teams', '[id_game_team], [score]')
            ->where('[id_game] = %i', $this->matches['XY'])
            ->fetchPairs('id_game_team', 'score', false);
        $hand = array_map(static fn (int $score): array => ['points' => 1, 'score' => $score], $slots);
        DB::update(
            'games',
            ['meta' => json_encode(['legacy' => ['hand' => ['match' => $hand]]], JSON_THROW_ON_ERROR)],
            ['[code] = %s', 'recount-XY'],
        );

        $written = $this->recount(['--write' => true]);

        self::assertStringContainsString('results typed by the staff', $written);
        $points = $this->points();
        self::assertSame([1, 1], $points['XY']);
        self::assertSame([3, 0], $points['XZ']);
    }

    private function arrange(): void {
        self::forget();
        DB::insert(Tournament::TABLE, ['name' => 'Recount', 'format' => 'TEAM', 'start' => new DateTimeImmutable('2022-09-18 10:00')]);
        $this->tournament = DB::getInsertId();
        foreach (['X', 'Y', 'Z', 'W'] as $team) {
            DB::insert(Team::TABLE, ['id_tournament' => $this->tournament, 'name' => 'Team ' . $team]);
            $this->teams[$team] = DB::getInsertId();
        }
        foreach (['A' => 'Kvalifikace', 'Side' => 'Kvalifikace', 'Final' => 'Finále'] as $name => $round) {
            DB::insert(Group::TABLE, ['id_tournament' => $this->tournament, 'name' => $name, 'round' => $round]);
            $this->groups[$name] = DB::getInsertId();
        }

        $this->match('XY', 'A', 'X', 'Y', [1000, 900]);
        $this->match('XZ', 'A', 'X', 'Z', [1000, 900]);
        $this->match('YZ', 'A', 'Y', 'Z', [5000, 0]);
        $this->match('real', 'Side', 'Z', 'W', [500, 500]);
        $this->match('typed', 'Side', 'Y', 'W', [100, 200]);
        DB::update('tournament_game_teams', ['score' => 300], ['[id_game] = %i', $this->matches['typed']]);

        // The first of group A goes to the final, into the slot of key 0
        DB::insert('tournament_progressions', [
            'id_tournament' => $this->tournament,
            'id_group_from' => $this->groups['A'],
            'id_group_to'   => $this->groups['Final'],
            'start'         => 0,
            'length'        => 1,
            'keys'          => '[0]',
        ]);
        $this->match('final', 'Final', null, 'W', null);

        $provider = self::service(TournamentProvider::class);
        $tournament = Tournament::get((int) $this->tournament);
        $provider->recalcTeamPoints($tournament);
        $provider->progress($tournament);
        self::forget();
        self::assertSame([$this->teams['Y'], $this->teams['W']], $this->finalists(), 'The draws send Y to the final');
        $this->play('final', ['Y', 'W'], [100, 200]);
    }

    /**
     * A match of the tournament with the draw the import gave it.
     *
     * @param array{int,int}|null $scores Null for a match not played yet
     */
    private function match(string $name, string $group, ?string $first, string $second, ?array $scores): void {
        DB::insert('tournament_games', [
            'id_tournament' => $this->tournament,
            'id_group'      => $this->groups[$group],
            'start'         => new DateTimeImmutable('2022-09-18 10:00 + ' . count($this->matches) . ' hours'),
        ]);
        $this->matches[$name] = DB::getInsertId();
        foreach ([$first, $second] as $key => $team) {
            DB::insert('tournament_game_teams', [
                'id_game' => $this->matches[$name],
                'key'     => $key,
                'id_team' => $team === null ? null : $this->teams[$team],
            ]);
        }
        if ($first !== null && $scores !== null) {
            $this->play($name, [(string) $first, $second], $scores);
        }
    }

    /**
     * @param array{string,string} $teams
     * @param array{int,int}       $scores
     */
    private function play(string $match, array $teams, array $scores): void {
        $code = 'recount-' . $match;
        $this->codes[] = $code;
        $game = [
            'code'      => $code,
            'start'     => new DateTimeImmutable('2022-09-18 10:00 + ' . count($this->codes) . ' hours'),
            'end'       => new DateTimeImmutable('2022-09-18 10:15 + ' . count($this->codes) . ' hours'),
            'game_type' => 'TEAM',
        ];
        DB::insert($this->unified ? 'games' : 'evo6_games', $this->unified ? ['system' => 'evo6'] + $game : ['id_mode' => 1] + $game);
        $id = DB::getInsertId();
        foreach ($teams as $color => $team) {
            $row = ['color' => $color, 'score' => $scores[$color], 'position' => $scores[$color] >= $scores[1 - $color] ? 1 : 2, 'name' => $team];
            DB::insert(
                $this->unified ? 'game_teams' : 'evo6_teams',
                $row + ($this->unified ? ['game_id' => $id, 'tournament_team_id' => $this->teams[$team]] : ['id_game' => $id, 'id_tournament_team' => $this->teams[$team]]),
            );
            DB::update(
                'tournament_game_teams',
                ['score' => $scores[$color], 'points' => 1, 'position' => $row['position']],
                ['[id_game] = %i AND [id_team] = %i', $this->matches[$match], $this->teams[$team]],
            );
        }
        DB::update('tournament_games', ['code' => $code], ['[id_game] = %i', $this->matches[$match]]);
        self::forget();
    }

    private function command(): RecountCommand {
        return new RecountCommand(
            new MatchRecount(
                new UnifiedGamesSwitch($this->unified),
                self::service(GameViews::class),
                self::service(TournamentProvider::class),
                self::service(StoredMatchResults::class),
                self::service(GameWriteLock::class),
            ),
            self::service(ReadOnlyRun::class),
        );
    }

    /** @param array<string,mixed> $options */
    private function recount(array $options, int $expected = Command::SUCCESS): string {
        self::forget();
        $command = new CommandTester($this->command());
        self::assertSame(
            $expected,
            $command->execute($options + ['--tournament' => (string) $this->tournament]),
            $command->getDisplay(),
        );
        self::forget();

        return $command->getDisplay();
    }

    /** The two lines of a match in the table: each team with its score, the draw and its right points */
    private function row(string $match, int $first, int $second): string {
        return '/\| ' . $this->matches[$match] . ' .*\| 1 +\| ' . $first . ' +\|.*\n\| +\|.*\| 1 +\| ' . $second . ' +\|/';
    }

    /** @return array<string,list<int>> Points of both teams by match, in the order of the slots */
    private function points(): array {
        $points = [];
        foreach (['XY', 'XZ', 'YZ', 'final', 'real', 'typed'] as $match) {
            $points[$match] = array_map(
                intval(...),
                array_values(DB::select('tournament_game_teams', '[id_game_team], [points]')
                    ->where('[id_game] = %i', $this->matches[$match])
                    ->orderBy('key')
                    ->fetchPairs('id_game_team', 'points', false)),
            );
        }

        return $points;
    }

    /** @return array<string,int> */
    private function standings(): array {
        $standings = [];
        foreach ($this->teams as $name => $id) {
            $standings[$name] = (int) DB::select(Team::TABLE, '[points]')->where('[id_team] = %i', $id)->fetchSingle(false);
        }

        return $standings;
    }

    /** @return list<int> */
    private function finalists(): array {
        return array_map(
            intval(...),
            array_values(DB::select('tournament_game_teams', '[key], [id_team]')
                ->where('[id_game] = %i', $this->matches['final'])
                ->orderBy('key')
                ->fetchPairs('key', 'id_team', false)),
        );
    }

    private static function forget(): void {
        $cache = App::getService('cache');
        assert($cache instanceof Cache);
        $cache->clean([NetteCache::All => true]);
        ModelRepository::clearInstances();
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return T
     */
    private static function service(string $type): object {
        $service = App::getServiceByType($type);
        assert($service !== null);

        return $service;
    }
}
