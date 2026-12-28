<?php

declare(strict_types=1);

namespace App\Groups\Infrastructure;

use DateTimeImmutable;
use Dibi\Row;
use Lsr\Db\Connection;

/** The table `session_tablets` */
final readonly class TabletRepository
{
    private const string TABLETS = 'SELECT [t.id], [t.name], [t.group_id], [t.token], [t.seen_at], [g.name] AS [group_name],
            [g.active] AS [group_active], [s.revision]
        FROM [session_tablets] [t]
        LEFT JOIN [game_groups] [g] ON [g.id_group] = [t.group_id]
        LEFT JOIN [session_group_state] [s] ON [s.group_id] = [t.group_id]';

    public function __construct(private Connection $db) {
    }

    public function find(int $id): ?TabletRow {
        return $this->one(' WHERE [t.id] = %i', $id);
    }

    public function bySecret(string $hash): ?TabletRow {
        return $this->one(' WHERE [t.secret_hash] = %s', $hash);
    }

    public function byToken(string $token): ?TabletRow {
        return $this->one(' WHERE [t.token] = %s', $token);
    }

    /** @return list<TabletRow> */
    public function all(): array {
        $rows = $this->db->query(self::TABLETS . ' ORDER BY [t.name], [t.id]')->fetchAll();

        return array_map(self::tablet(...), $rows);
    }

    public function insert(string $name, string $secretHash): int {
        $now = new DateTimeImmutable();
        $this->db->query('INSERT INTO [session_tablets] %v', ['name' => $name, 'secret_hash' => $secretHash, 'seen_at' => $now, 'created_at' => $now]);

        return $this->db->getInsertId();
    }

    /** @param array<string,mixed> $values */
    public function update(int $id, array $values): void {
        $this->db->query('UPDATE [session_tablets] SET %a WHERE [id] = %i', $values, $id);
    }

    public function delete(int $id): void {
        $this->db->query('DELETE FROM [session_tablets] WHERE [id] = %i', $id);
    }

    /** @return list<int> The tablets that showed the group */
    public function takeBack(int $groupId): array {
        $ids = array_map(
            static fn (Row $row): int => (int) $row->id,
            $this->db->query('SELECT [id] FROM [session_tablets] WHERE [group_id] = %i', $groupId)->fetchAll(),
        );
        if ($ids !== []) {
            $this->db->query('UPDATE [session_tablets] SET [group_id] = NULL, [token] = NULL WHERE [group_id] = %i', $groupId);
        }

        return $ids;
    }

    private function one(string $where, int|string $value): ?TabletRow {
        $row = $this->db->query(self::TABLETS . $where, $value)->fetch();

        return $row instanceof Row ? self::tablet($row) : null;
    }

    private static function tablet(Row $row): TabletRow {
        return new TabletRow(
            (int) $row->id,
            (string) $row->name,
            $row->group_id === null ? null : (int) $row->group_id,
            $row->token === null ? null : (string) $row->token,
            $row->seen_at,
            $row->group_name === null ? null : (string) $row->group_name,
            (bool) $row->group_active,
            (int) ($row->revision ?? 0),
        );
    }
}
