<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Competition\Models\Group;
use App\Competition\Models\Player;
use App\Competition\Models\Team;
use App\Competition\Models\Tournament;
use App\Core\App;
use App\CQRS\CommandHandlers\ImportResultFileCommandHandler;
use App\CQRS\Commands\ImportResultFileCommand;
use App\DataObjects\Import\ResultFileImportStatus;
use App\Game\Application\UnifiedGamesSwitch;
use App\GameModels\Vest;
use App\Services\ImportService;
use App\Services\ResultFileImporter;
use App\Services\ResultFileImportFinalizer;
use App\Services\ResultFileRewriteCheck;
use App\Services\ResultPrintService;
use App\Services\ResultsDirectoryScanner;
use App\Services\ResultsPrecacheService;
use App\Tasks\GameHighlightsTask;
use Lsr\Caching\Cache;
use Lsr\CQRS\CommandBus;
use Lsr\Db\DB;
use Lsr\Orm\ModelRepository;
use Lsr\Roadrunner\Tasks\TaskProducer;
use Nette\Caching\Cache as NetteCache;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Redis;
use Tests\Support\InProcessClient;

/**
 * A tournament on a new installation, through the pages of the application: created, its teams entered, drawn and its
 * first round loaded into the console and imported back. The database has only what the installer made.
 *
 * Needs an installed database made for tests and Redis; run with `composer test:db`. The test runs in a transaction that
 * is rolled back.
 */
final class TournamentFreshInstallTest extends TestCase
{
    /** Two packs (vests 10 and 18) of the teams 3 and 2; the latter loses. */
    private const string RESULT = __DIR__ . '/../Golden/games/evo6-0602022-fs-0126-01-t-dm-13-bm.game';

    /** The services that hold the switch to the unified game tables, made again when it is turned. */
    private const array SWITCHED = [
        UnifiedGamesSwitch::class,
        ImportResultFileCommandHandler::class,
        ResultFileImporter::class,
        ResultFileImportFinalizer::class,
        ResultFileRewriteCheck::class,
        ImportService::class,
        CommandBus::class,
        ResultPrintService::class,
        GameHighlightsTask::class,
    ];

    private bool $switched = false;
    private string $loadDir = LMX_DIR . 'games/';
    private bool $madeLoadDir = false;
    /** @var list<string> */
    private array $files = [];
    private ?object $precache = null;

    protected function setUp(): void {
        if (getenv('LAC_TEST_DB') !== '1') {
            self::markTestSkipped('Needs an installed database, run with composer test:db.');
        }
        DB::getConnection()->begin();
        if ( ! is_dir($this->loadDir)) {
            mkdir($this->loadDir, 0777, true);
            $this->madeLoadDir = true;
        }
    }

    protected function tearDown(): void {
        if (getenv('LAC_TEST_DB') !== '1') {
            return;
        }
        if ($this->precache !== null) {
            App::getContainer()->removeService('resultPrecache');
            App::getContainer()->addService('resultPrecache', $this->precache);
        }
        DB::getConnection()->rollback();
        if ($this->switched) {
            $this->unified(false);
        }
        ModelRepository::clearInstances();
        $cache = App::getService('cache');
        assert($cache instanceof Cache);
        $cache->clean([NetteCache::All => true]);
        foreach ($this->files as $file) {
            @unlink($file);
        }
        @unlink($this->loadDir . '0000.game');
        if ($this->madeLoadDir) {
            rmdir($this->loadDir);
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function tables(): iterable {
        yield 'per-system game tables' => [false];
        yield 'unified game tables' => [true];
    }

    #[Test]
    #[DataProvider('tables')]
    public function a_team_tournament_is_drawn_its_first_round_is_won_and_the_finals_follow(bool $unified): void {
        if ($unified) {
            $this->switched = true;
            $this->unified(true);
        }
        // The page of a match offers each player a pack of the Evo5 console; the installer adds none
        DB::delete(Vest::TABLE, ['1 = 1']);
        $console = DB::select('systems', '[id_system]')->where('[type] = %s', 'evo5')->fetchSingle(false);
        foreach ([10, 18] as $number) {
            DB::insert(Vest::TABLE, ['id_system' => $console, 'vest_num' => $number]);
        }
        // The installer adds an Evo5 console only, and a match of a tournament is always loaded into an Evo6 one
        DB::insert('systems', ['name' => 'Evo6', 'type' => 'evo6', 'system_ip' => '', 'results_dir' => '', 'game_load_dir' => '', 'music_dir' => '']);
        $tournament = $this->createTournament('TEAM');
        $teams = [];
        foreach (range(0, 3) as $i) {
            $teams["t{$i}"] = [
                'name'    => 'Team ' . $i,
                'players' => ["p{$i}" => ['name' => 'Name', 'surname' => 'Surname', 'nickname' => 'Player ' . $i]],
            ];
        }
        $this->post("/tournament/{$tournament}/teams", ['teams' => $teams]);

        // Two qualification groups whose first teams meet in one final and the others in another
        $drawn = $this->draw($tournament);
        self::assertSame(200, $drawn->getStatusCode(), (string) $drawn->getBody());

        $groups = DB::select(Group::TABLE, '[id_group], [round], [name]')
            ->where('[id_tournament] = %i', $tournament)
            ->orderBy('id_group')
            ->fetchAll(cache: false);
        self::assertSame(['Kvalifikace', 'Kvalifikace', 'Finále', 'Finále'], array_column($groups, 'round'));
        $firstRound = [(int) $groups[0]->id_group, (int) $groups[1]->id_group];
        $finals = [(int) $groups[2]->id_group, (int) $groups[3]->id_group];

        $matches = DB::select('tournament_games', '[id_game]')
            ->where('[id_group] IN %in', $firstRound)
            ->orderBy('start')
            ->fetchPairs(cache: false);
        self::assertCount(2, $matches);
        foreach (array_values($matches) as $i => $match) {
            $this->play($tournament, (int) $match, $i);
        }

        $winners = $losers = [];
        foreach ($matches as $match) {
            $code = DB::select('tournament_games', '[code]')->where('[id_game] = %i', $match)->fetchSingle(false);
            self::assertNotEmpty($code, 'The match has its game');
            $results = DB::select('tournament_game_teams', '[id_team], [position], [score], [points]')
                ->where('[id_game] = %i', $match)
                ->orderBy('position')
                ->fetchAll(cache: false);
            // The higher score wins the match: 3 points, the other team none
            self::assertSame(
                [[1, 200, 3], [2, -100, 0]],
                array_map(static fn ($row) => [(int) $row->position, (int) $row->score, (int) $row->points], $results),
            );
            $winners[] = (int) $results[0]->id_team;
            $losers[] = (int) $results[1]->id_team;
        }
        $standings = DB::select(Team::TABLE, '[id_team], [points]')
            ->where('[id_tournament] = %i', $tournament)
            ->fetchPairs(cache: false);
        foreach ([3 => $winners, 0 => $losers] as $points => $ranked) {
            foreach ($ranked as $team) {
                self::assertSame($points, (int) $standings[$team]);
            }
        }

        $this->post("/tournament/{$tournament}/progress", []);
        // The winners meet in the first final, the others in the second
        foreach ([$winners, $losers] as $i => $expected) {
            $finalists = array_map(
                intval(...),
                array_values(DB::select(['tournament_game_teams', 'gt'], '[gt].[id_team]')
                    ->join('tournament_games', 'g')->on('[g].[id_game] = [gt].[id_game]')
                    ->where('[g].[id_group] = %i', $finals[$i])
                    ->fetchPairs(cache: false)),
            );
            self::assertEqualsCanonicalizing($expected, $finalists);
        }

        foreach (['', '/rozlos', '/results', '/play'] as $page) {
            self::assertSame(200, $this->get("/tournament/{$tournament}{$page}")->getStatusCode(), $page);
        }
    }

    /**
     * A solo tournament takes players but no draw: the draw, its matches, their results and the progressions are all of
     * teams (`tournament_game_teams`), and nothing draws players into `tournament_game_players`.
     */
    #[Test]
    public function a_solo_tournament_is_created_and_takes_players_but_is_not_drawn(): void {
        $tournament = $this->createTournament('SOLO');
        $players = [];
        foreach (range(0, 3) as $i) {
            $players["p{$i}"] = ['name' => 'Name', 'surname' => 'Surname', 'nickname' => 'Player ' . $i];
        }
        $this->post("/tournament/{$tournament}/players", ['players' => $players]);

        self::assertSame(
            4,
            DB::select(Player::TABLE, '*')->where('[id_tournament] = %i', $tournament)->count(cache: false),
        );
        foreach (['', '/rozlos', '/players'] as $page) {
            self::assertSame(200, $this->get("/tournament/{$tournament}{$page}")->getStatusCode(), $page);
        }

        // There are no teams to draw: the draw is refused, not broken
        self::assertSame(400, $this->draw($tournament)->getStatusCode());

        self::assertSame(0, DB::select(Group::TABLE, '*')->where('[id_tournament] = %i', $tournament)->count(cache: false));
        self::assertSame(0, DB::select(Team::TABLE, '*')->where('[id_tournament] = %i', $tournament)->count(cache: false));
    }

    private function unified(bool $on): void {
        $container = App::getContainer();
        foreach (self::SWITCHED as $type) {
            foreach ($container->findByType($type) as $name) {
                $container->removeService($name);
            }
        }
        $container->addService('game.unifiedSwitch', new UnifiedGamesSwitch($on));
        $cache = App::getService('cache');
        assert($cache instanceof Cache);
        $cache->clean([NetteCache::All => true]);
        ModelRepository::clearInstances();
    }

    private function createTournament(string $format): int {
        $name = 'Fresh ' . $format;
        $response = $this->post('/tournament/create', [
            'name'          => $name,
            'start'         => '2022-09-18 10:00',
            'format'        => $format,
            'team_size'     => 1,
            'teams_in_game' => 2,
        ]);
        self::assertSame(302, $response->getStatusCode(), (string) $response->getBody());

        return (int) DB::select(Tournament::TABLE, '[id_tournament]')->where('[name] = %s', $name)->fetchSingle(false);
    }

    private function draw(int $tournament): ResponseInterface {
        // The draw prints what it inserts
        ob_start();
        try {
            return $this->post("/tournament/{$tournament}/rozlos", ['tournament-type' => '2grr']);
        } finally {
            ob_end_clean();
        }
    }

    /**
     * Loads a match into the console and imports the result the console would send back: the recorded game with the
     * mode of the load, and the group (it carries the match), the packs and the teams of the load file.
     */
    private function play(int $tournament, int $match, int $order): void {
        $teams = DB::select('tournament_game_teams', '[id_team]')
            ->where('[id_game] = %i', $match)
            ->orderBy('id_game_team')
            ->fetchPairs(cache: false);
        self::assertCount(2, $teams);
        $players = [];
        // The first team of a match plays as the console's team 1, the second as team 2
        foreach (array_values($teams) as $i => $team) {
            $player = (int) DB::select(Player::TABLE, '[id_player]')->where('[id_team] = %i', $team)->fetchSingle(false);
            $color = $i + 1;
            $players[$player] = ['vest' => $color === 2 ? 10 : 18, 'name' => 'Player', 'team' => $color];
        }
        $response = $this->post("/tournament/{$tournament}/play/{$match}", ['player' => $players]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        // The answer names the mode the console starts; the import trusts the load's metadata only with it
        $mode = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)['values']['mode'];

        $load = (string) file_get_contents($this->loadDir . '0000.game');
        $result = (string) file_get_contents(self::RESULT);
        foreach (['GROUP', 'PACK', 'TEAM'] as $row) {
            // The last row of a load file ends it without a line break
            self::assertGreaterThan(0, preg_match_all('/^' . $row . '\{.*\}#/m', $load, $loaded), $row);
            $recorded = '/^' . $row . '\{.*\}#\r\n/m';
            self::assertSame(1, preg_match($recorded, $result, $first, PREG_OFFSET_CAPTURE), $row);
            $result = substr_replace(
                (string) preg_replace($recorded, '', $result),
                implode("\r\n", $loaded[0]) . "\r\n",
                $first[0][1],
                0,
            );
        }
        $result = str_replace('STYLE{01-T-DM-13-BM,', 'STYLE{' . $mode . ',', $result);
        $result = str_replace(['TEAMX{2,', 'TEAMX{3,', '20261217'], ['TEAMX{1,', 'TEAMX{2,', '2022092' . $order], $result);

        $this->import($result, $order);
    }

    private function import(string $content, int $order): void {
        $file = sys_get_temp_dir() . '/' . uniqid('lac-fresh-' . $order . '-', true) . '.game';
        file_put_contents($file, $content);
        $this->files[] = $file;

        if ($this->precache === null) {
            // There is no RoadRunner job queue in a test run: precache through the Redis list the cron mode uses.
            $container = App::getContainer();
            $redis = App::getServiceByType(Redis::class);
            $printService = App::getServiceByType(ResultPrintService::class);
            $taskProducer = App::getServiceByType(TaskProducer::class);
            assert($redis !== null && $printService !== null && $taskProducer !== null);
            $this->precache = App::getService('resultPrecache');
            $container->removeService('resultPrecache');
            $container->addService('resultPrecache', new ResultsPrecacheService($redis, $printService, $taskProducer, 'cron'));
        }

        ModelRepository::clearInstances();
        $scanner = App::getServiceByType(ResultsDirectoryScanner::class);
        $bus = App::getServiceByType(CommandBus::class);
        assert($scanner !== null && $bus !== null);
        $queued = $scanner->scanFile($file, true)->queuedFiles[0];
        $imported = $bus->dispatch(ImportResultFileCommand::fromQueuedFile($queued, force: true));
        self::assertSame(ResultFileImportStatus::IMPORTED, $imported->status, (string) $imported->error);
    }

    /** @param array<string, mixed> $body */
    private function post(string $path, array $body): ResponseInterface {
        return InProcessClient::send('POST', $path, json_encode((object) $body, JSON_THROW_ON_ERROR));
    }

    private function get(string $path): ResponseInterface {
        return InProcessClient::send('GET', $path, headers: ['X-Requested-With' => null, 'Accept' => 'text/html']);
    }
}
