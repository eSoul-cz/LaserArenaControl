<?php

declare(strict_types=1);

namespace App\Groups\Infrastructure;

use Dibi\Row;
use Lsr\Db\Connection;

/**
 * What LaserLiga was sent of each group (`session_group_sync`). A group is behind while its revision is not the sent
 * one; without a row the sent one is 0, so a group that was only taken over is not.
 */
final readonly class GroupSyncRepository
{
    public function __construct(private Connection $db) {
    }

    /** Every group there is counts as sent as it is: only what changes from now on goes out */
    public function markAllSent(): void {
        $this->db->query(
            'INSERT IGNORE INTO [session_group_sync] ([group_id], [sent_revision])
             SELECT [group_id], [revision] FROM [session_group_state]',
        );
    }

    /**
     * The groups to send, those refused before last.
     *
     * @return list<array{int,int,string|null}> Group, its revision and the hash of what LaserLiga has
     */
    public function changed(int $now, int $limit): array {
        return array_map(
            static fn (Row $row): array => [
                (int) $row->group_id,
                (int) $row->revision,
                $row->sent_hash === null ? null : (string) $row->sent_hash,
            ],
            $this->db->query(
                'SELECT [t.group_id], [t.revision], [s.sent_hash]
                 FROM [session_group_state] [t] LEFT JOIN [session_group_sync] [s] ON [s.group_id] = [t.group_id]
                 WHERE [t.revision] <> COALESCE([s.sent_revision], 0) AND COALESCE([s.retry_at], 0) <= %i
                 ORDER BY [s.retry_at], [t.group_id] LIMIT %i',
                $now,
                $limit,
            )->fetchAll(),
        );
    }

    /**
     * Forget the deleted groups LaserLiga never got.
     *
     * @return list<int> The deleted groups it has to be told of
     */
    public function removed(int $now, int $limit): array {
        $this->db->query(
            'DELETE FROM [session_group_sync]
             WHERE [sent_hash] IS NULL AND [group_id] NOT IN (SELECT [group_id] FROM [session_group_state])',
        );

        return array_map(
            static fn (Row $row): int => (int) $row->group_id,
            $this->db->query(
                'SELECT [group_id] FROM [session_group_sync]
                 WHERE [group_id] NOT IN (SELECT [group_id] FROM [session_group_state]) AND COALESCE([retry_at], 0) <= %i
                 ORDER BY [retry_at], [group_id] LIMIT %i',
                $now,
                $limit,
            )->fetchAll(),
        );
    }

    /** Before a message of the group leaves: until it is answered, what LaserLiga has of the group is not known */
    public function sending(int $groupId): void {
        $this->save($groupId, ['sent_hash' => '']);
    }

    public function sent(int $groupId, int $revision, string $hash, ?string $url): void {
        $this->save($groupId, ['sent_revision' => $revision, 'sent_hash' => $hash, 'url' => $url, 'retry_at' => null]);
    }

    /** There is nothing to send of this revision */
    public function seen(int $groupId, int $revision): void {
        $this->save($groupId, ['sent_revision' => $revision, 'retry_at' => null]);
    }

    public function postpone(int $groupId, int $until): void {
        $this->save($groupId, ['retry_at' => $until]);
    }

    public function forget(int $groupId): void {
        $this->db->query('DELETE FROM [session_group_sync] WHERE [group_id] = %i', $groupId);
    }

    /**
     * The daily clean-up archived the group and gave it this revision: that alone does not send a group LaserLiga never
     * got, or an arena's whole history would follow the first clean-up.
     */
    public function archivedByItself(int $groupId, int $revision): void {
        // Its first revision: a group taken over and never changed
        if ($revision === 1) {
            $this->db->query('INSERT IGNORE INTO [session_group_sync] %v', ['group_id' => $groupId, 'sent_revision' => 1]);
            return;
        }
        $this->db->query(
            'UPDATE [session_group_sync] SET [sent_revision] = %i
             WHERE [group_id] = %i AND [sent_hash] IS NULL AND [sent_revision] = %i',
            $revision,
            $groupId,
            $revision - 1,
        );
    }

    /** @return string|null The address of the group's page on LaserLiga, as LaserLiga answered it */
    public function url(int $groupId): ?string {
        $url = $this->db->query('SELECT [url] FROM [session_group_sync] WHERE [group_id] = %i', $groupId)->fetchSingle();

        return is_string($url) && $url !== '' ? $url : null;
    }

    /** @param array<string,int|string|null> $values */
    private function save(int $groupId, array $values): void {
        $this->db->query(
            'INSERT INTO [session_group_sync] %v ON DUPLICATE KEY UPDATE %a',
            ['group_id' => $groupId] + $values,
            $values,
        );
    }
}
