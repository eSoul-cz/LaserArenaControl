<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Competition\Models\Game;
use App\Competition\Models\GameTeam;
use App\Competition\Models\Group as MatchGroup;
use App\Competition\Models\League;
use App\Competition\Models\Player;
use App\Competition\Models\Team;
use App\Competition\Models\Tournament;
use DateTimeImmutable;
use LogicException;
use Lsr\Db\DB;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\Pages\PageProbe;
use Tests\Support\Pages\PageWorld;
use Tests\Support\Pages\UsesPageWorld;

/**
 * What `/api/tournament` answers: the tournament's own values and, for one tournament, its groups, teams, players and
 * matches, each pointing to the others by id. A page probe has a memory limit, so an answer that does not end fails.
 *
 * Needs an installed database without games, made for tests, and Redis; run with `composer test:db`.
 */
final class TournamentApiTest extends TestCase
{
    use UsesPageWorld {
        tearDownAfterClass as destroyWorld;
    }

    /** @var array{tournament:int,league:int,group:int,teams:list<int>,players:list<int>,matches:list<int>}|null */
    private static ?array $cup = null;

    private static function games(): array {
        return [
            'first'  => 'evo5-0504013-0953_archive-3-team-tma',
            'second' => 'evo5-0504013-0957_archive-3-team-zakladny',
        ];
    }

    public static function tearDownAfterClass(): void {
        if (self::$cup !== null) {
            DB::delete(Tournament::TABLE, ['[id_tournament] = %i', self::$cup['tournament']]);
            DB::delete(League::TABLE, ['[id_league] = %i', self::$cup['league']]);
            self::$cup = null;
        }
        self::destroyWorld();
    }

    protected function setUp(): void {
        parent::setUp();
        $this->world();
        PageWorld::idleArena();
        self::$cup ??= $this->arrange();
    }

    #[Test]
    public function a_tournament_answers_its_values_with_its_teams_players_and_matches(): void {
        $cup = self::$cup ?? throw new LogicException('No tournament');
        [$red, $green] = $cup['teams'];
        $slots = static fn (array ...$slots): array => array_map(
            static fn (array $slot): array => ['key' => $slot[0], 'team' => $slot[1], 'position' => null, 'score' => $slot[2], 'points' => $slot[3]],
            $slots,
        );

        $answer = $this->get('/api/tournament/' . $cup['tournament']);

        self::assertSame(
            $this->values() + [
                'groups'  => [['id' => $cup['group'], 'idPublic' => null, 'name' => 'API group']],
                'teams'   => [
                    ['id' => $red, 'idPublic' => null, 'name' => 'API red', 'image' => null, 'points' => 3],
                    ['id' => $green, 'idPublic' => 501, 'name' => 'API green', 'image' => null, 'points' => 0],
                ],
                // No contact details: the address answers everyone on the arena's network
                'players' => [
                    [
                        'id' => $cup['players'][0], 'idPublic' => null, 'team' => $red, 'nickname' => 'API one',
                        'name' => 'Ada', 'surname' => null, 'captain' => true, 'sub' => false, 'skill' => 'BEGINNER', 'image' => null,
                    ],
                    [
                        'id' => $cup['players'][1], 'idPublic' => null, 'team' => $green, 'nickname' => 'API two',
                        'name' => null, 'surname' => null, 'captain' => false, 'sub' => true, 'skill' => 'BEGINNER', 'image' => null,
                    ],
                ],
                'games'   => [
                    [
                        'id'    => $cup['matches'][0], 'idPublic' => null, 'group' => $cup['group'],
                        'code'  => $this->world()->code('first'), 'start' => '2022-09-18T10:00:00+00:00',
                        'teams' => $slots([0, $red, 1200, 3], [1, $green, 800, 0]),
                    ],
                    [
                        'id'    => $cup['matches'][1], 'idPublic' => null, 'group' => null,
                        'code'  => $this->world()->code('second'), 'start' => '2022-09-18T10:30:00+00:00',
                        'teams' => $slots([0, $green, null, null], [1, null, null, null]),
                    ],
                ],
            ],
            $answer,
        );
    }

    #[Test]
    public function the_list_of_tournaments_answers_their_values_only(): void {
        $list = $this->get('/api/tournament');

        self::assertContains($this->values(), $list);
    }

    /** @return array<array-key, mixed> */
    private function get(string $path): array {
        $page = PageProbe::get($path);
        self::assertSame(200, $page->status, $page->body);
        $answer = json_decode($page->body, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);

        // The times are written in the zone of the server
        array_walk_recursive($answer, static function (mixed &$value, int|string $key): void {
            if ($key === 'start' && is_string($value)) {
                $value = substr($value, 0, 19) . '+00:00';
            }
        });

        return $answer;
    }

    /** @return array<string, mixed> */
    private function values(): array {
        $cup = self::$cup ?? throw new LogicException('No tournament');

        return [
            'id'          => $cup['tournament'],
            'idPublic'    => 700,
            'name'        => 'API test cup',
            'description' => 'Two matches',
            'image'       => null,
            'format'      => 'TEAM',
            'teamsInGame' => 2,
            'teamSize'    => 1,
            'subCount'    => 0,
            'points'      => ['win' => 3, 'draw' => 1, 'loss' => 0, 'second' => 2, 'third' => 1, 'other' => []],
            'gameLength'  => 15,
            'gamePause'   => 5,
            'active'      => true,
            'start'       => '2022-09-18T10:00:00+00:00',
            'end'         => null,
            'group'       => null,
            'league'      => ['id' => $cup['league'], 'idPublic' => null, 'name' => 'API league', 'description' => null, 'image' => null],
        ];
    }

    /** @return array{tournament:int,league:int,group:int,teams:list<int>,players:list<int>,matches:list<int>} */
    private function arrange(): array {
        DB::insert(League::TABLE, ['name' => 'API league']);
        $league = DB::getInsertId();
        DB::insert(Tournament::TABLE, [
            'id_public'   => 700,
            'id_league'   => $league,
            'name'        => 'API test cup',
            'description' => 'Two matches',
            'format'      => 'TEAM',
            'start'       => new DateTimeImmutable('2022-09-18 10:00:00'),
        ]);
        $tournament = DB::getInsertId();
        DB::insert(MatchGroup::TABLE, ['id_tournament' => $tournament, 'name' => 'API group']);
        $group = DB::getInsertId();

        $teams = [];
        foreach (['API red' => [null, 3], 'API green' => [501, 0]] as $name => [$public, $points]) {
            DB::insert(Team::TABLE, ['id_tournament' => $tournament, 'name' => $name, 'id_public' => $public, 'points' => $points]);
            $teams[] = DB::getInsertId();
        }
        $players = [];
        foreach ([['API one', 'Ada', true, false], ['API two', null, false, true]] as $index => [$nickname, $name, $captain, $sub]) {
            DB::insert(Player::TABLE, [
                'id_tournament' => $tournament,
                'id_team'       => $teams[$index],
                'nickname'      => $nickname,
                'name'          => $name,
                'captain'       => $captain,
                'sub'           => $sub,
                'email'         => 'api-test@example.com',
                'phone'         => '+420 000 000 000',
            ]);
            $players[] = DB::getInsertId();
        }

        $matches = [];
        $schedule = [
            ['10:00', 'first', $group, [[$teams[0], 1200, 3], [$teams[1], 800, 0]]],
            ['10:30', 'second', null, [[$teams[1], null, null], [null, null, null]]],
        ];
        foreach ($schedule as [$time, $game, $matchGroup, $slots]) {
            DB::insert(Game::TABLE, [
                'id_tournament' => $tournament,
                'id_group'      => $matchGroup,
                'code'          => $this->world()->code($game),
                'start'         => new DateTimeImmutable('2022-09-18 ' . $time . ':00'),
            ]);
            $match = DB::getInsertId();
            $matches[] = $match;
            foreach ($slots as $key => [$team, $score, $points]) {
                DB::insert(GameTeam::TABLE, ['id_game' => $match, 'key' => $key, 'id_team' => $team, 'score' => $score, 'points' => $points]);
            }
        }

        return ['tournament' => $tournament, 'league' => $league, 'group' => $group, 'teams' => $teams, 'players' => $players, 'matches' => $matches];
    }
}
