<?php

declare(strict_types=1);

namespace App\Modes;

use DateTimeImmutable;
use InvalidArgumentException;
use Lsr\Db\Connection;
use Lsr\LgDomain\Db\QueryRows;

/**
 * What LAC knows about a console's styles: the ones it wrote (`console_release_styles`) and the styles as read before a
 * change (`console_style_backups`). A style of the console that LAC did not write is somebody's own: it is never written
 * over, and only the first cleaning a person approved deletes it.
 */
final readonly class ConsoleStyleStore
{
    public function __construct(private Connection $db) {
    }

    /**
     * @throws InvalidArgumentException When the export is not an EVO-6 console's
     */
    public function keepBackup(int $systemId, ConsoleExport $export): void {
        if ($export->system !== 'evo6') {
            throw new InvalidArgumentException('This is not an export of an EVO-6 console, but of ' . $export->system . '.');
        }
        $this->db->insert('console_style_backups', [
            'id_system' => $systemId,
            'taken_at'  => new DateTimeImmutable(),
            'export'    => $export->json,
        ]);
    }

    public function latestBackup(int $systemId): ?ConsoleExport {
        return $this->latest($systemId)['export'] ?? null;
    }

    /**
     * The last kept reading of a console; `verified` once a second reading of the console matched it.
     *
     * @return array{id: int, export: ConsoleExport, takenAt: string, verified: bool}|null
     */
    public function latest(int $systemId): ?array {
        $rows = QueryRows::fetch(
            $this->db,
            'SELECT [id], [export], DATE_FORMAT([taken_at], %s) AS [taken], [verified_at] IS NOT NULL AS [verified] FROM [console_style_backups] WHERE [id_system] = %i ORDER BY [taken_at] DESC, [id] DESC LIMIT 1',
            '%Y-%m-%d %H:%i:%s',
            $systemId,
        );
        if ( ! isset($rows[0])) {
            return null;
        }

        return [
            'id'       => $rows[0]->int('id'),
            'export'   => ConsoleExport::fromJson($rows[0]->string('export')),
            'takenAt'  => $rows[0]->string('taken'),
            'verified' => $rows[0]->int('verified') === 1,
        ];
    }

    public function markVerified(int $backupId): void {
        $this->db->query('UPDATE [console_style_backups] SET [verified_at] = %dt WHERE [id] = %i', new DateTimeImmutable(), $backupId);
    }

    /**
     * The styles LAC wrote to the console and has not removed, by lower-case title (the console tells titles apart without
     * case).
     *
     * @return array<string, array{title: string, code: string, preset: ?string, hash: string}>
     */
    public function written(int $systemId): array {
        $records = [];
        foreach (QueryRows::fetch($this->db, 'SELECT [title], [code], [preset], [hash] FROM [console_release_styles] WHERE [id_system] = %i AND [removed_at] IS NULL ORDER BY [title]', $systemId) as $row) {
            $title = $row->string('title');
            $records[mb_strtolower($title)] = [
                'title'  => $title,
                'code'   => $row->string('code'),
                'preset' => $row->stringOrNull('preset'),
                'hash'   => $row->string('hash'),
            ];
        }

        return $records;
    }

    /** Whether LAC has a style of this title on one of its consoles */
    public function wrote(string $title): bool {
        return QueryRows::fetch($this->db, 'SELECT 1 AS [found] FROM [console_release_styles] WHERE [title] = %s AND [removed_at] IS NULL LIMIT 1', $title) !== [];
    }

    /**
     * The styles of the last reading of a console that LAC did not write (and did not remove since), by lower-case title.
     *
     * @return array<string, string> Titles as the console has them
     */
    public function foreignTitles(int $systemId): array {
        $backup = $this->latest($systemId);
        if ($backup === null) {
            return [];
        }
        $own = $this->written($systemId);
        foreach (QueryRows::fetch($this->db, 'SELECT [title] FROM [console_release_styles] WHERE [id_system] = %i AND [removed_at] >= %s', $systemId, $backup['takenAt']) as $row) {
            $own[mb_strtolower($row->string('title'))] = true;
        }
        $foreign = [];
        foreach (array_keys($backup['export']->styles) as $title) {
            $title = (string) $title;
            if ( ! isset($own[mb_strtolower($title)])) {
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
     * After a `sync`: the styles written and the ones removed, as one change.
     *
     * @param list<array{title: string, code: string, preset: ?string, hash: string}> $styles
     * @param list<string>                                                           $removed
     */
    public function record(int $systemId, array $styles, array $removed): void {
        $now = new DateTimeImmutable();
        $this->db->transaction(function () use ($systemId, $styles, $removed, $now): bool {
            if ($removed !== []) {
                $this->db->query('UPDATE [console_release_styles] SET [removed_at] = %dt WHERE [id_system] = %i AND [title] IN %in', $now, $systemId, $removed);
            }
            foreach ($styles as $style) {
                $values = [
                    'id_system'  => $systemId,
                    'title'      => $style['title'],
                    'code'       => $style['code'],
                    'preset'     => $style['preset'],
                    'hash'       => $style['hash'],
                    'synced_at'  => $now,
                    'removed_at' => null,
                ];
                $this->db->query('INSERT INTO [console_release_styles] %v ON DUPLICATE KEY UPDATE %a', $values, $values);
            }

            return true;
        });
    }
}
