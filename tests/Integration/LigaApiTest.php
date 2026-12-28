<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\GameModels\Vest;
use App\Models\System;
use App\Services\LaserLiga\LigaApi;
use DateTimeImmutable;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Lsr\Db\DB;
use Lsr\LaserLiga\Enums\VestStatus;
use Lsr\Orm\ModelRepository;
use PHPUnit\Framework\TestCase;
use Spiral\RoadRunner\Metrics\Metrics;
use Symfony\Component\Serializer\Serializer;
use Tests\Mocks\ClientMock;
use Tests\Mocks\GuzzleFactoryMock;

/**
 * Needs an installed database (`composer test:db`). The installation seeds no vests: the test creates the three the
 * mocked LaserLiga knows, inside a transaction that is rolled back.
 */
class LigaApiTest extends TestCase
{
    /**
     * The keys of LaserLiga's answer are vests. A list (LaserLiga before it named them) holds only positions, and an
     * account taken by its position lands on somebody else's vest.
     */
    public function test_game_users_are_taken_only_by_a_vest_the_answer_names(): void {
        $user = static fn (string $code): array => ['id' => 1, 'nickname' => 'Player', 'code' => $code, 'email' => 'player@example.com'];
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(200, [], json_encode([$user('1-AAAAA'), $user('1-BBBBB')], JSON_THROW_ON_ERROR)),
            new Response(200, [], json_encode([3 => $user('1-AAAAA'), 7 => $user('1-BBBBB')], JSON_THROW_ON_ERROR)),
        ]))]);
        $serializer = App::getService('symfony.serializer');
        self::assertInstanceOf(Serializer::class, $serializer);
        $api = new LigaApi('', '', $this->createStub(Metrics::class), $serializer, new GuzzleFactoryMock($client));

        self::assertSame([], $api->getGameUsers('game'));
        self::assertSame(
            [3 => '1-AAAAA', 7 => '1-BBBBB'],
            array_map(static fn ($data) => $data->code, $api->getGameUsers('game')),
        );
    }

    public function test_sync_vest(): void {
        $metrics = $this->createStub(Metrics::class);
        /** @var Serializer $serializer */
        $serializer = App::getService('symfony.serializer');
        $client = new ClientMock();
        $guzzleFactory = new GuzzleFactoryMock($client);
        $connection = DB::getConnection();
        $api = new LigaApi('', '', $metrics, $serializer, $guzzleFactory);

        $connection->begin();
        try {
            DB::delete(Vest::TABLE, ['1=1']);
            $system = System::get(1);
            foreach ([1 => VestStatus::BROKEN, 2 => VestStatus::OK, 3 => VestStatus::OK] as $number => $status) {
                $vest = new Vest();
                $vest->vestNum = (string) $number;
                $vest->system = $system;
                $vest->status = $status;
                $vest->info = 'abcd';
                // Older than what LaserLiga sends, so LaserLiga's state wins
                $vest->updatedAt = new DateTimeImmutable('2024-01-01');
                self::assertTrue($vest->save());
            }

            $api->syncVests();

            // Read again what was saved
            ModelRepository::clearInstances();
            $vests = [];
            foreach (Vest::getForSystem('evo5') as $vest) {
                $vests[$vest->vestNum] = $vest;
            }
        } finally {
            $connection->rollback();
            ModelRepository::clearInstances();
        }

        $this->assertCount(2, $client->history);
        $this->assertEquals('GET', $client->history[0]['method']);
        $this->assertEquals('/api/vests', $client->history[0]['uri']);

        $this->assertEquals('POST', $client->history[1]['method']);
        $this->assertEquals('/api/vests', $client->history[1]['uri']);

        // Check if vests were updated
        $this->assertEquals(VestStatus::OK, $vests['1']->status);
        $this->assertEquals(null, $vests['1']->info);
        $this->assertEquals(VestStatus::PLAYABLE, $vests['2']->status);
        $this->assertEquals('test', $vests['2']->info);
        $this->assertEquals(VestStatus::BROKEN, $vests['3']->status);
        $this->assertEquals('error', $vests['3']->info);
    }
}
