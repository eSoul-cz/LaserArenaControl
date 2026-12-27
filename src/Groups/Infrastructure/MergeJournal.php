<?php

declare(strict_types=1);

namespace App\Groups\Infrastructure;

use App\Game\Infrastructure\DibiLoadSnapshots;
use App\Groups\Application\GroupChanges;
use DateTimeImmutable;
use DateTimeInterface;
use Lsr\Db\Connection;

/**
 * The last merge of two people of each group, for taking it back once: the rows it changed, as they were and as it left
 * them. Taking it back puts back only what the merge itself changed and nobody has changed since, and moves along what
 * arrived meanwhile: the results of a load the merge had repointed, their payments, prepared games of a team the merge
 * made. Every method writes, inside {@see GroupChanges::change()}.
 *
 * @phpstan-type Stored array<string,int|string|float|null>
 * @phpstan-type Change array{table:string,before:Stored|null,after:Stored|null}
 */
final readonly class MergeJournal
{
    /** The tables a merge writes and their primary keys; a row is put back before the rows that point to it */
    private const array KEYS = [
        'roster_members'      => ['id'],
        'session_people'      => ['member_id'],
        'session_distinct'    => ['member_id', 'other_id'],
        'session_payments'    => ['id'],
        'session_teams'       => ['id'],
        'session_team_people' => ['team_id', 'member_id'],
        'session_queue'       => ['id'],
        'session_loads'       => ['load_id'],
        'game_players'        => ['id'],
    ];

    public function __construct(private Connection $db) {
    }

    /**
     * What a merge of these two can change, read before it.
     *
     * @return array<string,array<string,Stored>> Rows by table and key
     */
    public function capture(int $groupId, int $from, int $into): array {
        $two = [$from, $into];
        $queries = [
            'roster_members'      => ['SELECT * FROM [roster_members] WHERE [id] IN %in', $two],
            'session_people'      => ['SELECT * FROM [session_people] WHERE [member_id] IN %in', $two],
            'session_distinct'    => ['SELECT * FROM [session_distinct] WHERE [member_id] IN %in OR [other_id] IN %in', $two, $two],
            'session_payments'    => ['SELECT * FROM [session_payments] WHERE [member_id] IN %in', $two],
            'session_teams'       => ['SELECT * FROM [session_teams] WHERE [group_id] = %i', $groupId],
            'session_team_people' => [
                'SELECT [p.*] FROM [session_team_people] [p] JOIN [session_teams] [t] ON [t.id] = [p.team_id] WHERE [t.group_id] = %i',
                $groupId,
            ],
            'session_queue'       => ['SELECT * FROM [session_queue] WHERE [group_id] = %i', $groupId],
            'session_loads'       => ['SELECT * FROM [session_loads]'],
            'game_players'        => ['SELECT [id], [roster_member_id] FROM [game_players] WHERE [roster_member_id] IN %in', $two],
        ];
        $rows = [];
        foreach ($queries as $table => $query) {
            $rows[$table] = [];
            foreach ($this->db->query(...$query)->fetchAll() as $row) {
                $values = array_map(
                    static fn (mixed $value) => $value instanceof DateTimeInterface ? $value->format('Y-m-d H:i:s') : $value,
                    $row->toArray(),
                );
                $key = implode('|', array_map(static fn (string $column) => (string) $values[$column], self::KEYS[$table]));
                $rows[$table][$key] = $values;
            }
        }

        return $rows;
    }

    /**
     * Keep what the merge just changed; it replaces the merge of the group kept before.
     *
     * @param array<string,array<string,Stored>> $before
     *
     * @return string What takes this merge back
     */
    public function record(int $groupId, int $from, int $into, array $before): string {
        $after = $this->capture($groupId, $from, $into);
        $changes = [];
        foreach (self::KEYS as $table => $key) {
            foreach ($before[$table] + $after[$table] as $id => $row) {
                $was = $before[$table][$id] ?? null;
                $is = $after[$table][$id] ?? null;
                if ($was !== $is) {
                    $changes[] = ['table' => $table, 'before' => $was, 'after' => $is];
                }
            }
        }
        $token = bin2hex(random_bytes(16));
        $values = [
            'token'      => $token,
            'changes'    => json_encode(['from' => $from, 'into' => $into, 'rows' => $changes], JSON_THROW_ON_ERROR),
            'created_at' => new DateTimeImmutable(),
        ];
        $this->db->query('INSERT INTO [session_merge_undo] %v ON DUPLICATE KEY UPDATE %a', ['group_id' => $groupId, ...$values], $values);

        return $token;
    }

    /**
     * Take the merge back and forget it.
     *
     * @return bool False when this is not the last merge of the group, or it was taken back already
     */
    public function revert(int $groupId, string $token): bool {
        $kept = $this->db->query('SELECT [token], [changes] FROM [session_merge_undo] WHERE [group_id] = %i', $groupId)->fetch();
        if ($kept === null || ! hash_equals((string) $kept->token, $token)) {
            return false;
        }
        /** @var array{from:int,into:int,rows:list<Change>} $merge */
        $merge = json_decode((string) $kept->changes, true, flags: JSON_THROW_ON_ERROR);
        $order = array_flip(array_keys(self::KEYS));
        $deleted = $updated = $inserted = [];
        foreach ($merge['rows'] as $change) {
            if ($change['after'] === null) {
                $deleted[] = $change;
            } elseif ($change['before'] === null) {
                $inserted[] = $change;
            } else {
                $updated[] = $change;
            }
        }

        // Who stays gives the account back before who left returns with it: a code is one person's in a group
        $this->restore(array_values(array_filter($updated, static fn (array $change) => $change['table'] === 'roster_members')));
        usort($deleted, static fn (array $a, array $b) => $order[$a['table']] <=> $order[$b['table']]);
        foreach ($deleted as ['table' => $table, 'before' => $row]) {
            // IGNORE: what it pointed to may be gone meanwhile, for example a team that was deleted
            $this->db->query('INSERT IGNORE INTO %n %v', $table, $row);
        }
        $this->restore(array_values(array_filter($updated, static fn (array $change) => $change['table'] !== 'roster_members')));
        $this->results($merge['from'], $merge['into'], $merge['rows']);
        usort($inserted, static fn (array $a, array $b) => $order[$b['table']] <=> $order[$a['table']]);
        foreach ($inserted as ['table' => $table, 'after' => $row]) {
            /** @var Stored $row */
            if ($table === 'session_teams' && $row['continues_team_id'] !== null) {
                $this->backToTeam($groupId, (int) $row['id'], (int) $row['continues_team_id']);
            }
            $this->db->query('DELETE FROM %n WHERE %and', $table, self::key($table, $row));
        }
        $this->db->query('DELETE FROM [session_merge_undo] WHERE [group_id] = %i', $groupId);

        return true;
    }

    /**
     * Each column the merge changed goes back, unless somebody changed it since.
     *
     * @param list<Change> $changes Of rows that were there before and after
     */
    private function restore(array $changes): void {
        foreach ($changes as ['table' => $table, 'before' => $was, 'after' => $is]) {
            assert($was !== null && $is !== null);
            foreach ($was as $column => $value) {
                if ($value !== $is[$column]) {
                    $this->db->query(
                        'UPDATE %n SET %a WHERE %and AND %n <=> ?',
                        $table,
                        [$column => $value],
                        self::key($table, $was),
                        $column,
                        $is[$column],
                    );
                }
            }
        }
    }

    /**
     * Results imported after the merge from a load it had repointed belong to the person who came back, and so do the
     * payments made for their games meanwhile.
     *
     * @param list<Change> $changes
     */
    private function results(int $from, int $into, array $changes): void {
        /** @var array<string,list<int>> $vests Vests of the merged person by load */
        $vests = [];
        foreach ($changes as ['table' => $table, 'before' => $load]) {
            if ($table === 'session_loads' && $load !== null) {
                /** @var array<int,int> $loaded */
                $loaded = json_decode((string) $load['vests'], true, flags: JSON_THROW_ON_ERROR);
                $vests[(string) $load['load_id']] = array_keys($loaded, $from, true);
            }
        }
        if ($vests !== []) {
            $arrived = [];
            foreach ($this->db->query(
                'SELECT [p.id], [p.vest], [g.meta] FROM [game_players] [p] JOIN [games] [g] ON [g.id] = [p.game_id]
                 WHERE [p.roster_member_id] = %i',
                $into,
            )->fetchAll() as $player) {
                $meta = json_decode((string) $player->meta, true);
                $load = is_array($meta) ? DibiLoadSnapshots::loadId($meta) : null;
                if ($load !== null && in_array((int) $player->vest, $vests[$load] ?? [], true)) {
                    $arrived[] = (int) $player->id;
                }
            }
            if ($arrived !== []) {
                $this->db->query('UPDATE [game_players] SET [roster_member_id] = %i WHERE [id] IN %in', $from, $arrived);
            }
        }
        $this->db->query(
            'UPDATE IGNORE [session_payments] SET [member_id] = %i WHERE [member_id] = %i AND [game_code] IN (
                 SELECT [g.code] FROM [game_players] [p] JOIN [games] [g] ON [g.id] = [p.game_id] WHERE [p.roster_member_id] = %i
             )',
            $from,
            $into,
            $from,
        );
    }

    /** A team the merge made goes away: what was played and prepared for it since is the team's it continued */
    private function backToTeam(int $groupId, int $made, int $old): void {
        $this->db->query('UPDATE IGNORE [session_team_games] SET [team_id] = %i WHERE [team_id] = %i', $old, $made);
        foreach ($this->db->query('SELECT [id], [sides] FROM [session_queue] WHERE [group_id] = %i', $groupId)->fetchAll() as $item) {
            /** @var list<array{teamId:int|null}> $sides */
            $sides = json_decode((string) $item->sides, true, flags: JSON_THROW_ON_ERROR);
            if ( ! in_array($made, array_column($sides, 'teamId'), true)) {
                continue;
            }
            foreach ($sides as &$side) {
                if ($side['teamId'] === $made) {
                    $side['teamId'] = $old;
                }
            }
            unset($side);
            $this->db->query(
                'UPDATE [session_queue] SET [sides] = %s WHERE [id] = %i',
                json_encode($sides, JSON_THROW_ON_ERROR),
                $item->id,
            );
        }
    }

    /**
     * @param Stored $row
     *
     * @return Stored The columns of the row's key
     */
    private static function key(string $table, array $row): array {
        return array_intersect_key($row, array_flip(self::KEYS[$table]));
    }
}
