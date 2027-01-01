<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Agent\Protocol\AgentMessageHandler;
use App\Core\Info;
use App\CQRS\CommandHandlers\ImportResultFileCommandHandler;
use App\CQRS\Commands\ImportResultFileCommand;
use App\DataObjects\Import\ResultFileImportStatus;
use App\Devices\Device;
use App\Devices\DeviceRegistry;
use App\Devices\DeviceType;
use App\Game\Application\Edit\EditedGame;
use App\Game\Application\Edit\StoredGameEdits;
use App\Game\Application\Query\GameReader;
use App\Game\Application\Query\StoredGame;
use App\GameModels\Factory\GameModeFactory;
use App\GameModels\Game\Game;
use App\GameModels\Game\Lasermaxx\Evo5\Game as ConsoleGame;
use App\GameModels\Game\Lasermaxx\Evo5\Player as ConsolePlayer;
use App\Groups\Infrastructure\CurrentGame;
use App\Groups\Infrastructure\CurrentGames;
use App\Groups\Infrastructure\GroupRepository;
use App\Http\Controllers\GameControl;
use App\Models\GameGroup;
use App\Services\LaserLiga\StoredGameSender;
use App\Services\ResultFileImporter;
use App\Services\ResultFileImportFinalizer;
use App\Services\ResultFileImportStateRepository;
use App\Services\ResultFileVersionFactory;
use App\Tools\Console\ConsoleGateway;
use App\Tools\Console\ConsoleGatewayFactory;
use DateTimeImmutable;
use Lsr\Core\App;
use Lsr\Db\Connection;
use Lsr\Db\DB;
use Lsr\Lg\Results\Enums\GameModeType;
use Lsr\LgDomain\Game\Player;
use Lsr\Logging\Logger;
use Lsr\Orm\ModelRepository;
use mysqli;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Spiral\RoadRunner\Metrics\Metrics;
use Symfony\Component\Clock\NativeClock;
use Tests\Support\LigaPayloadWorld;
use Tests\Support\LigaStub;
use Tests\Support\SessionGroupApi;
use Tests\Support\SessionGroupConsole;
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
    use SessionGroupConsole;

    /** Vests 2, 3 and 5 in team 1, vests 4 and 6 in team 2 */
    private const string RESULT = ROOT . 'tests/Golden/games/evo5-0504006-0616_archive-3-team-tma.game';

    /** @var list<string> */
    private array $files = [];

    /** @var array<string,object> */
    private array $replacedServices = [];

    private ?Device $agent = null;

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
    public function guests_do_not_change_which_team_a_side_is(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $people = $this->people($group);
        [$red, $green] = $this->ok('GET', '/groups/' . $group)['teams'];
        $names = array_flip($people);
        $other = SessionGroupWorld::birthday('Jiní', 0);
        $guests = $this->people($other);

        // One of the red team with two guests, two of the green one with no guest
        $this->load(
            $group,
            [
                2 => ['name' => $names[$red['people'][0]], 'person' => $red['people'][0], 'team' => '1'],
                3 => ['name' => 'Robin', 'person' => $guests['Robin'], 'team' => '1'],
                5 => ['name' => 'Natka', 'person' => $guests['Natka'], 'team' => '1'],
                4 => ['name' => $names[$green['people'][0]], 'person' => $green['people'][0], 'team' => '2'],
                6 => ['name' => $names[$green['people'][1]], 'person' => $green['people'][1], 'team' => '2'],
            ],
            [1 => ['name' => 'Green team', 'team' => $red['id']], 2 => ['name' => 'Blue team', 'team' => $green['id']]],
        );
        $this->import($this->resultFile($group));

        $detail = $this->ok('GET', '/groups/' . $group);
        self::assertEquals([1 => $red['id'], 2 => $green['id']], array_column($detail['gamesPlayed'][0]['sides'], 'teamId', 'color'));
        self::assertSame($red['people'], array_column($detail['teams'], 'people', 'id')[$red['id']]);
        self::assertSame([1, 1], array_values(array_intersect_key(array_column($detail['teams'], 'games', 'id'), [$red['id'] => 1, $green['id'] => 1])));
    }

    #[Test]
    public function a_group_made_from_the_game_on_a_console_chosen_by_number_gets_its_result(): void {
        $system = (int) DB::select('systems', '[id_system]')->where("[type] = 'evo5'")->fetchSingle(false);
        // The console reports the game it runs, loaded from the form without a group
        $state = new ConsoleGame();
        $state->fileTime = new DateTimeImmutable();
        $state->start = new DateTimeImmutable();
        $state->setMeta(['hash' => 'aaa', 'loadTime' => 500]);
        foreach ([2 => 'Ada', 4 => 'Bob'] as $vest => $name) {
            $player = new ConsolePlayer();
            $player->id = $vest;
            $player->vest = $vest;
            $player->name = $name;
            $player->game = $state;
            $state->players->add($player);
        }
        Info::set('evo5-game-loaded', null);
        Info::set('evo5-game-started', $state);

        $running = $this->ok('GET', '/groups/running?system=' . $system);
        self::assertSame(['evo5-playing', null], [$running['code'], $running['group']]);
        // The page tells by them whether the form is this game
        self::assertSame(['Ada', 'Bob'], $running['names']);
        $made = $this->ok('POST', '/groups', ['fromGame' => $running['code']]);
        self::assertSame($made['id'], $this->ok('GET', '/groups/running?system=evo5')['group']);
        // Its results hidden, the page hears the group is on a console
        $this->ok('PATCH', '/groups/' . $made['id'], ['resultsHidden' => true]);
        self::assertSame([true], array_column($this->ok('GET', '/groups/hidden')['groups'], 'playing'));
        self::assertNull($this->ok('GET', '/groups/running?system=999999')['code']);

        $this->import($this->resultFile(null, 'aaa-500'));
        Info::set('evo5-game-started', null);

        $detail = $this->ok('GET', '/groups/' . $made['id']);
        self::assertSame(1, $detail['games']);
        self::assertSame(['Ada' => 1, 'Bob' => 1], array_column($detail['persons'], 'owed', 'displayName'));
    }

    #[Test]
    public function a_game_given_to_a_group_from_the_game_list_is_paid_by_its_players(): void {
        $this->import(self::RESULT);
        $code = (string) DB::select('games', '[code]')->orderBy('[id]')->desc()->fetchSingle(false);
        $names = array_map(
            static fn ($row) => (string) $row->name,
            array_values(DB::select('game_players', '[name]')->where('[game_id] = (SELECT [id] FROM [games] WHERE [code] = %s)', $code)->orderBy('[vest]')->fetchAll(cache: false)),
        );
        self::assertGreaterThan(2, count($names));
        $first = $this->ok('POST', '/groups', ['name' => 'První'])['id'];
        // One of the players is in the group already, spelled differently
        $known = $this->ok('POST', '/groups/' . $first . '/people', ['people' => [['name' => mb_strtoupper($names[0])]]])['persons'][0]['id'];

        $this->ok('POST', '/api/games/' . $code . '/group', ['groupId' => $first]);

        $detail = $this->ok('GET', '/groups/' . $first);
        self::assertCount(count($names), $detail['persons']);
        self::assertNotContains(null, array_column($detail['gamesPlayed'][0]['players'], 'personId'));
        self::assertContains($known, array_column($detail['gamesPlayed'][0]['players'], 'personId'));
        // The mode by its name, as the game list shows it, not by the console's code
        $number = (int) DB::select('game_legacy_modes', '[mode_id]')
            ->where('[game_id] = (SELECT [id] FROM [games] WHERE [code] = %s)', $code)->fetchSingle(false);
        self::assertSame(GameModeFactory::getById($number)?->getName(), $detail['gamesPlayed'][0]['mode']);
        self::assertSame(array_fill(0, count($names), 1), array_column($detail['persons'], 'owed'));

        // Saved again, nobody is added twice
        $this->ok('POST', '/api/games/' . $code . '/group', ['groupId' => $first]);
        self::assertCount(count($names), $this->ok('GET', '/groups/' . $first)['persons']);

        // Put into the wrong group and moved: the other group's people pay it, with what was paid already
        $this->ok('POST', '/groups/' . $first . '/payments', ['person' => $known]);
        $second = $this->ok('POST', '/groups', ['name' => 'Druhá'])['id'];
        $this->ok('POST', '/api/games/' . $code . '/group', ['groupId' => $second]);
        $left = $this->ok('GET', '/groups/' . $first);
        self::assertSame([0, 0], [$left['games'], array_sum(array_column($left['persons'], 'owed'))]);
        $moved = $this->ok('GET', '/groups/' . $second);
        self::assertSame([1, count($names) - 1], [$moved['games'], array_sum(array_column($moved['persons'], 'owed'))]);
        self::assertSame(0, array_sum(array_column($this->ok('GET', '/groups/' . $first)['persons'], 'prepaid')));

        $this->ok('POST', '/api/games/' . $code . '/group', ['groupId' => 0]);
        self::assertSame(0, $this->ok('GET', '/groups/' . $second)['games']);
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
    public function a_result_that_arrived_after_a_merge_returns_with_the_person_when_it_is_taken_back(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $path = '/groups/' . $group;
        $people = $this->people($group);
        $late = $this->ok('POST', $path . '/people', ['people' => [['name' => 'Kubáš']]])['persons'][8]['id'];
        $this->load($group, [2 => ['name' => 'Kuba', 'person' => $people['Kuba'], 'team' => '1'], 4 => ['name' => 'Terka', 'team' => '2']], [], 0);

        $file = $this->resultFile($group);
        $merged = $this->ok('POST', $path . '/people/' . $people['Kuba'] . '/merge', ['into' => $late]);
        $this->import($file);
        $game = $this->ok('GET', $path)['gamesPlayed'][0];
        self::assertSame($late, array_column($game['players'], 'personId', 'vest')[2]);
        // Paid between the merge and taking it back: the money goes with the game
        $this->ok('POST', $path . '/payments', ['cells' => [['personId' => $late, 'code' => $game['code'], 'paid' => true]]]);

        $back = $this->ok('POST', $path . '/merge/undo', ['undo' => $merged['undo']]);

        self::assertSame($people['Kuba'], array_column($back['gamesPlayed'][0]['players'], 'personId', 'vest')[2]);
        $persons = array_column($back['persons'], null, 'id');
        self::assertSame([1, 0], [$persons[$people['Kuba']]['played'], $persons[$people['Kuba']]['owed']]);
        self::assertSame(0, $persons[$late]['played']);
        self::assertSame(0, (int) DB::select('session_payments', 'COUNT(*)')->where('[member_id] = %i', $late)->fetchSingle(false));
    }

    /**
     * @return iterable<string,array{bool,bool}>
     */
    public static function runningGamePayments(): iterable {
        yield 'paid before the merge, result after the undo' => [false, false];
        yield 'paid before the merge, result before the undo' => [false, true];
        yield 'paid after the merge, result after the undo' => [true, false];
        yield 'paid after the merge, result before the undo' => [true, true];
    }

    #[Test]
    #[DataProvider('runningGamePayments')]
    public function the_payment_of_a_running_game_goes_back_with_the_person(bool $paidAfter, bool $arrivedBefore): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $path = '/groups/' . $group;
        $people = $this->people($group);
        $late = $this->ok('POST', $path . '/people', ['people' => [['name' => 'Kubáš']]])['persons'][8]['id'];
        $this->load($group, [2 => ['name' => 'Kuba', 'person' => $people['Kuba'], 'team' => '1'], 4 => ['name' => 'Terka', 'team' => '2']], [], 0);
        $file = $this->resultFile($group);
        $this->onConsole('started', (string) DB::select('session_loads', '[load_id]')->fetchSingle(false), [1 => [2 => 'Kuba'], 2 => [4 => 'Terka']]);
        $pay = fn (int $person) => $this->ok('POST', $path . '/payments', ['cells' => [['personId' => $person, 'code' => 'evo5-playing', 'paid' => true]]]);

        if ( ! $paidAfter) {
            $pay($people['Kuba']);
        }
        $merged = $this->ok('POST', $path . '/people/' . $people['Kuba'] . '/merge', ['into' => $late]);
        if ($paidAfter) {
            $pay($late);
        }
        if ($arrivedBefore) {
            $this->import($file);
        }
        $this->ok('POST', $path . '/merge/undo', ['undo' => $merged['undo']]);
        if ( ! $arrivedBefore) {
            $this->import($file);
        }

        $persons = array_column($this->ok('GET', $path)['persons'], null, 'id');
        self::assertSame([1, 0], [$persons[$people['Kuba']]['played'], $persons[$people['Kuba']]['owed']]);
        self::assertSame(0, (int) DB::select('session_payments', 'COUNT(*)')->where('[member_id] = %i', $late)->fetchSingle(false));
    }

    #[Test]
    public function a_result_given_to_somebody_else_keeps_that_over_a_send_and_another_import(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $people = $this->people($group);
        $this->load($group, [
            2 => ['name' => 'Kuba', 'person' => $people['Kuba'], 'team' => '1'],
            3 => ['name' => 'Terka', 'person' => $people['Terka'], 'team' => '1'],
            4 => ['name' => 'Šimon', 'person' => $people['Šimon'], 'team' => '2'],
        ], []);
        $file = $this->resultFile($group);
        $this->import($file);
        $code = $this->ok('GET', '/groups/' . $group)['gamesPlayed'][0]['code'];
        $path = '/groups/' . $group . '/games/' . $code . '/persons';
        $this->ok('POST', $path, ['assignments' => [['vest' => 2, 'personId' => $people['Terka']], ['vest' => 3, 'personId' => null]]]);
        $this->ok('POST', $path, ['assignments' => [['vest' => 2, 'personId' => null]]]);

        // LaserLiga still has the accounts the vests had
        $stub = LigaStub::start($this->createStub(Metrics::class));
        try {
            $stub->users([$code => [2 => LigaPayloadWorld::ligaAccount('1-LIGA2'), 4 => LigaPayloadWorld::ligaAccount('1-LIGA4')]]);
            self::assertTrue($this->service(StoredGameSender::class)->send([$code]));
        } finally {
            $stub->stop();
        }
        $sent = $this->players($code);
        self::assertNull($sent[2]->userId);
        // A vest nobody touched still gets its account
        self::assertNotNull($sent[4]->userId);
        $names = [2 => $sent[2]->name, 3 => $sent[3]->name];
        // The vest given to Terka carries her name, not the file's
        self::assertSame('Terka', $names[2]);

        $this->import($file, force: true);

        $again = $this->players($code);
        self::assertSame(
            [[2, $names[2], null, null], [3, $names[3], null, null]],
            array_map(
                static fn (int $vest) => [$vest, $again[$vest]->name, $again[$vest]->rosterMemberId, $again[$vest]->userId],
                [2, 3],
            ),
        );
    }

    #[Test]
    public function a_player_nobody_changed_by_hand_takes_the_name_of_the_file(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $this->load($group, [2 => ['name' => 'Kuba', 'team' => '1'], 4 => ['name' => 'Terka', 'team' => '2']], []);
        $file = $this->resultFile($group);
        $this->import($file);
        $code = $this->ok('GET', '/groups/' . $group)['gamesPlayed'][0]['code'];
        $read = $this->players($code)[2]->name;
        DB::getConnection()->query('UPDATE [game_players] SET [name] = %s WHERE [vest] = 2', 'Stará');

        $this->import($file, force: true);

        self::assertSame($read, $this->players($code)[2]->name);
    }

    #[Test]
    public function an_account_wins_over_a_name_and_namesakes_stay_two(): void {
        $group = $this->ok('POST', '/groups', ['name' => 'Karlové'])['id'];
        $karel = $this->ok('POST', '/groups/' . $group . '/people', ['people' => [['name' => 'Karel', 'code' => '0-KAREL']]])['persons'][0]['id'];

        $this->load($group, [
            2 => ['name' => 'Karel', 'team' => '1'],
            3 => ['name' => 'Karel', 'code' => '0-KAREL', 'team' => '1'],
        ], []);

        $first = $this->vests($group);
        self::assertSame($karel, $first[3]);
        self::assertNotSame($karel, $first[2]);

        // The same form loaded again: the same two people
        DB::delete('session_loads', ['1 = 1']);
        $this->load($group, [
            2 => ['name' => 'Karel', 'team' => '1'],
            3 => ['name' => 'Karel', 'code' => '0-KAREL', 'team' => '1'],
        ], []);
        self::assertEquals($first, $this->vests($group));
        self::assertCount(2, $this->ok('GET', '/groups/' . $group)['persons']);

        // Another Karel with an account of his own is neither of the two with another one
        DB::delete('session_loads', ['1 = 1']);
        $this->load($group, [2 => ['name' => 'Karel', 'code' => '0-OTHER', 'team' => '1']], []);
        self::assertNotSame($karel, $this->vests($group)[2]);
    }

    #[Test]
    public function a_solo_game_fixes_no_team(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $red = $this->ok('GET', '/groups/' . $group)['teams'][0];

        $this->load($group, [2 => ['name' => 'Kuba', 'team' => '1']], [1 => ['name' => 'Red', 'team' => $red['id']]], solo: true);

        $teams = (array) json_decode((string) DB::select('session_loads', '[teams]')->fetchSingle(false), true);
        self::assertSame([], $teams);
    }

    #[Test]
    public function a_running_game_is_paid_once_beside_an_older_debt_and_its_payment_follows_the_result(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $ada = $this->ok('POST', '/groups/' . $group . '/people', ['people' => [['name' => 'Ada']]])['persons'][8]['id'];
        $old = [];
        foreach ([3, 2] as $days) {
            $old[] = SessionGroupWorld::game($group, [['id' => null, 'name' => 'A', 'color' => 0, 'people' => ['Ada'], 'ids' => [$ada]]], new DateTimeImmutable('-' . $days . ' days'));
        }
        $this->load($group, [2 => ['name' => 'Ada', 'person' => $ada, 'team' => '1']], []);
        $file = $this->resultFile($group);
        $this->onConsole('started', (string) DB::select('session_loads', '[load_id]')->fetchSingle(false), [1 => [2 => 'Ada']]);
        $path = '/groups/' . $group . '/payments';
        $cell = static fn (string $code, bool $paid) => ['cells' => [['personId' => $ada, 'code' => $code, 'paid' => $paid]]];
        $paid = static fn (array $detail) => array_column($detail['payments'], 'code');

        $this->ok('POST', $path, $cell('evo5-playing', true));
        $this->ok('POST', $path, $cell('evo5-playing', true));
        $detail = $this->ok('POST', $path, ['game' => 'evo5-playing']);
        self::assertSame(['evo5-playing'], $paid($detail));
        self::assertSame(2, array_column($detail['persons'], 'owed', 'id')[$ada]);

        // A finished game paid and unpaid again leaves the running one paid
        self::assertSame([$old[0], 'evo5-playing'], $paid($this->ok('POST', $path, $cell($old[0], true))));
        self::assertSame(['evo5-playing'], $paid($this->ok('POST', $path, $cell($old[0], false))));

        Info::set('evo5-game-started', null);
        $this->import($file);
        $played = $this->ok('GET', '/groups/' . $group);
        self::assertSame(array_values(array_diff(array_column($played['gamesPlayed'], 'code'), $old)), $paid($played));
        self::assertSame(2, array_column($played['persons'], 'owed', 'id')[$ada]);
    }

    #[Test]
    public function a_game_that_runs_no_more_is_not_paid_as_running(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $people = $this->people($group);
        $this->load($group, [2 => ['name' => 'Kuba', 'person' => $people['Kuba'], 'team' => '1']], []);
        $file = $this->resultFile($group);
        $loadId = (string) DB::select('session_loads', '[load_id]')->fetchSingle(false);
        $this->import($file);
        $path = '/groups/' . $group . '/payments';

        // No console has a game: the whole game of a slot is nobody's
        self::assertSame(422, $this->api('POST', $path, ['game' => 'evo5-loaded'])[0]);

        // The state of the console still shows the game whose result is in
        $this->onConsole('started', $loadId, [1 => [2 => 'Kuba']]);
        $state = Info::get('evo5-game-started');
        $state->start = DB::select('games', '[start]')->orderBy('[id]')->desc()->fetchSingle(false);
        Info::set('evo5-game-started', $state);
        self::assertSame(
            422,
            $this->api('POST', $path, ['cells' => [['personId' => $people['Kuba'], 'code' => 'evo5-playing', 'paid' => true]]])[0],
        );
    }

    #[Test]
    public function an_undo_takes_back_nothing_of_a_person_whose_payments_changed_since(): void {
        $group = SessionGroupWorld::birthday(games: 2);
        $detail = $this->ok('GET', '/groups/' . $group);
        $kuba = $detail['persons'][0]['id'];
        [$first, $second] = array_column($detail['gamesPlayed'], 'code');
        DB::insert('session_payments', ['member_id' => $kuba, 'game_code' => null, 'paid_at' => new DateTimeImmutable()]);
        DB::insert('session_payments', ['member_id' => $kuba, 'game_code' => null, 'paid_at' => new DateTimeImmutable()]);
        $path = '/groups/' . $group . '/payments';
        $cell = static fn (bool $paid) => ['cells' => [['personId' => $kuba, 'code' => $first, 'paid' => $paid]]];
        $unticked = $this->ok('POST', $path, $cell(false));
        // The other till ticks it again
        $now = $this->ok('POST', $path, $cell(true));

        [$status, $refused] = $this->api('POST', $path . '/undo', ['undo' => $unticked['undo']]);

        self::assertSame([409, 'changed'], [$status, $refused['values']['reason'] ?? null]);
        self::assertSame($now['payments'], $this->ok('GET', '/groups/' . $group)['payments']);
    }

    #[Test]
    public function a_click_that_could_not_be_taken_back_can_be_taken_back_later(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $path = '/groups/' . $group . '/payments';
        $first = $this->ok('POST', $path, ['everybody' => 1])['undo'];
        $second = $this->ok('POST', $path, ['everybody' => 2])['undo'];

        self::assertSame(409, $this->api('POST', $path . '/undo', ['undo' => $first])[0]);
        $this->ok('POST', $path . '/undo', ['undo' => $second]);

        self::assertSame([], $this->ok('POST', $path . '/undo', ['undo' => $first])['payments']);
    }

    #[Test]
    public function an_edit_of_a_stored_game_is_a_new_revision_of_its_groups(): void {
        $group = SessionGroupWorld::birthday(games: 1);
        $detail = $this->ok('GET', '/groups/' . $group);
        $code = $detail['gamesPlayed'][0]['code'];

        $this->service(StoredGameEdits::class)->edit(
            $code,
            static function (StoredGame $stored): EditedGame {
                $stored->game->player(1)->skill = 1;
                return new EditedGame($stored->game);
            },
            false,
        );

        self::assertGreaterThan($detail['revision'], $this->ok('GET', '/groups/' . $group)['revision']);
    }

    /** Give the game to a group, as the game list does */
    private function move(string $code, int $groupId): void {
        $this->ok('POST', '/api/games/' . $code . '/group', ['groupId' => $groupId]);
    }

    private function onVest(int $groupId, string $code, int $vest): ?int {
        $games = array_column($this->ok('GET', '/groups/' . $groupId)['gamesPlayed'], 'players', 'code');

        return array_column($games[$code], 'personId', 'vest')[$vest];
    }

    /**
     * @return array<int,int> Person by vest of the recorded load
     */
    private function vests(int $groupId): array {
        return array_map(intval(...), (array) json_decode((string) DB::select('session_loads', '[vests]')->where('[group_id] = %i', $groupId)->fetchSingle(false), true));
    }

    /**
     * @return array<int,Player> By vest
     */
    private function players(string $code): array {
        $players = [];
        foreach ($this->service(GameReader::class)->byCode($code)?->game->players() ?? [] as $player) {
            $players[$player->vest] = $player;
        }

        return $players;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return T
     */
    private function service(string $type): object {
        return App::getServiceByType($type) ?? self::fail('No service ' . $type);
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

    /** A round is what has been played: a prepared game gives its turn for the order only */
    #[Test]
    public function rounds_are_counted_from_played_games_and_the_last_one_of_each_is_told(): void {
        $group = SessionGroupWorld::birthday(games: 2);
        $before = $this->ok('GET', '/groups/' . $group);
        $rounds = array_column($before['persons'], 'round', 'id');
        self::assertGreaterThan(0, $before['rotation']['round']);

        $detail = $this->ok('POST', '/groups/' . $group . '/queue/generate', ['size' => 4]);

        self::assertSame($before['rotation'], $detail['rotation']);
        self::assertSame($rounds, array_column($detail['persons'], 'round', 'id'));
        // The order counts them all the same: not everybody who has not played the round is still on turn
        self::assertNotSame(array_column($before['persons'], 'onTurn'), array_column($detail['persons'], 'onTurn'));
        $starts = [];
        foreach ($detail['gamesPlayed'] as $game) {
            foreach ($game['players'] as $player) {
                $starts[$player['personId']] = max($starts[$player['personId']] ?? '', $game['start']);
            }
        }
        self::assertNotEmpty($starts);
        foreach ($detail['persons'] as $person) {
            self::assertSame($starts[$person['id']] ?? null, $person['last']);
        }
    }

    #[Test]
    public function the_game_of_named_people_is_drawn_from_them_alone(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $ids = array_column($this->ok('GET', '/groups/' . $group)['persons'], 'id');
        $named = [$ids[6], $ids[2], $ids[4]];

        $detail = $this->ok('POST', '/groups/' . $group . '/queue/generate', ['size' => 8, 'people' => $named]);

        $sides = $detail['queue'][0]['sides'];
        self::assertCount(2, $sides);
        self::assertEqualsCanonicalizing($named, array_merge(...array_column($sides, 'people')));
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
    public function a_prepared_game_loaded_and_not_played_goes_back_to_its_place(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $people = $this->people($group);
        [$first, $second, $third] = $this->prepare($group, $people, 3);

        $this->load($group, [2 => ['name' => 'Kuba', 'person' => $people['Kuba'], 'team' => '1']], [], $second);
        self::assertSame([$first, $third], $this->line($group));
        // A game prepared meanwhile as the next one, and the line put in another order
        $next = $this->prepare($group, $people, 1, first: true)[0];
        $this->ok('PATCH', '/groups/' . $group . '/queue', ['order' => [$third, $first, $next]]);
        // Another game, of no group, is loaded before this one was started
        $this->load(null, [3 => ['name' => 'Cizí', 'team' => '2']], []);
        self::assertSame([$third, $first, $second, $next], $this->line($group), 'back in its old place, the third');

        // Cancelled on the console before it started
        $this->load($group, [2 => ['name' => 'Kuba', 'person' => $people['Kuba'], 'team' => '1']], [], $first);
        self::assertNotContains($first, $this->line($group));
        $this->stop();
        self::assertContains($first, $this->line($group));

        // Stopping a game whose start was heard of is no cancel
        $running = $this->load($group, [2 => ['name' => 'Terka', 'person' => $people['Terka'], 'team' => '1']], [], $first);
        App::getContainer()->getByType(ResultFileImportFinalizer::class)->triggerUnfinished(
            $this->parse($this->resultFile($group, $running)),
            'game-started',
            new Logger(LOG_DIR, 'results'),
        );
        $this->stop();
        self::assertNotContains($first, $this->line($group));
    }

    #[Test]
    public function a_played_prepared_game_never_comes_back_even_when_its_files_arrive_late(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $people = $this->people($group);
        [$started, $imported, $empty] = $this->prepare($group, $people, 3);

        $first = $this->load($group, [2 => ['name' => 'Kuba', 'person' => $people['Kuba'], 'team' => '1']], [], $started);
        $second = $this->load($group, [3 => ['name' => 'Terka', 'person' => $people['Terka'], 'team' => '1']], [], $imported);
        $this->load($group, [4 => ['name' => 'Míša', 'person' => $people['Míša'], 'team' => '1']], [], $empty);
        self::assertSame([$started, $imported], $this->line($group), 'nothing was heard of the replaced loads');

        // The console's files come only now: one says the first game started, one is the second game's result
        $finalizer = App::getContainer()->getByType(ResultFileImportFinalizer::class);
        $finalizer->triggerUnfinished($this->parse($this->resultFile($group, $first)), 'game-started', new Logger(LOG_DIR, 'results'));
        $this->import($this->resultFile($group, $second));
        self::assertSame([], $this->line($group));
        // Another load does not bring a started game back
        $this->load(null, [5 => ['name' => 'Cizí', 'team' => '2']], []);
        self::assertSame([$empty], $this->line($group));

        // A game that was started and ended with nothing to save was not played
        $fourth = $this->load($group, [6 => ['name' => 'Míša', 'person' => $people['Míša'], 'team' => '1']], [], $empty);
        $file = $this->parse($this->resultFile($group, $fourth));
        $finalizer->triggerUnfinished($file, 'game-started', new Logger(LOG_DIR, 'results'));
        self::assertSame([], $this->line($group));
        $finalizer->triggerEmpty($file);
        self::assertSame([$empty], $this->line($group));
    }

    #[Test]
    public function a_side_with_a_player_swapped_is_a_new_team_and_one_of_mostly_others_no_team(): void {
        $group = SessionGroupWorld::birthday(games: 1);
        $people = $this->people($group);
        [$red, $green] = $this->ok('GET', '/groups/' . $group)['teams'];
        $item = $this->ok('POST', '/groups/' . $group . '/queue', ['origin' => 'teams', 'sides' => [['color' => 1, 'teamId' => $red['id']]]])['queue'][0];

        $load = $this->load(
            $group,
            [
                2 => ['name' => 'Kuba', 'person' => $people['Kuba'], 'team' => '1'],
                3 => ['name' => 'Terka', 'person' => $people['Terka'], 'team' => '1'],
                5 => ['name' => 'Posila', 'team' => '1'],
                4 => ['name' => 'Cizí', 'team' => '2'],
                6 => ['name' => 'Ještě cizí', 'team' => '2'],
            ],
            [1 => ['name' => 'Red team', 'team' => $red['id']], 2 => ['name' => 'Green team', 'team' => $green['id']]],
            $item['id'],
        );

        $teams = array_column($this->ok('GET', '/groups/' . $group)['teams'], null, 'id');
        $new = array_find($teams, static fn (array $team) => $team['continues'] === $red['id']) ?? self::fail('No new team');
        $people = $this->people($group);
        self::assertEqualsCanonicalizing([$people['Kuba'], $people['Terka'], $people['Posila']], $new['people']);
        self::assertTrue($teams[$red['id']]['retired']);
        self::assertSame($green['people'], $teams[$green['id']]['people']);
        $this->import($this->resultFile($group, $load));
        $detail = $this->ok('GET', '/groups/' . $group);
        $game = array_find($detail['gamesPlayed'], static fn (array $game) => count($game['players']) === 5)
            ?? self::fail('No imported game');
        self::assertEquals([1 => $new['id'], 2 => null], array_column($game['sides'], 'teamId', 'color'));
    }

    #[Test]
    public function a_load_again_with_the_team_the_form_had_corrects_the_team_that_took_its_place(): void {
        $group = SessionGroupWorld::birthday(games: 1);
        $people = $this->people($group);
        $red = $this->ok('GET', '/groups/' . $group)['teams'][0];
        $vests = [2, 3, 5, 7];
        $side = static function (array $names) use ($vests, &$people): array {
            $rows = [];
            foreach ($names as $i => $name) {
                $rows[$vests[$i]] = ['name' => $name, 'team' => '1', ...(isset($people[$name]) ? ['person' => $people[$name]] : [])];
            }
            return $rows;
        };
        $form = [1 => ['name' => 'Red team', 'team' => $red['id']]];

        // Loaded with a wrong person, and on the console when the form, still with the team it had, is loaded again
        $wrong = $this->load($group, $side(['Kuba', 'Terka', 'Míša', 'Posila']), $form);
        $this->onConsole('loaded', $wrong, [1 => [2 => 'Kuba', 3 => 'Terka', 5 => 'Míša', 7 => 'Posila']]);
        $new = array_find(
            $this->ok('GET', '/groups/' . $group)['teams'],
            static fn (array $team) => $team['continues'] === $red['id'],
        ) ?? self::fail('No new team');
        $people = $this->people($group);
        $right = $this->load($group, $side(['Kuba', 'Terka', 'Míša', 'Šimon']), $form);

        $teams = array_column($this->ok('GET', '/groups/' . $group)['teams'], null, 'id');
        self::assertEqualsCanonicalizing($red['people'], $teams[$new['id']]['people']);
        self::assertFalse($teams[$new['id']]['retired']);
        self::assertSame(
            [$new['id']],
            array_keys((array) json_decode((string) DB::select('session_loads', '[teams]')->where('[load_id] = %s', $right)->fetchSingle(false), true)),
        );
    }

    #[Test]
    public function a_paused_person_who_plays_for_the_other_side_is_in_one_team_only(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $people = $this->people($group);
        [$red, $green] = $this->ok('GET', '/groups/' . $group)['teams'];
        $this->ok('PATCH', '/groups/' . $group . '/people/' . $people['Míša'], ['paused' => true]);
        $row = static fn (string $name, string $team) => ['name' => $name, 'team' => $team, ...(isset($people[$name]) ? ['person' => $people[$name]] : [])];

        $this->load(
            $group,
            [
                2 => $row('Kuba', '1'), 3 => $row('Posila', '1'),
                4 => $row('Klára', '2'), 6 => $row('Vojta', '2'), 8 => $row('Míša', '2'),
            ],
            [1 => ['name' => 'Red team', 'team' => $red['id']], 2 => ['name' => 'Green team', 'team' => $green['id']]],
        );

        $of = [];
        foreach ($this->ok('GET', '/groups/' . $group)['teams'] as $team) {
            if ( ! $team['retired'] && in_array($people['Míša'], $team['people'], true)) {
                $of[] = $team['id'];
            }
        }
        self::assertSame([$green['id']], $of);
    }

    #[Test]
    public function a_prepared_game_that_cannot_return_does_not_stop_the_load(): void {
        $other = SessionGroupWorld::birthday('Jiní', 0);
        [$item] = $this->prepare($other, $this->people($other), 1);
        $this->load($other, [2 => ['name' => 'Kuba', 'team' => '1']], [], $item);
        $group = SessionGroupWorld::birthday(games: 0);
        // Telling the other group's windows that its game is back fails: its revision cannot grow
        DB::getConnection()->query('UPDATE [session_group_state] SET [revision] = ~0 >> 32 WHERE [group_id] = %i', $other);

        $load = $this->load($group, [3 => ['name' => 'Terka', 'team' => '1']], []);

        self::assertNotSame('', $load);
    }

    #[Test]
    public function a_prepared_game_of_another_group_is_not_taken_by_the_load(): void {
        $other = SessionGroupWorld::birthday('Jiní', 0);
        [$item] = $this->prepare($other, $this->people($other), 1);
        $group = SessionGroupWorld::birthday(games: 0);

        // The form came from the prepared game, then the group was changed
        $load = $this->load($group, [2 => ['name' => 'Kuba', 'team' => '1']], [], $item);
        App::getContainer()->getByType(ResultFileImportFinalizer::class)->triggerUnfinished(
            $this->parse($this->resultFile($group, $load)),
            'game-started',
            new Logger(LOG_DIR, 'results'),
        );

        self::assertSame([$item], $this->line($other));
    }

    /**
     * @param array<string,int> $people
     *
     * @return list<int> The prepared games, in their order
     */
    private function prepare(int $group, array $people, int $games, bool $first = false): array {
        $ids = [];
        for ($i = 0; $i < $games; $i++) {
            $before = $this->line($group);
            $this->ok(
                'POST',
                '/groups/' . $group . '/queue',
                ['origin' => 'people', 'first' => $first, 'sides' => [['color' => 0, 'people' => [$people['Kuba']]]]],
            );
            $ids[] = array_values(array_diff($this->line($group), $before))[0];
        }

        return $ids;
    }

    #[Test]
    public function an_account_picked_on_the_vest_of_a_person_stays_with_the_person(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $people = $this->people($group);
        $this->ok('PATCH', '/groups/' . $group . '/people/' . $people['Terka'], ['code' => '9-TERKA']);
        $this->ok('PATCH', '/groups/' . $group . '/people/' . $people['Míša'], ['code' => '9-MISA1']);

        $this->load($group, [
            2 => ['name' => 'Thor', 'person' => $people['Kuba'], 'code' => '9-THOR1', 'team' => '1'],
            // Who has an account keeps it, and one account is one person of the group
            3 => ['name' => 'Jiný', 'person' => $people['Terka'], 'code' => '9-OTHER', 'team' => '1'],
            4 => ['name' => 'Míša 2', 'person' => $people['Robin'], 'code' => '9-MISA1', 'team' => '2'],
        ], []);

        $codes = array_column($this->ok('GET', '/groups/' . $group)['persons'], 'code', 'displayName');
        self::assertSame(['9-THOR1', '9-TERKA', '9-MISA1'], [$codes['Kuba'], $codes['Terka'], $codes['Míša']]);
        self::assertSame(1, count(array_keys($codes, '9-MISA1', true)));
    }

    #[Test]
    public function a_group_made_before_the_console_reports_the_load_gets_its_result(): void {
        // The console writes its file some seconds after a load and after a start, and the agent sends it later still
        Info::set('evo5-game-loaded', null);
        Info::set('evo5-game-started', null);
        $this->load(
            null,
            [2 => ['name' => 'Ada', 'team' => '1'], 4 => ['name' => 'Bob', 'team' => '2']],
            [1 => ['name' => 'Green team'], 2 => ['name' => 'Blue team']],
        );

        $running = $this->ok('GET', '/groups/running?system=evo5');
        self::assertSame(['evo5-loaded', null, ['Ada', 'Bob']], [$running['code'], $running['group'], $running['names']]);
        $made = $this->ok('POST', '/groups', ['fromGame' => $running['code']]);

        $this->import($this->resultFile(null));
        $detail = $this->ok('GET', '/groups/' . $made['id']);
        self::assertSame(1, $detail['games']);
        self::assertSame(['Ada' => 1, 'Bob' => 1], array_column($detail['persons'], 'owed', 'displayName'));
        // The result is in: the load is on the console no more
        self::assertNull($this->ok('GET', '/groups/running?system=evo5')['code']);
    }

    #[Test]
    public function a_group_made_with_the_code_read_before_the_start_takes_the_started_game(): void {
        $this->onConsole('started', 'ccc-100', [1 => [2 => 'Ada']]);

        $made = $this->ok('POST', '/groups', ['fromGame' => 'evo5-loaded']);

        self::assertSame($made['id'], (int) DB::select('session_loads', '[group_id]')->where('[load_id] = %s', 'ccc-100')->fetchSingle(false));
    }

    /** @return iterable<string,array{string}> */
    public static function cancels(): iterable {
        yield 'stopped in LAC' => ['lac'];
        yield 'stopped on the console' => ['console'];
    }

    #[Test]
    #[DataProvider('cancels')]
    public function a_game_cancelled_in_the_countdown_is_over_and_a_new_group_gets_the_next_one(string $where): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $first = $this->load($group, [2 => ['name' => 'Kuba', 'person' => $this->people($group)['Kuba'], 'team' => '1']], []);
        $this->starting($first, '+20 seconds');
        self::assertSame('evo5-playing', $this->ok('GET', '/groups/running?system=evo5')['code']);

        $where === 'lac' ? $this->stop() : $this->consoleStates('ARMED', 'STANDBY');

        self::assertNull($this->ok('GET', '/groups/running?system=evo5')['code']);
        self::assertFalse($this->ok('GET', '/groups/' . $group)['playing']);
        $this->load(null, [2 => ['name' => 'Nový', 'team' => '1']], []);
        $running = $this->ok('GET', '/groups/running?system=evo5');
        self::assertSame(['evo5-loaded', null, ['Nový']], [$running['code'], $running['group'], $running['names']]);
        $made = $this->ok('POST', '/groups', ['fromGame' => $running['code']]);
        $loads = array_column(DB::select('session_loads', '[load_id], [group_id]')->fetchAll(cache: false), 'group_id', 'load_id');
        self::assertSame([$group, $made['id']], [(int) $loads[$first], (int) end($loads)]);
        self::assertCount(2, $loads);
    }

    /** Without a new load: LAC sends its last load file anew, or the console arms what it had */
    #[Test]
    #[DataProvider('cancels')]
    public function a_cancelled_load_armed_and_started_again_is_the_running_game(string $where): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $load = $this->load($group, [2 => ['name' => 'Kuba', 'person' => $this->people($group)['Kuba'], 'team' => '1']], []);
        $this->starting($load, '+20 seconds');
        $where === 'lac' ? $this->stop() : $this->consoleStates('ARMED', 'STANDBY');
        self::assertNull($this->ok('GET', '/groups/running?system=evo5')['code']);

        $this->onConsole('loaded', $load, [1 => [2 => 'Kuba']]);
        $armed = Info::get('evo5-game-loaded');
        $armed->fileTime = new DateTimeImmutable('+2 seconds');
        Info::set('evo5-game-loaded', $armed);
        self::assertSame('evo5-loaded', $this->ok('GET', '/groups/running?system=evo5')['code']);

        $this->starting($load, '+40 seconds');
        self::assertSame('evo5-playing', $this->ok('GET', '/groups/running?system=evo5')['code']);
        self::assertTrue($this->ok('GET', '/groups/' . $group)['playing']);
    }

    #[Test]
    public function a_game_under_way_is_not_cancelled_by_stop(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $load = $this->load($group, [2 => ['name' => 'Kuba', 'person' => $this->people($group)['Kuba'], 'team' => '1']], []);
        $this->starting($load, '-5 seconds');

        // It ends early, and its result is still to come
        $this->stop();

        self::assertSame('evo5-playing', $this->ok('GET', '/groups/running?system=evo5')['code']);
        self::assertFalse($this->ok('GET', '/api/game/loaded?system=evo5')['ended']);
    }

    /**
     * A load over an armed game, in the agent's order: it cancels the armed one, says it stands by and only then loads.
     * LAC has the next game sent by then, which that standby must not end.
     */
    #[Test]
    public function the_standby_between_two_loads_ends_the_armed_game_and_not_the_one_just_sent(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $kuba = ['name' => 'Kuba', 'person' => $this->people($group)['Kuba'], 'team' => '1'];
        [$first, $second] = $this->prepare($group, $this->people($group), 2);
        $armed = $this->load($group, [2 => $kuba], [], $first);
        $this->onConsole('loaded', $armed, [1 => [2 => 'Kuba']]);
        $this->consoleStates('ARMED');
        // The operator's next load comes seconds after the console showed the first one as armed
        sleep(1);
        $next = $this->load($group, [2 => ['name' => 'Nový', 'team' => '1']], [], $second);

        $this->consoleStates('STANDBY');

        $running = $this->ok('GET', '/groups/running?system=evo5');
        self::assertSame(['evo5-loaded', ['Nový']], [$running['code'], $running['names']]);
        self::assertSame([$first], $this->line($group), 'the game just sent is on its way, not back in the line');

        // The console arms it, and it is given up in the countdown: now that standby ends it
        $this->consoleStates('ARMED');
        $this->starting($next, '+20 seconds');
        self::assertFalse($this->ok('GET', '/api/game/loaded?system=evo5')['ended']);

        $this->consoleStates('STANDBY');

        self::assertTrue($this->ok('GET', '/api/game/loaded?system=evo5')['ended']);
        self::assertNull($this->ok('GET', '/groups/running?system=evo5')['code']);
        self::assertSame([$first, $second], $this->line($group));
    }

    /** @return iterable<string,array{string,bool}> */
    public static function clocks(): iterable {
        yield 'stopped in LAC' => ['lac', true];
        yield 'stopped on the console' => ['console', true];
        yield 'stopped in LAC without the session groups' => ['lac', false];
    }

    /** The console writes nothing more for a game given up in its countdown: the pages' clock would count it down */
    #[Test]
    #[DataProvider('clocks')]
    public function the_clock_ends_with_a_game_cancelled_in_the_countdown(string $where, bool $groups): void {
        if ( ! $groups) {
            self::switches(false);
        }
        $this->starting('ddd-100', '+20 seconds');
        self::assertFalse($this->ok('GET', '/api/game/loaded?system=evo5')['ended']);

        $where === 'lac' ? $this->stop() : $this->consoleStates('ARMED', 'STANDBY');

        self::assertTrue($this->ok('GET', '/api/game/loaded?system=evo5')['ended']);
        // The same load started again, without a new one: LAC sends its last load file anew, or the console arms it
        $this->starting('ddd-100', '+40 seconds');
        self::assertFalse($this->ok('GET', '/api/game/loaded?system=evo5')['ended']);
    }

    /** Stop right after Start: the console's file of the start is still on its way */
    #[Test]
    public function a_start_file_that_comes_after_the_stop_is_of_the_cancelled_start(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $load = $this->load($group, [2 => ['name' => 'Kuba', 'team' => '1']], []);
        $this->stop();

        $this->starting($load, '+18 seconds');
        self::assertTrue($this->ok('GET', '/api/game/loaded?system=evo5')['ended']);

        $this->starting($load, '+40 seconds');
        self::assertFalse($this->ok('GET', '/api/game/loaded?system=evo5')['ended']);
    }

    /** The console's file of the load says the game starts then: a countdown writes its start ahead */
    private function starting(string $loadId, string $start): void {
        $this->onConsole('started', $loadId, [1 => [2 => 'Kuba']]);
        $state = Info::get('evo5-game-started');
        $state->start = new DateTimeImmutable($start);
        // The page's clock reads the whole game, which needs its mode
        $state->mode = GameModeFactory::findByName('Team deathmatch', GameModeType::TEAM, 'evo5');
        Info::set('evo5-game-started', $state);
    }

    /** What the agent of the console says of it, one state after another; one agent for the whole test */
    private function consoleStates(string ...$states): void {
        $lines = [];
        if ($this->agent === null) {
            $system = (int) DB::select('systems', '[id_system]')->where("[type] = 'evo5'")->fetchSingle(false);
            $registry = App::getContainer()->getByType(DeviceRegistry::class);
            $this->agent = $registry->register(DeviceType::AGENT, 'groups test', $system)->device;
            $lines[] = ['type' => 'hello', 'v' => 0, 'system' => '1', 'run' => 'run-groups'];
        }
        foreach ($states as $state) {
            $lines[] = ['type' => 'state', 'console' => $state];
        }
        App::getContainer()->createInstance(AgentMessageHandler::class, ['heartbeatSeconds' => 15])->handleBody(
            $this->agent,
            implode('', array_map(static fn (array $line) => json_encode($line, JSON_THROW_ON_ERROR) . "\n", $lines)),
        );
    }

    /** @return list<int> The prepared games of the group, in their order */
    private function line(int $group): array {
        return array_column($this->ok('GET', '/groups/' . $group)['queue'], 'id');
    }

    /** Stop on the console's control; the console is only told to end, nobody asks what it was doing */
    private function stop(): void {
        $console = $this->createMock(ConsoleGateway::class);
        $console->expects(self::once())->method('end')->willReturn('ok');
        $console->expects(self::never())->method('status');
        $gateways = $this->createStub(ConsoleGatewayFactory::class);
        $gateways->method('forSystem')->willReturn($console);
        $container = App::getContainer();
        $name = $container->findByType(ConsoleGatewayFactory::class)[0];
        $this->replacedServices[$name] ??= $container->getService($name);
        $container->removeService($name);
        $container->addService($name, $gateways);
        foreach ($container->findByType(GameControl::class) as $control) {
            $container->removeService($control);
        }
        $this->ok('POST', '/control/stop/' . DB::select('systems', '[id_system]')->where("[type] = 'evo5'")->fetchSingle(false));
    }

    /** Every query of the groups fails from now on: their repository talks to a database that is not there */
    private function breakGroups(): void {
        $container = App::getContainer();
        $gone = $container->createInstance(Connection::class, [
            'config' => ['driver' => 'mysqli', 'host' => '127.0.0.1', 'port' => 1, 'user' => 'nobody', 'database' => 'none', 'lazy' => true],
        ]);
        $this->replacedServices['groups.repository'] ??= $container->getService('groups.repository');
        $container->removeService('groups.repository');
        $container->addService('groups.repository', new GroupRepository($gone, new NativeClock()));
        foreach (['groups.details', 'groups.changes', 'groups.people', 'groups.teams', 'groups.gameLinks', 'gamesLoad'] as $name) {
            $container->removeService($name);
        }
        foreach ($container->findByType(GameControl::class) as $control) {
            $container->removeService($control);
        }
    }

    /** Another connection to the database, outside the test's transaction */
    private function otherConnection(): mysqli {
        return new mysqli(
            (string) getenv('DB_HOST'),
            (string) getenv('DB_USER'),
            (string) getenv('DB_PASSWORD'),
            (string) getenv('DB_NAME'),
            (int) getenv('DB_PORT'),
        );
    }

    /** @param callable(): void $command */
    private static function seconds(callable $command): float {
        $start = hrtime(true);
        $command();

        return (hrtime(true) - $start) / 1e9;
    }

    #[Test]
    public function stop_reaches_the_console_while_the_groups_cannot_be_read(): void {
        $this->breakGroups();

        $this->stop();
    }

    #[Test]
    public function a_game_is_loaded_while_the_groups_cannot_be_read(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $this->breakGroups();

        $this->load($group, [2 => ['name' => 'Kuba', 'team' => '1']], []);
    }

    #[Test]
    public function a_load_does_not_wait_while_a_game_is_being_written(): void {
        // A group of the old drawer: the load would take it over, which no write of a game may run beside
        $group = new GameGroup();
        $group->name = 'Stará';
        self::assertTrue($group->save());
        $other = $this->otherConnection();
        $other->query("SELECT GET_LOCK(CONCAT(DATABASE(), ':unified-game-import'), 0)");

        $seconds = self::seconds(fn () => $this->load((int) $group->id, [2 => ['name' => 'Kuba', 'team' => '1']], []));
        $other->close();

        self::assertGreaterThan(0.5, $seconds, 'it did try');
        self::assertLessThan(5, $seconds);
    }

    #[Test]
    public function a_load_does_not_wait_for_a_locked_group(): void {
        $other = $this->otherConnection();
        $other->query("INSERT INTO `game_groups` (`name`, `active`) VALUES ('Zamčená', 1)");
        $group = (int) $other->insert_id;
        $other->query("INSERT INTO `session_groups` (`id`, `name`, `active`, `created_at`) VALUES ({$group}, 'Zamčená', 1, NOW())");
        $other->query("INSERT INTO `session_group_state` (`group_id`, `last_activity_at`) VALUES ({$group}, NOW())");
        try {
            $other->begin_transaction();
            $other->query("SELECT 1 FROM `game_groups` WHERE `id_group` = {$group} FOR UPDATE");

            $seconds = self::seconds(fn () => $this->load($group, [2 => ['name' => 'Kuba', 'team' => '1']], []));
        } finally {
            $other->rollback();
            $other->query("DELETE FROM `session_groups` WHERE `id` = {$group}");
            $other->query("DELETE FROM `game_groups` WHERE `id_group` = {$group}");
            $other->close();
        }

        self::assertGreaterThan(0.5, $seconds, 'it did try');
        self::assertLessThan(5, $seconds);
    }

    #[Test]
    public function the_same_undo_twice_changes_nothing(): void {
        $group = SessionGroupWorld::birthday(games: 2);
        $path = '/groups/' . $group . '/payments';
        $this->ok('POST', $path, ['everybody' => 3]);
        $click = $this->ok('POST', $path, ['everybody' => 3])['undo'];
        $once = $this->ok('POST', $path . '/undo', ['undo' => $click])['payments'];

        self::assertSame($once, $this->ok('POST', $path . '/undo', ['undo' => $click])['payments']);
        $other = SessionGroupWorld::birthday('Jiní', 0);
        self::assertSame(422, $this->api('POST', '/groups/' . $other . '/payments/undo', ['undo' => $click])[0]);
    }

    #[Test]
    public function the_teams_that_waited_and_have_not_met_are_suggested(): void {
        $group = SessionGroupWorld::school(games: 1);

        $suggestion = $this->ok('GET', '/groups/' . $group)['suggestion'];

        $teams = array_column($this->ok('GET', '/groups/' . $group)['teams'], 'name', 'id');
        self::assertSame(['Rysi', 'Vlci'], array_map(static fn (int $id) => $teams[$id], $suggestion['teamIds']));
        self::assertSame(0, $suggestion['reason']['met']);
    }

    #[Test]
    public function a_result_given_to_nobody_stays_nobodys_when_the_games_group_is_saved_again(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $people = $this->people($group);
        $other = SessionGroupWorld::birthday('Jiní', 0);
        $this->load($group, [2 => ['name' => 'Kuba', 'team' => '1'], 3 => ['name' => 'Terka', 'team' => '1']], []);
        $this->import($this->resultFile($group));
        $code = $this->ok('GET', '/groups/' . $group)['gamesPlayed'][0]['code'];
        $this->ok('POST', '/groups/' . $group . '/games/' . $code . '/persons', ['assignments' => [['vest' => 3, 'personId' => null]]]);
        $of = fn (int $of): array => array_column(
            array_column($this->ok('GET', '/groups/' . $of)['gamesPlayed'], 'players', 'code')[$code],
            'personId',
            'vest',
        );

        // Closing the dialog of the game's group saves the group it is in already
        $this->ok('POST', '/api/games/' . $code . '/group', ['groupId' => $group]);
        self::assertSame([$people['Kuba'], null], [$of($group)[2], $of($group)[3]]);

        $this->ok('POST', '/api/games/' . $code . '/group', ['groupId' => $other]);
        self::assertNotNull($of($other)[2]);
        self::assertNull($of($other)[3]);

        // A person given by hand is not "nobody": taken out and put back, the game is theirs by the name again
        $this->ok('POST', '/api/games/' . $code . '/group', ['groupId' => $group]);
        $this->ok('POST', '/groups/' . $group . '/games/' . $code . '/persons', ['assignments' => [['vest' => 3, 'personId' => $people['Terka']]]]);
        $this->ok('POST', '/api/games/' . $code . '/group', ['groupId' => 0]);
        $this->ok('POST', '/api/games/' . $code . '/group', ['groupId' => $group]);
        self::assertSame($people['Terka'], $of($group)[3]);
    }

    #[Test]
    public function a_game_that_comes_back_is_the_renamed_persons_again(): void {
        $group = SessionGroupWorld::birthday(games: 1);
        $other = SessionGroupWorld::birthday('Jiní', 0);
        $people = $this->people($group);
        $code = $this->ok('GET', '/groups/' . $group)['gamesPlayed'][0]['code'];
        $this->ok('PATCH', '/groups/' . $group . '/people/' . $people['Terka'], ['name' => 'Tereza']);

        $this->move($code, $other);
        $this->move($code, $group);

        self::assertEqualsCanonicalizing(array_values($people), array_values($this->people($group)));
        self::assertSame($people['Terka'], $this->onVest($group, $code, 2));
    }

    #[Test]
    public function a_game_with_a_former_name_moved_in_is_the_renamed_persons(): void {
        $group = SessionGroupWorld::birthday(games: 1);
        $people = $this->people($group);
        $this->ok('PATCH', '/groups/' . $group . '/people/' . $people['Terka'], ['name' => 'Tereza']);
        // A game she played before anybody made the group: its result says the name of then
        $code = SessionGroupWorld::game(
            null,
            [['id' => null, 'name' => 'A', 'color' => 0, 'people' => ['Terka'], 'ids' => [null]]],
            new DateTimeImmutable('-3 hours'),
        );

        $this->move($code, $group);

        self::assertSame($people['Terka'], $this->onVest($group, $code, 1));
    }

    #[Test]
    public function a_game_of_somebody_merged_while_it_was_away_comes_back_to_who_stayed(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $other = SessionGroupWorld::birthday('Jiní', 0);
        $path = '/groups/' . $group;
        $kuba = $this->people($group)['Kuba'];
        $this->ok('POST', $path . '/people', ['people' => [['name' => 'Bourák']]]);
        $late = $this->people($group)['Bourák'];
        $code = SessionGroupWorld::game(
            $group,
            [['id' => null, 'name' => 'A', 'color' => 0, 'people' => ['Bourák'], 'ids' => [$late]]],
            new DateTimeImmutable('-1 hour'),
        );
        $this->move($code, $other);
        $merged = $this->ok('POST', $path . '/people/' . $late . '/merge', ['into' => $kuba]);

        $this->move($code, $group);
        self::assertSame($kuba, $this->onVest($group, $code, 1));
        self::assertArrayNotHasKey('Bourák', $this->people($group));

        // Taken back, the name is its own person's again
        $this->move($code, $other);
        $this->ok('POST', $path . '/merge/undo', ['undo' => $merged['undo']]);
        $this->move($code, $group);
        self::assertSame($this->people($group)['Bourák'], $this->onVest($group, $code, 1));
    }

    #[Test]
    public function a_name_two_people_have_played_under_is_not_guessed_between(): void {
        $group = SessionGroupWorld::birthday(games: 1);
        $other = SessionGroupWorld::birthday('Jiní', 0);
        $path = '/groups/' . $group;
        $people = $this->people($group);
        $code = $this->ok('GET', $path)['gamesPlayed'][0]['code'];
        $this->ok('PATCH', $path . '/people/' . $people['Terka'], ['name' => 'Tereza']);
        // A second Terka, who played and was renamed too
        $this->ok('POST', $path . '/people', ['people' => [['name' => 'Terka']]]);
        $second = $this->people($group)['Terka'];
        SessionGroupWorld::game(
            $group,
            [['id' => null, 'name' => 'A', 'color' => 0, 'people' => ['Terka'], 'ids' => [$second]]],
            new DateTimeImmutable('-1 minute'),
        );
        $this->ok('PATCH', $path . '/people/' . $second, ['name' => 'Terezie']);

        $this->move($code, $other);
        $this->move($code, $group);

        self::assertNotContains($this->onVest($group, $code, 2), [$people['Terka'], $second]);
        self::assertSame($this->people($group)['Terka'], $this->onVest($group, $code, 2));
    }

    #[Test]
    public function a_game_of_a_group_no_load_recorded_joins_its_players_by_name_and_they_owe_it(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $known = $this->ok('POST', '/groups/' . $group . '/people', ['people' => [['name' => 'Player 01']]]);
        $known = array_column($known['persons'], 'id', 'displayName')['Player 01'];

        // The file names the group, no load says who was put on which vest
        $this->import($this->resultFile($group, 'x-1'));

        $detail = $this->ok('GET', '/groups/' . $group);
        $persons = array_column($detail['persons'], null, 'displayName');
        self::assertSame([$known, 1], [$persons['Player 01']['id'], $persons['Player 01']['owed']]);
        self::assertSame(1, $persons['Player 02']['owed']);
        self::assertSame($persons['Player 02']['id'], array_column($detail['gamesPlayed'][0]['players'], 'personId', 'vest')[3]);
    }

    /**
     * @param array<int,array<string,int|string>> $players By vest
     * @param array<int,array<string,int|string>> $teams   By colour
     *
     * @return string The id of the load the group recorded, empty without a group
     */
    private function load(?int $groupId, array $players, array $teams, ?int $queueItem = null, bool $solo = false): string {
        $mode = (int) DB::select('game_modes', '[id_mode]')->where('[type] = %s AND [active] = 1', $solo ? 'SOLO' : 'TEAM')->orderBy('[id_mode]')->fetchSingle(false);
        $system = (int) DB::select('systems', '[id_system]')->where("[type] = 'evo5'")->fetchSingle(false);
        $before = $this->loads();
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

        return array_values(array_diff($this->loads(), $before))[0] ?? '';
    }

    /** @return list<string> */
    private function loads(): array {
        return array_map(
            static fn ($row) => (string) $row->load_id,
            array_values(DB::select('session_loads', '[load_id]')->fetchAll(cache: false)),
        );
    }

    /** @phpstan-ignore missingType.generics */
    private function parse(string $file): Game {
        clearstatcache();
        ModelRepository::clearInstances();
        $parser = App::getContainer()->getService('result.parser.evo5');

        return App::getContainer()->getByType(ResultFileImporter::class)->parse($parser, 'evo5', $file, new Logger(LOG_DIR, 'results'));
    }

    /**
     * The result file of the game LAC loaded, as the console writes the load's data back into it. The golden game was
     * played years ago, so the recorded load moves to a minute before it.
     */
    private function resultFile(?int $groupId, ?string $loadId = null): string {
        $loadId ??= $this->loads()[0];
        [$hash] = explode('-', $loadId);
        preg_match('/^TIMING\{[^,]+,[^,]+,[^,]+,\s*(\d+)/m', (string) file_get_contents(self::RESULT), $match);
        $loadTime = (DateTimeImmutable::createFromFormat('YmdHis', $match[1] ?? '') ?: self::fail('No start'))->getTimestamp() - 60;
        DB::update('session_loads', ['load_id' => $hash . '-' . $loadTime], ['[load_id] = %s', $loadId]);
        // What LAC remembers of the load is of the same load
        $memory = Info::get(CurrentGames::MEMORY);
        $sent = $memory['sent']['evo5'] ?? null;
        if ($sent?->loadId === $loadId) {
            $memory['sent']['evo5'] = new CurrentGame(...[...get_object_vars($sent), 'loadId' => $hash . '-' . $loadTime]);
            Info::set(CurrentGames::MEMORY, $memory);
        }
        $meta = json_encode(
            ['hash' => $hash, 'loadTime' => $loadTime, 'mode' => '3-TEAM-TMA'] + ($groupId === null ? [] : ['group' => $groupId]),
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
