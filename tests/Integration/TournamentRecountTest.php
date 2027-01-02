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
use App\Game\Application\UnifiedGamesSwitch;
use App\Game\Application\View\GameViews;
use App\Game\Infrastructure\ReadOnlyRun;
use DateTimeImmutable;
use Lsr\Caching\Cache;
use Lsr\Db\DB;
use Lsr\Orm\ModelRepository;
use Nette\Caching\Cache as NetteCache;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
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

    #[Test]
    #[DataProvider('tables')]
    public function wrong_matches_are_listed_and_stored_only_when_asked(bool $unified): void {
        $this->unified = $unified;
        $this->arrange();
        $stored = $this->points();

        $listed = $this->recount([]);

        self::assertSame($stored, $this->points(), 'Nothing is written without --write');
        foreach (['XY' => [3, 0], 'XZ' => [3, 0], 'YZ' => [3, 0], 'final' => [0, 3]] as $match => [$first, $second]) {
            self::assertMatchesRegularExpression($this->row($match, $first, $second), $listed, $match);
        }
        self::assertStringNotContainsString('| ' . $this->matches['real'] . ' ', $listed, 'A real draw is no fault');
        self::assertStringContainsString('typed by hand', $listed);
        // The final got Y, by the right points it is X's
        self::assertStringContainsString(
            'Drawn from wrong results: group Final (matches played: 1) got Team Y from A; the right results send Team X.',
            $listed,
        );
        self::assertStringContainsString('Matches with wrong points: 4, left as they are: 1, later rounds to decide about: 1.', $listed);

        $final = $this->finalists();
        $this->recount(['--write' => true]);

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

    /** @param array<string,mixed> $options */
    private function recount(array $options): string {
        self::forget();
        $command = new CommandTester(new RecountCommand(
            new MatchRecount(
                new UnifiedGamesSwitch($this->unified),
                self::service(GameViews::class),
                self::service(TournamentProvider::class),
                self::service(StoredMatchResults::class),
            ),
            self::service(ReadOnlyRun::class),
        ));
        self::assertSame(0, $command->execute($options + ['--tournament' => (string) $this->tournament]), $command->getDisplay());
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
