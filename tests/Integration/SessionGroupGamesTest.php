<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\CQRS\CommandHandlers\ImportResultFileCommandHandler;
use App\CQRS\Commands\ImportResultFileCommand;
use App\DataObjects\Import\ResultFileImportStatus;
use App\Services\ResultFileImportStateRepository;
use App\Services\ResultFileVersionFactory;
use DateTimeImmutable;
use Lsr\Core\App;
use Lsr\Db\DB;
use Lsr\Orm\ModelRepository;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Spiral\RoadRunner\Metrics\Metrics;
use Tests\Support\SessionGroupApi;
use Tests\Support\SessionGroupsOn;
use Tests\Support\SessionGroupWorld;
use Tests\Support\UnifiedGamesSandbox;

/**
 * The games of session groups: from the vests of the load to the imported result, results given to another person, the
 * prepared games, paying and the suggestion.
 */
final class SessionGroupGamesTest extends TestCase
{
    use UnifiedGamesSandbox;
    use SessionGroupsOn;
    use SessionGroupApi;

    /** Vests 2, 3 and 5 in team 1, vests 4 and 6 in team 2 */
    private const string RESULT = ROOT . 'tests/Golden/games/evo5-0504006-0616_archive-3-team-tma.game';

    /** @var list<string> */
    private array $files = [];

    /** @var array<string,object> */
    private array $replacedServices = [];

    #[Before]
    protected function silenceMetrics(): void {
        // There is no RoadRunner RPC in a test run: the load metrics go nowhere
        $silent = new class extends Metrics {
            public function __construct() {
            }

            public function add(string $name, float $value, array $labels = []): void {
            }

            public function set(string $name, float $value, array $labels = []): void {
            }
        };
        $container = App::getContainer();
        foreach ($container->findByType(Metrics::class) as $name) {
            $this->replacedServices[$name] = $container->getService($name);
            $container->removeService($name);
            $container->addService($name, $silent);
        }
        foreach (['gamesLoad', 'evo5.gameLoader'] as $name) {
            if ($container->isCreated($name)) {
                $container->removeService($name);
            }
        }
    }

    #[After]
    protected function cleanUp(): void {
        $container = App::getContainer();
        foreach ($this->replacedServices as $name => $service) {
            $container->removeService($name);
            $container->addService($name, $service);
        }
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    #[Test]
    public function the_vests_of_the_load_link_the_result_and_the_link_survives_another_import_and_a_swap(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $people = $this->people($group);
        [$red, $green] = $this->ok('GET', '/groups/' . $group)['teams'];
        $other = SessionGroupWorld::birthday('Jiní', 0);
        $guest = $this->people($other)['Robin'];
        $item = $this->ok('POST', '/groups/' . $group . '/queue', ['origin' => 'teams', 'sides' => [['color' => 1, 'teamId' => $red['id']]]])['queue'][0];

        $this->load(
            $group,
            [
                2 => ['name' => 'Kuba', 'person' => $people['Kuba'], 'team' => '1'],
                3 => ['name' => ' terka ', 'team' => '1'],
                4 => ['name' => 'Nováček', 'team' => '2'],
                5 => ['name' => 'Robin', 'person' => $guest, 'team' => '1'],
                6 => ['name' => 'Robin', 'team' => '2'],
            ],
            [1 => ['name' => 'Green team', 'team' => $red['id']], 2 => ['name' => 'Blue team', 'team' => $green['id']]],
            $item['id'],
        );

        $detail = $this->ok('GET', '/groups/' . $group);
        self::assertSame([], $detail['queue']);
        $people = $this->people($group);
        self::assertArrayHasKey('Nováček', $people);
        self::assertCount(9, $people);

        $file = $this->resultFile($group);
        $this->import($file);

        $game = $this->ok('GET', '/groups/' . $group)['gamesPlayed'][0];
        self::assertSame(
            [2 => $people['Kuba'], 3 => $people['Terka'], 4 => $people['Nováček'], 5 => null, 6 => $people['Robin']],
            array_column($game['players'], 'personId', 'vest'),
        );
        self::assertSame([$other], $game['otherGroups']);
        self::assertEquals([1 => $red['id'], 2 => $green['id']], array_column($game['sides'], 'teamId', 'color'));
        // The game is the other group's too, for its own person
        $guests = $this->ok('GET', '/groups/' . $other)['gamesPlayed'][0];
        self::assertSame([5 => $guest], array_filter(array_column($guests['players'], 'personId', 'vest')));

        $swapped = $this->ok(
            'POST',
            '/groups/' . $group . '/games/' . $game['code'] . '/persons',
            ['assignments' => [['vest' => 2, 'personId' => $people['Terka']], ['vest' => 3, 'personId' => $people['Kuba']]]],
        );
        $players = array_column($swapped['gamesPlayed'][0]['players'], null, 'vest');
        self::assertSame(['Terka', 'Kuba'], [$players[2]['name'], $players[3]['name']]);
        [$status, $refused] = $this->api(
            'POST',
            '/groups/' . $group . '/games/' . $game['code'] . '/persons',
            ['assignments' => [['vest' => 4, 'personId' => $people['Kuba']]]],
        );
        self::assertSame([409, 'same-game'], [$status, $refused['values']['reason']]);

        // A hand edit keeps who is who
        $this->ok('POST', '/api/games/' . $game['code'] . '/recalcScores');
        $this->import($file, force: true);

        $again = array_column($this->ok('GET', '/groups/' . $group)['gamesPlayed'][0]['players'], null, 'vest');
        self::assertSame($people['Terka'], $again[2]['personId']);
        self::assertSame(['Terka', 'Kuba'], [$again[2]['name'], $again[3]['name']]);
        self::assertContains(
            ['type' => 'groups', 'data' => ['id' => $other, 'revision' => $this->ok('GET', '/groups/' . $other)['revision']]],
            array_map(static fn (array $event) => ['type' => $event['type'], 'data' => $event['data']], $this->hub->published),
        );
    }

    #[Test]
    public function one_account_on_two_vests_of_a_load_is_two_people(): void {
        $group = $this->ok('POST', '/groups', ['name' => 'Jeden účet'])['id'];

        $this->load($group, [
            2 => ['name' => 'Ela', 'code' => '0-AAAAA', 'team' => '1'],
            3 => ['name' => 'Elka', 'code' => '0-AAAAA', 'team' => '1'],
        ], []);

        $vests = (array) json_decode((string) DB::select('session_loads', '[vests]')->where('[group_id] = %i', $group)->fetchSingle(false), true);
        self::assertCount(2, array_unique($vests));
        self::assertSame(['0-AAAAA', null], array_column($this->ok('GET', '/groups/' . $group)['persons'], 'code'));
    }

    #[Test]
    public function prepared_games_give_turns_and_a_removed_one_gives_them_back(): void {
        $group = SessionGroupWorld::birthday(games: 0);

        $detail = $this->ok('POST', '/groups/' . $group . '/queue/generate', ['size' => 4, 'games' => 2, 'fair' => true]);

        self::assertSame(['rotation', 'rotation'], array_column($detail['queue'], 'origin'));
        $drawn = array_merge(...array_map(
            static fn (array $item) => array_merge(...array_column($item['sides'], 'people')),
            $detail['queue'],
        ));
        self::assertCount(8, array_unique($drawn));
        self::assertSame([1, 1, 1, 1, 1, 1, 1, 1], array_column($detail['persons'], 'queued'));
        [$first, $second] = array_column($detail['queue'], 'id');
        self::assertSame(
            [$second, $first],
            array_column($this->ok('PATCH', '/groups/' . $group . '/queue', ['order' => [$second, $first]])['queue'], 'id'),
        );

        $after = $this->ok('DELETE', '/groups/' . $group . '/queue/' . $first);

        $onTurn = array_column(array_filter($after['persons'], static fn (array $person) => $person['onTurn']), 'id');
        self::assertCount(4, $onTurn);
        self::assertSame(422, $this->api('POST', '/groups/' . $group . '/queue', ['origin' => 'people', 'sides' => [['people' => [999_999]]]])[0]);
    }

    #[Test]
    public function paid_games_are_marked_and_the_last_click_can_be_taken_back(): void {
        $group = SessionGroupWorld::birthday(games: 2);
        $path = '/groups/' . $group . '/payments';
        $detail = $this->ok('GET', '/groups/' . $group);
        self::assertSame(8, $detail['unpaidPeople']);
        $kuba = $detail['persons'][0]['id'];
        $code = $detail['gamesPlayed'][0]['code'];

        $one = $this->ok('POST', $path, ['cells' => [['personId' => $kuba, 'code' => $code, 'paid' => true]]]);
        self::assertSame([['personId' => $kuba, 'code' => $code]], $one['payments']);
        $all = $this->ok('POST', $path, ['everybody' => 3]);
        self::assertSame(0, $all['unpaidPeople']);
        self::assertSame(array_fill(0, 8, 1), array_column($all['persons'], 'prepaid'));

        $undone = $this->ok('POST', $path . '/undo', ['undo' => $all['undo']]);

        self::assertSame([['personId' => $kuba, 'code' => $code]], $undone['payments']);
        self::assertSame(1, $this->ok('POST', $path, ['person' => $kuba])['persons'][0]['prepaid'] + 1);
        self::assertSame(0, $this->ok('POST', $path, ['game' => $code])['persons'][1]['owed'] - 1);
        self::assertSame(422, $this->api('POST', $path . '/undo', ['undo' => 'nonsense'])[0]);
    }

    #[Test]
    public function the_teams_that_waited_and_have_not_met_are_suggested(): void {
        $group = SessionGroupWorld::school(games: 1);

        $suggestion = $this->ok('GET', '/groups/' . $group)['suggestion'];

        $teams = array_column($this->ok('GET', '/groups/' . $group)['teams'], 'name', 'id');
        self::assertSame(['Rysi', 'Vlci'], array_map(static fn (int $id) => $teams[$id], $suggestion['teamIds']));
        self::assertSame(0, $suggestion['reason']['met']);
    }

    /**
     * @param array<int,array<string,int|string>> $players By vest
     * @param array<int,array<string,int|string>> $teams   By colour
     */
    private function load(int $groupId, array $players, array $teams, ?int $queueItem = null): void {
        $mode = (int) DB::select('game_modes', '[id_mode]')->where("[type] = 'TEAM' AND [active] = 1")->orderBy('[id_mode]')->fetchSingle(false);
        $system = (int) DB::select('systems', '[id_system]')->where("[type] = 'evo5'")->fetchSingle(false);
        $this->ok(
            'POST',
            '/api/game/load/' . $system,
            [
                'action'      => 'load',
                'game-mode'   => (string) $mode,
                'player'      => $players,
                'team'        => $teams,
                'groupSelect' => (string) $groupId,
                'groupQueue'  => $queueItem,
            ],
        );
    }

    /**
     * The result file of the game LAC loaded, as the console writes the load's data back into it. The golden game was
     * played years ago, so the recorded load moves to a minute before it.
     */
    private function resultFile(int $groupId): string {
        [$hash] = explode('-', (string) DB::select('session_loads', '[load_id]')->fetchSingle(false));
        preg_match('/^TIMING\{[^,]+,[^,]+,[^,]+,\s*(\d+)/m', (string) file_get_contents(self::RESULT), $match);
        $loadTime = (DateTimeImmutable::createFromFormat('YmdHis', $match[1] ?? '') ?: self::fail('No start'))->getTimestamp() - 60;
        DB::update('session_loads', ['load_id' => $hash . '-' . $loadTime], ['1 = 1']);
        $meta = json_encode(
            ['hash' => $hash, 'loadTime' => $loadTime, 'mode' => '3-TEAM-TMA', 'group' => $groupId],
            JSON_THROW_ON_ERROR,
        );
        $content = preg_replace(
            '/^GROUP\{[^}#]*\}#/m',
            'GROUP{,' . base64_encode((string) gzdeflate((string) gzdeflate($meta))) . '}#',
            (string) file_get_contents(self::RESULT),
        );
        $file = sys_get_temp_dir() . '/lac-groups-' . bin2hex(random_bytes(6)) . '.game';
        file_put_contents($file, $content);
        $this->files[] = $file;

        return $file;
    }

    private function import(string $file, bool $force = false): void {
        clearstatcache();
        ModelRepository::clearInstances();
        $version = new ResultFileVersionFactory()->fromFile($file);
        App::getContainer()->getByType(ResultFileImportStateRepository::class)
            ->saveSeen($version, 'evo5', ResultFileImportStatus::QUEUED, new DateTimeImmutable());
        $result = App::getContainer()->createInstance(ImportResultFileCommandHandler::class)->handle(
            new ImportResultFileCommand(
                path: $version->path,
                pathHash: $version->pathHash,
                system: 'evo5',
                mtime: $version->mtime,
                size: $version->size,
                contentHash: $version->contentHash,
                version: $version->version,
                force: $force,
            ),
        );
        self::assertSame(ResultFileImportStatus::IMPORTED, $result->status, $result->error ?? (string) $result->event);
    }
}
