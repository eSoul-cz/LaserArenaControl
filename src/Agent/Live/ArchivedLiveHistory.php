<?php

declare(strict_types=1);

namespace App\Agent\Live;

use App\Agent\Timeline\FeedGap;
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
        return self::events($this->rows($systemId, $run, $gameSeq, $beforeSeq));
    }

    public function ofOtherRuns(int $systemId, string $run, string $file, DateTimeImmutable $start): array {
        $named = DB::query(
            'SELECT [run], [game_seq], [game_start] FROM %n WHERE [system_id] = %i AND [game_file] = %s AND [run] <> %s ORDER BY [received_at], [seq]',
            LiveEventArchive::TABLE,
            $systemId,
            LiveEventArchive::fileName($file),
            mb_substr($run, 0, 64),
        )->fetchAll();

        // The games of other runs that are this one: by any event that says when they started. Without it a game cannot
        // be told from an older one of the same file.
        $games = [];
        foreach ($named as $row) {
            $began = LiveGameView::parse($row->game_start === null ? null : (string) $row->game_start, $start->getTimezone());
            if (
                $began !== null
                && abs($began->getTimestamp() - $start->getTimestamp()) <= LiveEventIntake::SAME_GAME_START_SECONDS
            ) {
                $games[$row->run . '/' . $row->game_seq] = [(string) $row->run, (int) $row->game_seq];
            }
        }

        // The whole of each: a run that found the file late kept its first events without it.
        $events = [];
        foreach ($games as [$other, $gameSeq]) {
            array_push($events, ...self::events($this->rows($systemId, $other, $gameSeq, PHP_INT_MAX), $file));
        }
        return $events;
    }

    /**
     * @return array<Row>
     */
    private function rows(int $systemId, string $run, int $gameSeq, int $beforeSeq): array {
        return DB::query(
            'SELECT * FROM %n WHERE [system_id] = %i AND [run] = %s AND [game_seq] = %i AND [seq] < %i AND [event] <> %s ORDER BY [seq]',
            LiveEventArchive::TABLE,
            $systemId,
            mb_substr($run, 0, 64),
            $gameSeq,
            $beforeSeq,
            // A note of the intake, not an event of the feed
            FeedGap::EVENT,
        )->fetchAll();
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
