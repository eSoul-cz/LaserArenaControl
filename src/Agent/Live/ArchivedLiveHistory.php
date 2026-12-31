<?php

declare(strict_types=1);

namespace App\Agent\Live;

use App\Agent\Timeline\LiveEventArchive;
use DateTimeImmutable;
use Dibi\Row;
use Lsr\Db\DB;
use Throwable;

/**
 * The kept events of running games as the {@see LiveEventArchive} stores them for the timelines.
 */
final readonly class ArchivedLiveHistory implements LiveHistory
{
    public function ofGame(int $systemId, string $run, int $gameSeq, int $beforeSeq): array {
        return self::events(
            DB::query(
                'SELECT * FROM %n WHERE [system_id] = %i AND [run] = %s AND [game_seq] = %i AND [seq] < %i ORDER BY [seq]',
                LiveEventArchive::TABLE,
                $systemId,
                mb_substr($run, 0, 64),
                $gameSeq,
                $beforeSeq,
            )->fetchAll(),
        );
    }

    public function ofOtherRuns(int $systemId, string $run, string $file, DateTimeImmutable $start): array {
        $rows = DB::query(
            'SELECT * FROM %n WHERE [system_id] = %i AND [game_file] = %s AND [run] <> %s ORDER BY [received_at], [seq]',
            LiveEventArchive::TABLE,
            $systemId,
            LiveEventArchive::fileName($file),
            mb_substr($run, 0, 64),
        )->fetchAll();

        return array_values(array_filter(
            self::events($rows, $file),
            static function (LiveEvent $event) use ($start): bool {
                // Without its start an event cannot be told from one of an older game of the same file.
                $began = LiveGameView::parse($event->gameStart, $start->getTimezone());
                return $began !== null
                    && abs($began->getTimestamp() - $start->getTimestamp()) <= LiveEventIntake::SAME_GAME_START_SECONDS;
            },
        ));
    }

    /**
     * @param array<Row> $rows
     * @return list<LiveEvent>
     */
    private static function events(array $rows, ?string $file = null): array {
        $events = [];
        foreach ($rows as $row) {
            try {
                $data = json_decode((string) $row->data, true, LiveEvent::JSON_DEPTH, JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                continue;
            }
            /** @var array<string, mixed> $data */
            $data = is_array($data) ? $data : [];
            $events[] = new LiveEvent(
                (int) $row->seq,
                (string) $row->event,
                $data,
                $row->at === null ? null : (string) $row->at,
                (int) $row->game_seq,
                // The table keeps the file's name without its extension.
                $file,
                $row->game_start === null ? null : (string) $row->game_start,
            );
        }
        return $events;
    }
}
