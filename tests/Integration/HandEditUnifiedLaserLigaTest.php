<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Game\Application\Cutover\CutoverState;
use App\Game\Application\GameWriteBusy;
use App\Game\Application\GameWriteLock;
use App\Game\Application\Query\GameReader;
use App\Game\Infrastructure\DibiLigaState;
use DateTimeImmutable;
use Generator;
use Lsr\Caching\Cache;
use Lsr\Db\Connection;
use Lsr\Db\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\HandEdits\EditsStoredGames;

/**
 * {@see HandEditLaserLigaTest} with the switch to the unified game tables on: every change queues the game in the
 * outbox in its own transaction, the recalculation of skill too.
 */
final class HandEditUnifiedLaserLigaTest extends TestCase
{
    use EditsStoredGames;

    /** @return Generator<string, array{string}> */
    public static function changes(): Generator {
        yield 'change to solo' => ['solo'];
        yield 'change between team modes' => ['mode'];
        yield 'recalculation of scores' => ['recalcScores'];
        yield 'recalculation of skill' => ['recalcSkill'];
        yield 'change of the group' => ['group'];
    }

    #[Test]
    #[DataProvider('changes')]
    public function a_change_queues_the_game_for_liga_at_once(string $change): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $group = $this->newGroup('Hand edit group');
        $this->switchOutboxOn();

        [$action, $body] = match ($change) {
            'solo' => ['changeMode', ['mode' => self::DEATHMATCH]],
            'mode' => ['changeMode', ['mode' => self::TMA]],
            'group' => ['group', ['groupId' => $group]],
            default => [$change, null],
        };
        self::assertSame(200, $this->post('game', $action, $body)[0]);

        self::assertSame(['<game>'], $this->outbox());
        self::assertFalse($this->state('game')['sync']);
        self::assertSame([], $this->runQueuedTasks());
    }

    #[Test]
    public function a_refused_change_queues_nothing(): void {
        $this->arrange(['game' => self::SOLO_EVO5]);
        $this->switchOutboxOn();

        self::assertSame(400, $this->post('game', 'changeMode', ['mode' => self::TEAM_DEATHMATCH])[0]);

        self::assertSame([], $this->outbox());
        self::assertTrue($this->state('game')['sync']);
    }

    #[Test]
    public function a_send_that_was_on_its_way_does_not_mark_a_changed_game_as_sent(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $reader = App::getServiceByType(GameReader::class);
        $liga = App::getServiceByType(DibiLigaState::class);
        self::assertNotNull($reader);
        self::assertNotNull($liga);
        DB::update('games', ['synced_at' => null], ['[id] = %i', $this->row('game')->id]);
        // What a send in progress holds
        $sending = $reader->byCode($this->world()->code('game'));
        self::assertNotNull($sending);

        self::assertSame(200, $this->post('game', 'group', ['groupId' => $this->newGroup('Hand edit group')])[0]);
        $liga->markSynced([$sending->game], new DateTimeImmutable());

        self::assertFalse($this->state('game')['sync']);
        // The game as it is now is marked
        $now = $reader->byCode($this->world()->code('game'));
        self::assertNotNull($now);
        $liga->markSynced([$now->game], new DateTimeImmutable());
        self::assertTrue($this->state('game')['sync']);
    }

    /**
     * An account LaserLiga gives a player is never written under another write of games, which would put the old one back.
     */
    #[Test]
    #[Group('db-engine')]
    public function an_account_from_liga_is_stored_between_two_changes_of_the_game_only(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $db = App::getServiceByType(Connection::class);
        $cache = App::getServiceByType(Cache::class);
        $reader = App::getServiceByType(GameReader::class);
        self::assertInstanceOf(Connection::class, $db);
        self::assertNotNull($cache);
        self::assertNotNull($reader);
        $cutover = App::getServiceByType(CutoverState::class);
        self::assertNotNull($cutover);
        $stored = $reader->byCode($this->world()->code('game'));
        self::assertNotNull($stored);
        $player = $stored->game->players()[0];
        $other = $this->writeWhileHoldingTheGames('DO SLEEP(2)');

        $refused = false;
        try {
            new DibiLigaState($db, $cache, new GameWriteLock($db, $cutover, 1))->setAccount($stored->game, (int) $player->id, 1);
        } catch (GameWriteBusy) {
            $refused = true;
        }

        $this->finish($other);

        // The same write once nothing holds the games
        self::assertNull($this->accountOf((int) $player->id));
        new DibiLigaState($db, $cache, new GameWriteLock($db, $cutover, 1))->setAccount($stored->game, (int) $player->id, 1);
        self::assertSame(1, $this->accountOf((int) $player->id));
        self::assertTrue($refused, 'The account was written while another write held the games');
    }

    private function accountOf(int $player): ?int {
        $user = DB::select('game_players', '[user_id]')->where('[id] = %i', $player)->fetchSingle(false);

        return $user === null ? null : (int) $user;
    }
}
