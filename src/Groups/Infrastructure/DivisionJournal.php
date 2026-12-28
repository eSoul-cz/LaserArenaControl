<?php

declare(strict_types=1);

namespace App\Groups\Infrastructure;

use App\Groups\Application\GroupChanges;
use DateTimeImmutable;
use DateTimeInterface;
use Lsr\Db\Connection;

/**
 * The last division of each group into teams, for taking it back once: its teams, their people and its prepared games as
 * they were and as the division left them. It is taken back only while the teams are as it left them. Every method
 * writes, inside {@see GroupChanges::change()}.
 *
 * @phpstan-type Stored array<string,int|string|float|null>
 * @phpstan-type Rows array{teams:array<int,Stored>,people:list<Stored>,queue:array<int,Stored>}
 */
final readonly class DivisionJournal
{
    public function __construct(private Connection $db) {
    }

    /**
     * What a division of the group can change.
     *
     * @return Rows
     */
    public function capture(int $groupId): array {
        return [
            'teams'  => $this->rows('SELECT * FROM [session_teams] WHERE [group_id] = %i ORDER BY [id]', $groupId, true),
            'people' => array_values($this->rows(
                'SELECT [p.*] FROM [session_team_people] [p] JOIN [session_teams] [t] ON [t.id] = [p.team_id]
                 WHERE [t.group_id] = %i ORDER BY [p.team_id], [p.member_id]',
                $groupId,
            )),
            'queue'  => $this->rows('SELECT * FROM [session_queue] WHERE [group_id] = %i ORDER BY [id]', $groupId, true),
        ];
    }

    /**
     * Keep what the division just changed; it replaces the division of the group kept before.
     *
     * @param Rows $before
     *
     * @return string What takes this division back
     */
    public function record(int $groupId, array $before): string {
        $token = bin2hex(random_bytes(16));
        $values = [
            'token'      => $token,
            'teams'      => json_encode(['before' => $before, 'after' => $this->capture($groupId)], JSON_THROW_ON_ERROR),
            'created_at' => new DateTimeImmutable(),
        ];
        $this->db->query('INSERT INTO [session_divide_undo] %v ON DUPLICATE KEY UPDATE %a', ['group_id' => $groupId, ...$values], $values);

        return $token;
    }

    /**
     * Take the division back and forget it.
     *
     * @param list<int> $playing Teams of a game that is loaded or runs
     *
     * @return bool False when this is not the last division of the group, or the teams have changed since
     */
    public function revert(int $groupId, string $token, array $playing): bool {
        $kept = $this->db->query('SELECT [token], [teams] FROM [session_divide_undo] WHERE [group_id] = %i', $groupId)->fetch();
        if ($kept === null || ! hash_equals((string) $kept->token, $token)) {
            return false;
        }
        /** @var array{before:Rows,after:Rows} $division */
        $division = json_decode((string) $kept->teams, true, flags: JSON_THROW_ON_ERROR);
        ['before' => $before, 'after' => $after] = $division;
        $current = $this->capture($groupId);
        /** @var list<int> $made The teams the division made */
        $made = array_keys(array_diff_key($after['teams'], $before['teams']));
        if ($current['teams'] !== $after['teams'] || $current['people'] !== $after['people'] || array_intersect($made, $playing) !== []) {
            return false;
        }

        // Prepared games go back first: once their teams are gone nobody could say which team continued which
        $this->queue($made, $after['teams'], $before['queue'], $after['queue'], $current['queue']);
        $teams = [...array_keys($before['teams']), ...$made];
        if ($teams !== []) {
            $this->db->query('DELETE FROM [session_team_people] WHERE [team_id] IN %in', $teams);
        }
        if ($made !== []) {
            $this->db->query('DELETE FROM [session_teams] WHERE [id] IN %in', $made);
        }
        foreach ($before['teams'] as $id => $row) {
            if (isset($current['teams'][$id])) {
                $this->db->query('UPDATE [session_teams] SET %a WHERE [id] = %i', $row, $id);
            } else {
                $this->db->query('INSERT INTO [session_teams] %v', $row);
            }
        }
        foreach ($before['people'] as $row) {
            // IGNORE: the person may have been removed since
            $this->db->query('INSERT IGNORE INTO [session_team_people] %v', $row);
        }
        $this->db->query('DELETE FROM [session_divide_undo] WHERE [group_id] = %i', $groupId);

        return true;
    }

    /**
     * A prepared game nobody changed since gets its sides back; one prepared since for a team the division made goes to
     * the team it continued, or stays without one.
     *
     * @param list<int>         $made
     * @param array<int,Stored> $teams
     * @param array<int,Stored> $before
     * @param array<int,Stored> $after
     * @param array<int,Stored> $current
     */
    private function queue(array $made, array $teams, array $before, array $after, array $current): void {
        foreach ($current as $id => $item) {
            if (isset($before[$id]) && ($after[$id]['sides'] ?? null) === $item['sides']) {
                $sides = (string) $before[$id]['sides'];
            } else {
                /** @var list<array{teamId:int|null}> $decoded */
                $decoded = json_decode((string) $item['sides'], true, flags: JSON_THROW_ON_ERROR);
                foreach ($decoded as &$side) {
                    if (in_array($side['teamId'], $made, true)) {
                        $old = $teams[$side['teamId']]['continues_team_id'];
                        $side['teamId'] = $old === null ? null : (int) $old;
                    }
                }
                unset($side);
                $sides = json_encode($decoded, JSON_THROW_ON_ERROR);
            }
            if ($sides !== $item['sides']) {
                $this->db->query('UPDATE [session_queue] SET [sides] = %s WHERE [id] = %i', $sides, $id);
            }
        }
    }

    /**
     * @return array<int,Stored> Rows as they can be stored again, by their id when `$byId`
     */
    private function rows(string $query, int $groupId, bool $byId = false): array {
        $rows = [];
        foreach ($this->db->query($query, $groupId)->fetchAll() as $row) {
            $values = array_map(
                static fn (mixed $value) => $value instanceof DateTimeInterface ? $value->format('Y-m-d H:i:s') : $value,
                $row->toArray(),
            );
            if ($byId) {
                $rows[(int) $values['id']] = $values;
            } else {
                $rows[] = $values;
            }
        }

        return $rows;
    }
}
