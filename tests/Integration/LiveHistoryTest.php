<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Agent\Live\ArchivedLiveHistory;
use App\Agent\Live\LiveEvent;
use App\Agent\Live\LiveHistory;
use App\Agent\Timeline\LiveEventArchive;
use App\Core\App;
use DateTimeImmutable;
use Lsr\Db\DB;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The kept events of running games as the live state reads them back from the database.
 *
 * Needs the database installed (`bin/console install`); run with `composer test:integration`.
 */
final class LiveHistoryTest extends TestCase
{
    private const int SYSTEM_ID = 1;

    private LiveHistory $history;
    private LiveEventArchive $archive;

    protected function setUp(): void {
        $history = App::getServiceByType(LiveHistory::class);
        $archive = App::getServiceByType(LiveEventArchive::class);
        self::assertInstanceOf(ArchivedLiveHistory::class, $history);
        self::assertInstanceOf(LiveEventArchive::class, $archive);
        $this->history = $history;
        $this->archive = $archive;
        DB::delete(LiveEventArchive::TABLE, ['system_id = %i', self::SYSTEM_ID]);
    }

    protected function tearDown(): void {
        DB::delete(LiveEventArchive::TABLE, ['system_id = %i', self::SYSTEM_ID]);
    }

    private static function hit(int $seq, int $gameSeq, ?string $game, ?string $start): LiveEvent {
        return new LiveEvent($seq, 'hit', ['at' => '2026-12-22T19:02:00', 'shooter' => 1, 'target' => 3], '2026-12-22T18:02:00.000Z', $gameSeq, $game, $start);
    }

    #[Test]
    public function the_events_of_a_game_of_a_run_and_of_the_runs_before_it_are_read_back(): void {
        $now = new DateTimeImmutable('2026-12-22 19:02:00');
        $this->archive->keep(self::SYSTEM_ID, 'first', [
            4 => [self::hit(5, 4, '0259.game', '2026-12-22T19:00:00'), self::hit(6, 4, '0259.game', '2026-12-22T19:00:00')],
            // The same file number long before, as after a reinstall of the console.
            1 => [self::hit(1, 1, '0259.game', '2026-12-01T10:00:00')],
        ], $now);
        $this->archive->keep(self::SYSTEM_ID, 'second', [1 => [self::hit(2, 1, null, null), self::hit(3, 1, null, null)]], $now);
        // A run that found the file only after its first event: the whole of its game belongs to it.
        $this->archive->keep(self::SYSTEM_ID, 'third', [1 => [self::hit(7, 1, null, null), self::hit(8, 1, '0259.game', '2026-12-22T19:00:00')]], $now);

        $own = $this->history->ofGame(self::SYSTEM_ID, 'second', 1, 3);
        self::assertSame([2], array_column($own, 'seq'));
        self::assertSame(['at' => '2026-12-22T19:02:00', 'shooter' => 1, 'target' => 3], $own[0]->data);

        $earlier = $this->history->ofOtherRuns(self::SYSTEM_ID, 'second', '0259.game', new DateTimeImmutable('2026-12-22T19:00:02'));
        self::assertSame([5, 6, 7, 8], array_column($earlier, 'seq'));
        self::assertSame(['0259.game'], array_values(array_unique(array_column($earlier, 'game'))));
    }
}
