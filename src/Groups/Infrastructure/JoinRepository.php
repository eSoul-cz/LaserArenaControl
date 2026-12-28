<?php

declare(strict_types=1);

namespace App\Groups\Infrastructure;

use DateTimeImmutable;
use Dibi\Row;
use Lsr\Db\Connection;

/**
 * The open codes of joining by phone (`session_join_links`) and what was made of each entry a phone sent
 * (`session_join_entries`). Without a foreign key on the group: a deleted group's link has still to be ended at LaserLiga.
 */
final readonly class JoinRepository
{
    public function __construct(private Connection $db) {
    }

    public function link(int $groupId): ?Row {
        $row = $this->db->query('SELECT * FROM [session_join_links] WHERE [group_id] = %i', $groupId)->fetch();

        return $row instanceof Row ? $row : null;
    }

    /** @return list<Row> */
    public function links(): array {
        return $this->db->query('SELECT * FROM [session_join_links] ORDER BY [group_id]')->fetchAll();
    }

    public function insertLink(int $groupId, string $url): void {
        $this->db->query(
            'INSERT IGNORE INTO [session_join_links] %v',
            ['group_id' => $groupId, 'url' => $url, 'ok_at' => new DateTimeImmutable()],
        );
    }

    /** The last exchange with LaserLiga went through */
    public function reached(int $groupId, int $cursor): void {
        $this->db->query(
            'UPDATE [session_join_links] SET %a WHERE [group_id] = %i',
            ['cursor' => $cursor, 'ok_at' => new DateTimeImmutable(), 'failed' => 0],
            $groupId,
        );
    }

    /** LaserLiga cannot be reached: no code works */
    public function unreachable(): void {
        $this->db->query('UPDATE [session_join_links] SET [failed] = 1');
    }

    public function deleteLink(int $groupId): void {
        $this->db->query('DELETE FROM [session_join_links] WHERE [group_id] = %i', $groupId);
    }

    /** @return array<int,Row> By LaserLiga's id of the entry */
    public function entries(int $groupId): array {
        $entries = [];
        foreach ($this->db->query('SELECT * FROM [session_join_entries] WHERE [group_id] = %i ORDER BY [entry_id]', $groupId)->fetchAll() as $row) {
            $entries[(int) $row->entry_id] = $row;
        }

        return $entries;
    }

    /** @param array<string,mixed> $values */
    public function insertEntry(int $groupId, int $entryId, array $values): void {
        $this->db->query('INSERT INTO [session_join_entries] %v', ['group_id' => $groupId, 'entry_id' => $entryId] + $values);
    }

    /** @param array<string,mixed> $values */
    public function updateEntry(int $groupId, int $entryId, array $values): void {
        $this->db->query(
            'UPDATE [session_join_entries] SET %a WHERE [group_id] = %i AND [entry_id] = %i',
            $values,
            $groupId,
            $entryId,
        );
    }

    /** LaserLiga was told: from now on a difference is the operator's */
    public function agreed(int $groupId, int $entryId, string $state): void {
        $this->db->query(
            'UPDATE [session_join_entries] SET [agreed] = %s, [report] = 0 WHERE [group_id] = %i AND [entry_id] = %i',
            $state,
            $groupId,
            $entryId,
        );
    }

    public function deleteEntry(int $groupId, int $entryId): void {
        $this->db->query('DELETE FROM [session_join_entries] WHERE [group_id] = %i AND [entry_id] = %i', $groupId, $entryId);
    }
}
