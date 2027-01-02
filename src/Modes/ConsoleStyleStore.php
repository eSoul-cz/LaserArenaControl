<?php

declare(strict_types=1);

namespace App\Modes;

use DateTimeImmutable;
use InvalidArgumentException;
use Lsr\Db\Connection;
use Lsr\LgDomain\Db\QueryRows;
use RuntimeException;

/**
 * What LAC knows about a console's styles: what it wrote or sent to be written (`console_release_styles`) and the
 * console's styles as read before a write (`console_style_backups`). A record alone proves nothing: a style is LAC's only
 * while a reading of the console holds the values of its record ({@see self::held()}).
 */
final readonly class ConsoleStyleStore
{
    public function __construct(private Connection $db) {
    }

    /**
     * Keeps a reading of a console; one equal to the last kept one is not kept twice.
     *
     * @return int The kept reading
     *
     * @throws InvalidArgumentException When the export is not an EVO-6 console's
     * @throws RuntimeException         When the kept reading does not read back as it was read
     */
    public function keepBackup(int $systemId, ConsoleExport $export): int {
        if ($export->system !== 'evo6') {
            throw new InvalidArgumentException('This is not an export of an EVO-6 console, but of ' . $export->system . '.');
        }
        $latest = $this->latest($systemId);
        if ($latest !== null && $latest['export']->differingStyles($export) === []) {
            // The console is as it was read then: whatever a write decided from that reading meant to replace is still there
            $this->db->query('UPDATE [console_style_backups] SET [replaced] = NULL WHERE [id] = %i', $latest['id']);

            return $latest['id'];
        }
        $this->db->insert('console_style_backups', [
            'id_system' => $systemId,
            'taken_at'  => new DateTimeImmutable(),
            'export'    => $export->json,
        ]);
        $id = $this->db->getInsertId();
        $kept = $this->latest($systemId);
        if ($kept === null || $kept['id'] !== $id || $kept['export']->differingStyles($export) !== []) {
            throw new RuntimeException('The console\'s styles were not kept as they were read; nothing is written.');
        }

        return $id;
    }

    public function latestBackup(int $systemId): ?ConsoleExport {
        return $this->latest($systemId)['export'] ?? null;
    }

    /**
     * The last kept reading of a console; `replaced` are the titles a write decided from it deletes or writes over.
     *
     * @return array{id: int, export: ConsoleExport, takenAt: string, replaced: list<string>}|null
     */
    public function latest(int $systemId): ?array {
        $rows = QueryRows::fetch(
            $this->db,
            'SELECT [id], [export], DATE_FORMAT([taken_at], %s) AS [taken], [replaced] FROM [console_style_backups] WHERE [id_system] = %i ORDER BY [taken_at] DESC, [id] DESC LIMIT 1',
            '%Y-%m-%d %H:%i:%s',
            $systemId,
        );
        if ( ! isset($rows[0])) {
            return null;
        }
        /** @var list<string> $replaced */
        $replaced = json_decode($rows[0]->stringOrNull('replaced') ?? '[]', true, 512, JSON_THROW_ON_ERROR);

        return [
            'id'       => $rows[0]->int('id'),
            'export'   => ConsoleExport::fromJson($rows[0]->string('export')),
            'takenAt'  => $rows[0]->string('taken'),
            'replaced' => $replaced,
        ];
    }

    /**
     * The styles of a reading that are LAC's: the reading holds the values LAC last wrote, or the ones it last sent (a
     * write whose answer never came). By lower-case title, titled as the console has them.
     *
     * @return array<string, array{title: string, code: string, preset: ?string, settings: array<string, string>}>
     */
    public function held(int $systemId, ConsoleExport $reading): array {
        $held = [];
        foreach ($this->records($systemId) as $key => $record) {
            $title = $reading->titleOf($record['title']);
            if ($title === null) {
                continue;
            }
            foreach ([$record['pending'], $record['settings']] as $settings) {
                if ($settings !== null && $reading->holds($title, $settings)) {
                    $held[$key] = ['title' => $title, 'code' => $record['code'], 'preset' => $record['preset'], 'settings' => $settings];
                    break;
                }
            }
        }

        return $held;
    }

    /**
     * The styles LAC wrote to the console, as far as the console confirmed it, by lower-case title. What the console holds
     * now may differ: only {@see self::held()} of a fresh reading says what LAC may touch.
     *
     * @return array<string, array{title: string, code: string, preset: ?string}>
     */
    public function written(int $systemId): array {
        return array_map(
            static fn (array $record): array => ['title' => $record['title'], 'code' => $record['code'], 'preset' => $record['preset']],
            array_filter($this->records($systemId), static fn (array $record): bool => $record['settings'] !== null),
        );
    }

    /** Whether LAC wrote a style of this title to one of its consoles */
    public function wrote(string $title): bool {
        return QueryRows::fetch($this->db, 'SELECT 1 AS [found] FROM [console_release_styles] WHERE [title] = %s AND [settings] IS NOT NULL LIMIT 1', $title) !== [];
    }

    /**
     * The styles of the last reading of a console that are somebody's own and that no write since replaced, by lower-case
     * title.
     *
     * @return array<string, string> Titles as the console has them
     */
    public function foreignTitles(int $systemId): array {
        $backup = $this->latest($systemId);
        if ($backup === null) {
            return [];
        }
        $gone = $this->held($systemId, $backup['export']);
        foreach ($backup['replaced'] as $title) {
            $gone[mb_strtolower($title)] = true;
        }
        $foreign = [];
        foreach (array_keys($backup['export']->styles) as $title) {
            $title = (string) $title;
            if ( ! isset($gone[mb_strtolower($title)])) {
                $foreign[mb_strtolower($title)] = $title;
            }
        }

        return $foreign;
    }

    /**
     * {@see self::foreignTitles()} of every console that was read.
     *
     * @return array<string, string>
     */
    public function foreignTitlesAnywhere(): array {
        $foreign = [];
        foreach (QueryRows::fetch($this->db, 'SELECT DISTINCT [id_system] FROM [console_style_backups]') as $row) {
            $foreign += $this->foreignTitles($row->int('id_system'));
        }

        return $foreign;
    }

    /**
     * Before a write is sent: what it sends is recorded beside what the reading showed as LAC's, so that LAC knows its
     * styles whether the write arrives or not. Records of anything else are dropped: those styles are not LAC's.
     */
    public function intend(int $systemId, StylePlan $plan): void {
        $now = new DateTimeImmutable();
        $rows = [];
        $row = static function (string $title, string $code, ?string $preset, ?array $settings, ?array $pending) use ($systemId, $now, &$rows): void {
            $rows[mb_strtolower($title)] = [
                'id_system' => $systemId,
                'title'     => $title,
                'code'      => $code,
                'preset'    => $preset,
                'settings'  => $settings === null ? null : json_encode($settings, JSON_THROW_ON_ERROR),
                'pending'   => $pending === null ? null : json_encode($pending, JSON_THROW_ON_ERROR),
                'synced_at' => $now,
            ];
        };
        // A style the write leaves as it is stays LAC's; one it deletes has nothing pending
        $removed = array_fill_keys(array_map(mb_strtolower(...), $plan->remove), true);
        foreach ($plan->held as $key => $own) {
            $row($own['title'], $own['code'], $own['preset'], $own['settings'], isset($removed[$key]) ? null : $own['settings']);
        }
        $replaced = $plan->remove;
        foreach ($plan->styles as $style) {
            $held = $plan->held[mb_strtolower($style['title'])] ?? null;
            $row($style['title'], $style['code'], $style['preset'], $held['settings'] ?? null, $style['settings']);
            $replaced[] = $style['title'];
        }
        $this->db->transaction(function () use ($systemId, $plan, $rows, $replaced): bool {
            $this->forget($systemId);
            foreach ($rows as $values) {
                $this->db->insert('console_release_styles', $values);
            }
            $this->db->query('UPDATE [console_style_backups] SET [replaced] = %s WHERE [id] = %i', json_encode($replaced, JSON_THROW_ON_ERROR), $plan->reading);

            return true;
        });
    }

    /** The console confirmed the write last passed to {@see self::intend()}; without one nothing happens */
    public function confirm(int $systemId): void {
        if (QueryRows::fetch($this->db, 'SELECT 1 AS [found] FROM [console_release_styles] WHERE [id_system] = %i AND [pending] IS NOT NULL LIMIT 1', $systemId) === []) {
            return;
        }
        $this->db->transaction(function () use ($systemId): bool {
            $this->db->query('DELETE FROM [console_release_styles] WHERE [id_system] = %i AND [pending] IS NULL', $systemId);
            $this->db->query('UPDATE [console_release_styles] SET [settings] = [pending], [pending] = NULL, [synced_at] = %dt WHERE [id_system] = %i', new DateTimeImmutable(), $systemId);

            return true;
        });
    }

    /** LAC no longer counts any style of the console as its own (the way back to the arena's own styles) */
    public function forget(int $systemId): void {
        $this->db->query('DELETE FROM [console_release_styles] WHERE [id_system] = %i', $systemId);
    }

    /**
     * @return array<string, array{title: string, code: string, preset: ?string, settings: ?array<string, string>, pending: ?array<string, string>}>
     */
    private function records(int $systemId): array {
        $records = [];
        foreach (QueryRows::fetch($this->db, 'SELECT [title], [code], [preset], [settings], [pending] FROM [console_release_styles] WHERE [id_system] = %i ORDER BY [title]', $systemId) as $row) {
            $title = $row->string('title');
            $records[mb_strtolower($title)] = [
                'title'    => $title,
                'code'     => $row->string('code'),
                'preset'   => $row->stringOrNull('preset'),
                'settings' => self::settings($row->stringOrNull('settings')),
                'pending'  => self::settings($row->stringOrNull('pending')),
            ];
        }

        return $records;
    }

    /**
     * @return array<string, string>|null
     */
    private static function settings(?string $json): ?array {
        if ($json === null) {
            return null;
        }
        /** @var array<string, string> $settings */
        $settings = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        return $settings;
    }
}
