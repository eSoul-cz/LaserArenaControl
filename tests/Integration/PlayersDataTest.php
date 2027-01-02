<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Models\Auth\Player as Account;
use Lsr\Core\App;
use Lsr\Db\DB;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Spiral\RoadRunner\Metrics\Metrics;
use Tests\Support\InProcessClient;
use Tests\Support\LigaPayloadWorld;
use Tests\Support\LigaStub;
use Tests\Support\SessionGroupsOn;
use Tests\Support\SessionGroupWorld;
use Tests\Support\UnifiedGamesSandbox;

/**
 * The e-mail and the birthday of a registered player leave LAC only in the operator's list of players (`/players`).
 * No page meant for customers, and no answer about a game or a group, carries them.
 */
final class PlayersDataTest extends TestCase
{
    use UnifiedGamesSandbox;
    use SessionGroupsOn;

    private const string EMAIL = 'tajna.adresa@example.invalid';
    private const string LIGA_EMAIL = 'liga.adresa@example.invalid';

    #[After]
    protected function forgetTheSystemThePagesChose(): void {
        // The pages keep it in the session, which the tests after this one share
        App::getInstance()->session->delete('active_lg_system');
    }

    #[Test]
    public function the_liga_page_of_the_customers_lists_players_by_name_code_and_skill_only(): void {
        $stub = LigaStub::start($this->createStub(Metrics::class));
        try {
            $stub->players([
                ['nickname' => 'Nejlepší', 'email' => self::LIGA_EMAIL, 'birthday' => '1987-03-14T00:00:00+01:00']
                + LigaPayloadWorld::ligaAccount('1-DATA1'),
            ]);

            $top = $this->answer('GET', '/public/liga/players');
            self::assertSame(['nickname', 'code', 'rank'], array_keys($top[0]));
            self::assertSame('1-DATA1', $top[0]['code']);
        } finally {
            $stub->stop();
        }
    }

    #[Test]
    public function a_registration_is_answered_without_the_e_mail(): void {
        $stub = LigaStub::start($this->createStub(Metrics::class));
        try {
            $stub->account(['nickname' => 'Nováček', 'email' => self::LIGA_EMAIL] + LigaPayloadWorld::ligaAccount('1-DATA2'));

            $registered = $this->answer(
                'POST',
                '/public/liga',
                ['name' => 'Nováček', 'email' => self::LIGA_EMAIL, 'password' => 'heslo-heslo'],
            );
            self::assertSame(['nickname', 'code', 'rank'], array_keys($registered));
            self::assertSame('1-DATA2', $registered['code']);
        } finally {
            $stub->stop();
        }
    }

    #[Test]
    public function a_player_asked_for_in_laserliga_by_code_comes_without_e_mail_and_birthday(): void {
        $stub = LigaStub::start($this->createStub(Metrics::class));
        try {
            $stub->account(
                ['nickname' => 'Daleký', 'email' => self::LIGA_EMAIL, 'birthday' => '1987-03-14T00:00:00+01:00']
                + LigaPayloadWorld::ligaAccount('1-DATA3'),
            );

            foreach (['/players/find/1-DATA3', '/players/sync/1-DATA3'] as $path) {
                $found = $this->answer('GET', $path);
                self::assertSame(['nickname', 'code', 'rank', 'birthdayToday'], array_keys($found), $path);
            }
        } finally {
            $stub->stop();
        }
    }

    #[Test]
    public function pages_and_answers_about_games_and_groups_carry_no_account_data(): void {
        DB::insert(Account::TABLE, [
            'code' => '1-DATA4', 'nickname' => 'Kuba', 'email' => self::EMAIL, 'birthday' => '1987-03-14',
        ]);
        $account = DB::getInsertId();
        $group = SessionGroupWorld::birthday(games: 1);
        $game = (string) DB::select('games', '[code]')->fetchSingle(false);
        DB::update('game_players', ['user_id' => $account], ['[name] = %s', 'Kuba']);

        $paths = [
            '/public',
            '/public/games',
            '/public/games/' . $game,
            '/gate',
            '/api/games/' . $game,
            '/results/' . $game,
            '/gameGroups?all=1',
            '/gameGroups/' . $group,
            '/gameGroups/' . $group . '/print',
            '/groups/' . $group,
            '/groups/' . $group . '/print',
            '/tables',
            '/prepared',
        ];
        foreach ($paths as $path) {
            $body = $this->body('GET', $path);
            self::assertStringNotContainsString(self::EMAIL, $body, $path);
            self::assertDoesNotMatchRegularExpression('/1987-03-14|14\.\s?0?3\.\s?1987/', $body, $path);
        }
        // The operator's list is where they are read
        $list = $this->body('GET', '/players');
        self::assertStringContainsString(self::EMAIL, $list);
        self::assertStringContainsString('14. 3. 1987', $list);
    }

    /**
     * @param array<string,mixed>|null $body
     *
     * @return array<mixed>
     */
    private function answer(string $method, string $path, ?array $body = null): array {
        return (array) json_decode($this->body($method, $path, $body), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param array<string,mixed>|null $body */
    private function body(string $method, string $path, ?array $body = null): string {
        $response = InProcessClient::send(
            $method,
            $path,
            $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR),
            $body === null ? [] : ['Accept' => 'application/json'],
        );
        $response->getBody()->rewind();
        $content = $response->getBody()->getContents();
        self::assertSame(200, $response->getStatusCode(), $path . ': ' . substr($content, 0, 500));

        return $content;
    }
}
