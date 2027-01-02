<?php

declare(strict_types=1);

namespace App\Modes;

use DateTimeImmutable;
use Lsr\Db\Connection;
use Lsr\LgDomain\Db\QueryRows;

/**
 * What LAC knows about a console's styles: the ones it wrote (`console_release_styles`) and the styles as read before a
 * change (`console_style_backups`).
 */
final readonly class ConsoleStyleStore
{
    public function __construct(private Connection $db) {
    }

    public function keepBackup(int $systemId, ConsoleExport $export): void {
        $this->db->insert('console_style_backups', [
            'id_system' => $systemId,
            'taken_at'  => new DateTimeImmutable(),
            'export'    => $export->json,
        ]);
    }

    public function latestBackup(int $systemId): ?ConsoleExport {
        $rows = QueryRows::fetch(
            $this->db,
            'SELECT [export] FROM [console_style_backups] WHERE [id_system] = %i ORDER BY [taken_at] DESC, [id] DESC LIMIT 1',
            $systemId,
        );

        return isset($rows[0]) ? ConsoleExport::fromJson($rows[0]->string('export')) : null;
    }

    /**
     * The styles LAC wrote to the console, by lower-case title (the console tells titles apart without case).
     *
     * @return array<string, array{title: string, code: string, preset: ?string, hash: string}>
     */
    public function written(int $systemId): array {
        $records = [];
        foreach (QueryRows::fetch($this->db, 'SELECT [title], [code], [preset], [hash] FROM [console_release_styles] WHERE [id_system] = %i ORDER BY [title]', $systemId) as $row) {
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
                $this->db->query('DELETE FROM [console_release_styles] WHERE [id_system] = %i AND [title] IN %in', $systemId, $removed);
            }
            foreach ($styles as $style) {
                $values = [
                    'id_system' => $systemId,
                    'title'     => $style['title'],
                    'code'      => $style['code'],
                    'preset'    => $style['preset'],
                    'hash'      => $style['hash'],
                    'synced_at' => $now,
                ];
                $this->db->query('INSERT INTO [console_release_styles] %v ON DUPLICATE KEY UPDATE %a', $values, $values);
            }

            return true;
        });
    }
}
