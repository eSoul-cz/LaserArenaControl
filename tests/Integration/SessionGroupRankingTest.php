<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Info;
use App\Groups\Application\GroupAnnouncement;
use DateTimeImmutable;
use Lsr\Core\App;
use Lsr\LgDomain\Db\DibiGameRepository;
use Lsr\LgDomain\Game\Game;
use Lsr\LgDomain\Game\Player;
use Lsr\LgDomain\Game\Stats\BonusCounts;
use Lsr\LgDomain\Game\Stats\Evo5PlayerStats;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Game\Team;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\InProcessClient;
use Tests\Support\SessionGroupApi;
use Tests\Support\SessionGroupsOn;
use Tests\Support\SessionGroupWorld;
use Tests\Support\UnifiedGamesSandbox;

/**
 * The ranking of a session group: in its detail, on the printed sheet and on the gate.
 */
final class SessionGroupRankingTest extends TestCase
{
    use UnifiedGamesSandbox;
    use SessionGroupsOn;
    use SessionGroupApi;

    #[Test]
    public function the_group_ranks_its_people_and_teams_with_the_games_added_to_it_later(): void {
        $group = SessionGroupWorld::birthday(games: 2);
        // A game played without the group and set to it afterwards: nobody on its vests is linked to a person
        SessionGroupWorld::game(
            $group,
            [
                ['id' => null, 'name' => 'Red team', 'color' => 0, 'people' => ['kuba', 'Host'], 'ids' => []],
                ['id' => null, 'name' => 'Green team', 'color' => 1, 'people' => ['Terka'], 'ids' => []],
            ],
            new DateTimeImmutable('-1 minute'),
        );

        $detail = $this->ok('GET', '/groups/' . $group);
        $ranking = $detail['ranking'];
        $ids = array_column($detail['persons'], 'id', 'displayName');

        self::assertSame(
            [
                [1, $ids['Kuba'], 'Kuba', 493, 3],
                [2, null, 'Host', 486, 1],
                [3, $ids['Terka'], 'Terka', 484, 3],
                [4, $ids['Míša'], 'Míša', 479, 2],
            ],
            array_map(
                static fn (array $p) => [$p['place'], $p['personId'], $p['name'], $p['skill'], $p['games']],
                array_slice($ranking['people'], 0, 4),
            ),
        );
        self::assertCount(9, $ranking['people']);
        self::assertSame(
            [['Červení', 6, 2], ['Red team', 3, 1], ['Zelení', 0, 2], ['Green team', 0, 1]],
            array_map(static fn (array $t) => [$t['name'], $t['points'], $t['games']], $ranking['teams']),
        );
        self::assertSame(['Kuba', 'Terka', 'Míša', 'Šimon'], $ranking['teams'][0]['people']);
    }

    #[Test]
    public function the_printed_sheet_has_the_ranking_and_a_code_to_the_latest_game_of_the_group(): void {
        $group = SessionGroupWorld::birthday(games: 2);
        $games = $this->ok('GET', '/groups/' . $group)['gamesPlayed'];

        [$status, $html] = $this->page('/groups/' . $group . '/print');

        self::assertSame(200, $status, $html);
        $text = (string) preg_replace('/\s+/', ' ', strip_tags($html));
        self::assertStringContainsString('Kubovy narozeniny', $text);
        self::assertMatchesRegularExpression('/1\. Kuba.*493.*2\. Terka.*486.*8\. Robin/', $text);
        self::assertStringContainsString('Červení', $text);
        self::assertStringContainsString('/g/' . $games[1]['code'], $text);
        self::assertStringContainsString('<svg', $html);
    }

    #[Test]
    public function announcing_the_results_shows_the_ranking_on_the_gate_and_stops_hiding_them(): void {
        $group = SessionGroupWorld::birthday(games: 2);
        $this->ok('PATCH', '/groups/' . $group, ['resultsHidden' => true]);
        self::assertNotSame('gate.screens.group_ranking', $this->gate()[0]);

        $detail = $this->ok('POST', '/groups/' . $group . '/announce');

        self::assertFalse($detail['resultsHidden']);
        [$screen, $html, $reload] = $this->gate();
        self::assertSame('gate.screens.group_ranking', $screen);
        self::assertStringContainsString('Kubovy narozeniny', $html);
        self::assertStringContainsString('Šimon', $html);
        self::assertStringContainsString('Zelení', $html);
        self::assertGreaterThan(0, $reload);
        self::assertContains('gate-reload', array_column($this->hub->published, 'type'));

        // It ends as a game shown by hand does: by the idle and load buttons, another game, or its time
        $this->ok('POST', '/gate/idle/evo5');
        self::assertNotSame('gate.screens.group_ranking', $this->gate()[0]);

        $this->ok('POST', '/groups/' . $group . '/announce');
        $this->ok('POST', '/gate/set/all', ['game' => 'last']);
        self::assertStringContainsString('gate.screens.results', $this->gate()[0]);

        $this->ok('POST', '/groups/' . $group . '/announce');
        Info::set(GroupAnnouncement::KEY, ['group' => $group, 'time' => time() - 3600]);
        self::assertNotSame('gate.screens.group_ranking', $this->gate()[0]);
    }

    #[Test]
    public function announcing_the_results_takes_an_own_event_off_the_gate(): void {
        $group = SessionGroupWorld::birthday(games: 1);
        $this->ok('POST', '/gate/event', ['event' => 'party', 'time' => 600]);

        $this->ok('POST', '/groups/' . $group . '/announce');

        self::assertSame('gate.screens.group_ranking', $this->gate()[0]);
    }

    #[Test]
    public function a_game_is_won_by_the_team_its_mode_names_whatever_the_score(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $ids = array_column($this->ok('GET', '/groups/' . $group)['persons'], 'id', 'displayName');
        // Counter Strike against people who are not the group's: our team is out of lives, theirs is not
        $this->duel(
            null,
            'CSGO',
            ['name' => 'Kuba', 'id' => $ids['Kuba'], 'score' => 900, 'hits' => 5, 'deaths' => 3, 'shields' => 0],
            ['name' => 'Cizí', 'id' => null, 'score' => 100, 'hits' => 9, 'deaths' => 0, 'shields' => 0],
        );
        // Bases: a team's shields are its base destroyed by the other one
        $this->duel(
            $group,
            'Základny',
            ['name' => 'Terka', 'id' => $ids['Terka'], 'score' => 100, 'hits' => 1, 'deaths' => 1, 'shields' => 0],
            ['name' => 'Host', 'id' => null, 'score' => 900, 'hits' => 9, 'deaths' => 1, 'shields' => 1],
        );

        $teams = $this->ok('GET', '/groups/' . $group)['ranking']['teams'];

        $lines = [];
        foreach ($teams as $team) {
            $lines[implode(',', $team['people'])] = [$team['wins'], $team['draws'], $team['losses']];
        }
        ksort($lines);
        self::assertSame(['Host' => [0, 0, 1], 'Kuba' => [0, 0, 1], 'Terka' => [1, 0, 0]], $lines);
    }

    #[Test]
    public function two_of_one_name_in_one_game_stay_two_people(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $side = static fn (int $color, string $name): array
            => ['id' => null, 'name' => $name, 'color' => $color, 'people' => ['Honza', 'Kuba'], 'ids' => []];
        SessionGroupWorld::game($group, [$side(0, 'Red'), $side(1, 'Green')], new DateTimeImmutable('-1 minute'));

        $detail = $this->ok('GET', '/groups/' . $group);
        $kuba = array_column($detail['persons'], 'id', 'displayName')['Kuba'];
        $people = array_map(static fn (array $p) => [$p['name'], $p['personId']], $detail['ranking']['people']);
        sort($people);

        // The group's Kuba is one of the two of his name; the other is someone else
        self::assertSame([['Honza', null], ['Honza', null], ['Kuba', null], ['Kuba', $kuba]], $people);
        self::assertCount(2, $detail['ranking']['teams']);
    }

    /**
     * A finished game of two sides of one player each.
     *
     * @param array{name:string,id:int|null,score:int,hits:int,deaths:int,shields:int} $red
     * @param array{name:string,id:int|null,score:int,hits:int,deaths:int,shields:int} $green
     */
    private function duel(?int $groupId, string $mode, array $red, array $green): void {
        $start = new DateTimeImmutable('-1 hour');
        $game = new Game(System::Evo5, 'g' . bin2hex(random_bytes(6)), $start, modeName: $mode, end: $start->modify('+15 minutes'), lives: 3, groupId: $groupId);
        foreach ([$red, $green] as $color => $data) {
            $side = new Team($color, $data['name'], $data['score'], position: $data['score'] >= 500 ? 1 : 2);
            $game->addTeam($side);
            $player = new Player(System::Evo5, $color + 1, $data['name'], $data['score'], 300, hits: $data['hits'], deaths: $data['deaths']);
            $player->stats = new Evo5PlayerStats(bonus: new BonusCounts(shield: $data['shields']));
            $player->rosterMemberId = $data['id'];
            $game->addPlayer($player, $side);
        }
        $repository = App::getServiceByType(DibiGameRepository::class);
        self::assertInstanceOf(DibiGameRepository::class, $repository);
        $repository->save($game);
    }

    #[Test]
    public function a_group_without_a_finished_game_has_nothing_to_announce(): void {
        $group = SessionGroupWorld::birthday(games: 0);

        [$status, $answer] = $this->api('POST', '/groups/' . $group . '/announce');

        self::assertSame(409, $status);
        self::assertSame('no-results', $answer['values']['reason']);
    }

    /**
     * @return array{int,string}
     */
    private function page(string $path): array {
        $response = InProcessClient::send('GET', $path);
        $response->getBody()->rewind();

        return [$response->getStatusCode(), $response->getBody()->getContents()];
    }

    /**
     * @return array{string,string,int} The screen the default gate shows, its content and when it reloads by itself
     */
    private function gate(): array {
        $response = InProcessClient::send('GET', '/gate');
        $response->getBody()->rewind();

        return [
            $response->getHeaderLine('X-Screen'),
            $response->getBody()->getContents(),
            (int) $response->getHeaderLine('X-Reload-Time'),
        ];
    }
}
