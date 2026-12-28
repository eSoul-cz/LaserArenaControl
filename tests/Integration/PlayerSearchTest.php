<?php

declare(strict_types=1);

namespace Tests\Integration;

use Lsr\Db\DB;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Spiral\RoadRunner\Metrics\Metrics;
use Tests\Support\InProcessClient;
use Tests\Support\LigaPayloadWorld;
use Tests\Support\LigaStub;
use Tests\Support\UnifiedGamesSandbox;

/** The search of registered players needs no sign-in: what it answers, and what finds a player */
final class PlayerSearchTest extends TestCase
{
    use UnifiedGamesSandbox;

    /** Every field of an answer. A new one is a decision: the search answers anybody who asks. */
    private const array FIELDS = ['nickname', 'code', 'rank', 'birthdayToday'];

    #[Test]
    public function a_player_is_answered_with_what_the_pages_show_only(): void {
        DB::insert('players', [
            'code' => '1-SRCH1', 'nickname' => 'Hledaná', 'email' => 'kdo@example.invalid', 'rank' => 321,
            'birthday' => date('2000-m-d'),
        ]);

        foreach (['/players/find?search=Hledan', '/players/find?search=kdo@example.invalid'] as $path) {
            $found = $this->answer($path);
            self::assertSame(['1-SRCH1'], array_column($found, 'code'), $path);
            self::assertSame(self::FIELDS, array_keys($found[0]), $path);
            self::assertTrue($found[0]['birthdayToday'], $path);
        }
        self::assertSame(self::FIELDS, array_keys($this->answer('/players/find/1-SRCH1')));
    }

    #[Test]
    public function a_part_of_an_e_mail_finds_nobody(): void {
        DB::insert('players', ['code' => '1-SRCH2', 'nickname' => 'Jiná', 'email' => 'nekdo@example.invalid']);

        foreach (['nekdo', 'nekdo@', '@example.invalid', 'example'] as $search) {
            self::assertSame([], $this->answer('/players/find?search=' . urlencode($search)), $search);
        }
        self::assertSame([], $this->answer('/players/find?search=nekdo@example.invalid&nomail=1'));
    }

    #[Test]
    public function of_what_laserliga_finds_only_names_codes_and_whole_e_mails_are_answered(): void {
        $stub = LigaStub::start($this->createStub(Metrics::class));
        try {
            $byName = ['nickname' => 'Šárka', 'email' => 'a@example.invalid'] + LigaPayloadWorld::ligaAccount('1-SRCH3');
            // LaserLiga also searches e-mail addresses
            $byMail = ['nickname' => 'Petr', 'email' => 'sarka.n@example.invalid'] + LigaPayloadWorld::ligaAccount('1-SRCH4');
            $stub->players([$byName, $byMail]);

            $found = $this->answer('/players/public/find?search=sarka');
            self::assertSame(['1-SRCH3'], array_column($found, 'code'));
            self::assertSame(self::FIELDS, array_keys($found[0]));
            self::assertSame(['1-SRCH4'], array_column($this->answer('/players/public/find?search=sarka.n@example.invalid'), 'code'));
        } finally {
            $stub->stop();
        }
    }

    /** @return array<mixed> */
    private function answer(string $path): array {
        $response = InProcessClient::send('GET', $path);
        $response->getBody()->rewind();
        $body = $response->getBody()->getContents();
        self::assertSame(200, $response->getStatusCode(), $path . ': ' . $body);

        return (array) json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    }
}
