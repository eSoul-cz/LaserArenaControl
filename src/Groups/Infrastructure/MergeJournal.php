<?php

declare(strict_types=1);

namespace App\Groups\Infrastructure;

use App\Game\Infrastructure\DibiLoadSnapshots;
use App\Groups\Application\GroupChanges;
use App\Groups\Domain\MergeRevert;
use App\Groups\Domain\NameKey;
use DateTimeImmutable;
use DateTimeInterface;
use Lsr\Db\Connection;

/**
 * The last merge of two people of each group, for taking it back once: the rows it changed, as they were and as it left
 * them, and the teams of those rows. It is taken back whole, or not at all once something it touched changed: undoing a
 * part of it would leave a person in two teams or bring back a payment that was cancelled. What arrived meanwhile is no
 * change of it and moves along: the results of a load the merge had repointed, the payments of its game, running or
 * finished, and what was played or prepared for a team the merge made. Every method writes, inside
 * {@see GroupChanges::change()}.
 *
 * @phpstan-type Stored array<string,int|string|float|null>
 * @phpstan-type Change array{table:string,before:Stored|null,after:Stored|null}
 * @phpstan-type TeamNow array{string|null,list<int>}
 * @phpstan-type Merge array{from:int,into:int,rows:list<Change>,teams:array<int,TeamNow|null>}
 * @phpstan-type Played list<array{id:int,vest:int,load:string|null,code:string}>
 */
final readonly class MergeJournal
{
    /** The tables a merge writes and their primary keys; a row is put back before the rows that point to it */
    private const array KEYS = [
        'roster_members'       => ['id'],
        'session_people'       => ['member_id'],
        'session_person_names' => ['member_id', 'name'],
        'session_distinct'     => ['member_id', 'other_id'],
        'session_payments'     => ['id'],
        'session_teams'        => ['id'],
        'session_team_people'  => ['team_id', 'member_id'],
        'session_queue'        => ['id'],
        'session_loads'        => ['load_id'],
        'game_players'         => ['id'],
        'session_join_entries' => ['group_id', 'entry_id'],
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
            'session_person_names' => ['SELECT * FROM [session_person_names] WHERE [member_id] IN %in', $two],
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
            'session_join_entries' => ['SELECT [group_id], [entry_id], [member_id], [owned] FROM [session_join_entries] WHERE [group_id] = %i', $groupId],
        ];
        $rows = [];
        foreach ($queries as $table => $query) {
            $rows[$table] = [];
            foreach ($this->db->query(...$query)->fetchAll() as $row) {
                $values = array_map(
                    static fn (mixed $value) => $value instanceof DateTimeInterface ? $value->format('Y-m-d H:i:s') : $value,
                    $row->toArray(),
                );
                $rows[$table][self::id($table, $values)] = $values;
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
        $changes = $teams = [];
        foreach (self::KEYS as $table => $key) {
            foreach ($before[$table] + $after[$table] as $id => $row) {
                $was = $before[$table][$id] ?? null;
                $is = $after[$table][$id] ?? null;
                if ($was !== $is) {
                    $changes[] = ['table' => $table, 'before' => $was, 'after' => $is];
                    $column = match ($table) {
                        'session_teams'       => 'id',
                        'session_team_people' => 'team_id',
                        default               => null,
                    };
                    if ($column !== null) {
                        $team = (int) ($was[$column] ?? $is[$column] ?? 0);
                        $teams[$team] = self::team($after, $team);
                    }
                }
            }
        }
        $token = bin2hex(random_bytes(16));
        $values = [
            'token'      => $token,
            'changes'    => json_encode(['from' => $from, 'into' => $into, 'rows' => $changes, 'teams' => $teams], JSON_THROW_ON_ERROR),
            'created_at' => new DateTimeImmutable(),
        ];
        $this->db->query('INSERT INTO [session_merge_undo] %v ON DUPLICATE KEY UPDATE %a', ['group_id' => $groupId, ...$values], $values);

        return $token;
    }

    /**
     * Take the merge back and forget it. {@see MergeRevert::Changed} may come after some of it was written: the
     * transaction is then to be rolled back, and the merge is kept.
     */
    public function revert(int $groupId, string $token): MergeRevert {
        $kept = $this->db->query('SELECT [token], [changes] FROM [session_merge_undo] WHERE [group_id] = %i', $groupId)->fetch();
        if ($kept === null || ! hash_equals((string) $kept->token, $token)) {
            return MergeRevert::Gone;
        }
        /** @var Merge $merge */
        $merge = json_decode((string) $kept->changes, true, flags: JSON_THROW_ON_ERROR);
        ['from' => $from, 'into' => $into] = $merge;

        $played = $this->played($into);
        /** @var array<string,string> $codes The game each load became */
        $codes = [];
        foreach ($played as ['load' => $load, 'code' => $code]) {
            if ($load !== null) {
                $codes[$load] = $code;
            }
        }
        if ( ! $this->untouched($merge, $this->capture($groupId, $from, $into), $codes)) {
            return MergeRevert::Changed;
        }

        // Two people of one name in a group are one to everything that goes by names
        if ($this->nameTaken($groupId, $merge['rows'])) {
            return MergeRevert::Changed;
        }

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
            /** @var Stored $row */
            // What was paid for a game that ran is paid for its result by now
            if ($table === 'session_payments') {
                $row['game_code'] = $codes[(string) $row['game_code']] ?? $row['game_code'];
            }
            // IGNORE: somebody else may have its place by now, for example the account of who left
            $this->db->query('INSERT IGNORE INTO %n %v', $table, $row);
            if ($this->db->getAffectedRows() !== 1) {
                return MergeRevert::Changed;
            }
        }
        $this->restore(array_values(array_filter($updated, static fn (array $change) => $change['table'] !== 'roster_members')));
        $this->results($from, $into, $merge['rows'], $played);
        usort($inserted, static fn (array $a, array $b) => $order[$b['table']] <=> $order[$a['table']]);
        foreach ($inserted as ['table' => $table, 'after' => $row]) {
            /** @var Stored $row */
            if ($table === 'session_teams' && $row['continues_team_id'] !== null) {
                $this->backToTeam($groupId, (int) $row['id'], (int) $row['continues_team_id']);
            }
            $this->db->query('DELETE FROM %n WHERE %and', $table, self::key($table, $row));
        }
        $this->db->query('DELETE FROM [session_merge_undo] WHERE [group_id] = %i', $groupId);

        return MergeRevert::Done;
    }

    /**
     * Whether what the merge left is still there: a row it made whole, of a row it changed the columns it changed, and
     * of its teams who plays in them.
     *
     * @param Merge                               $merge
     * @param array<string,array<string,Stored>>  $now
     * @param array<string,string>                $codes The game each load became
     */
    private function untouched(array $merge, array $now, array $codes): bool {
        foreach ($merge['rows'] as ['table' => $table, 'before' => $was, 'after' => $is]) {
            // What it deleted tells when it is put back. Who plays in a team is compared below; their order there is nothing
            // to keep
            if ($is === null || $table === 'session_team_people') {
                continue;
            }
            $current = $now[$table][self::id($table, $is)] ?? null;
            if ($current === null) {
                // A prepared game was played or removed, an old load or a phone's link forgotten: nothing of theirs to take
                // back
                if ($was !== null && in_array($table, ['session_queue', 'session_loads', 'session_join_entries'], true)) {
                    continue;
                }
                return false;
            }
            // The result of the running game came in: its payment has the game's code now
            if ($table === 'session_payments') {
                $code = $codes[(string) $is['game_code']] ?? null;
                if ($code !== null && $current['game_code'] === $code) {
                    $current['game_code'] = $is['game_code'];
                }
            }
            foreach ($is as $column => $value) {
                // A team the merge made has played since: its game goes back to the team it continued
                if ($was === null && $table === 'session_teams' && $column === 'fixed_at' && $value === null) {
                    continue;
                }
                if (($was === null || $was[$column] !== $value) && $current[$column] !== $value) {
                    return false;
                }
            }
        }

        return array_all($merge['teams'], static fn (?array $team, int $id) => self::team($now, $id) === $team);
    }

    /**
     * Whether somebody in the group goes by the name of who is to come back: renamed or added since the merge.
     *
     * @param list<Change> $changes
     */
    private function nameTaken(int $groupId, array $changes): bool {
        $names = $labels = [];
        foreach ($changes as ['table' => $table, 'before' => $row, 'after' => $is]) {
            if ($is !== null || $row === null) {
                continue;
            }
            if ($table === 'roster_members') {
                $names[(int) $row['id']] = (string) $row['name'];
            } elseif ($table === 'session_people') {
                $labels[(int) $row['member_id']] = $row['label'] === null ? null : (string) $row['label'];
            }
        }
        $there = [];
        foreach ($this->db->query(
            'SELECT [m.name], [p.label] FROM [session_people] [p] JOIN [roster_members] [m] ON [m.id] = [p.member_id]
             WHERE [p.group_id] = %i',
            $groupId,
        )->fetchAll() as $row) {
            $there[NameKey::of(MemberRow::display((string) $row->name, $row->label === null ? null : (string) $row->label))] = true;
        }

        return array_any(
            $names,
            static fn (string $name, int $id) => isset($there[NameKey::of(MemberRow::display($name, $labels[$id] ?? null))]),
        );
    }

    /**
     * Each column the merge changed goes back.
     *
     * @param list<Change> $changes Of rows that were there before and after
     */
    private function restore(array $changes): void {
        foreach ($changes as ['table' => $table, 'before' => $was, 'after' => $is]) {
            assert($was !== null && $is !== null);
            $values = array_filter($was, static fn (mixed $value, string $column) => $value !== $is[$column], ARRAY_FILTER_USE_BOTH);
            $this->db->query('UPDATE %n SET %a WHERE %and', $table, $values, self::key($table, $was));
        }
    }

    /**
     * @return Played
     */
    private function played(int $memberId): array {
        $played = [];
        foreach ($this->db->query(
            'SELECT [p.id], [p.vest], [g.code], [g.meta] FROM [game_players] [p] JOIN [games] [g] ON [g.id] = [p.game_id]
             WHERE [p.roster_member_id] = %i',
            $memberId,
        )->fetchAll() as $player) {
            $meta = json_decode((string) $player->meta, true);
            $played[] = [
                'id'   => (int) $player->id,
                'vest' => (int) $player->vest,
                'load' => is_array($meta) ? DibiLoadSnapshots::loadId($meta) : null,
                'code' => (string) $player->code,
            ];
        }

        return $played;
    }

    /**
     * Results imported after the merge from a load it had repointed belong to the person who came back, and so do the
     * payments made meanwhile for their games, the running one too.
     *
     * @param list<Change> $changes
     * @param Played       $played  The games of who stayed, as they were before anything went back
     */
    private function results(int $from, int $into, array $changes, array $played): void {
        /** @var array<string,list<int>> $vests Vests of the merged person by load */
        $vests = [];
        /** @var list<string> $alone Loads with them and without who stayed: a payment for one is theirs */
        $alone = [];
        foreach ($changes as ['table' => $table, 'before' => $load]) {
            if ($table === 'session_loads' && $load !== null) {
                /** @var array<int,int> $loaded */
                $loaded = json_decode((string) $load['vests'], true, flags: JSON_THROW_ON_ERROR);
                $vests[(string) $load['load_id']] = array_keys($loaded, $from, true);
                if ( ! in_array($into, $loaded, true)) {
                    $alone[] = (string) $load['load_id'];
                }
            }
        }
        $arrived = [];
        foreach ($played as ['id' => $id, 'vest' => $vest, 'load' => $load]) {
            if ($load !== null && in_array($vest, $vests[$load] ?? [], true)) {
                $arrived[] = $id;
            }
        }
        if ($arrived !== []) {
            $this->db->query('UPDATE [game_players] SET [roster_member_id] = %i WHERE [id] IN %in', $from, $arrived);
        }
        $this->db->query(
            'UPDATE IGNORE [session_payments] SET [member_id] = %i WHERE [member_id] = %i AND ([game_code] IN %in OR [game_code] IN (
                 SELECT [g.code] FROM [game_players] [p] JOIN [games] [g] ON [g.id] = [p.game_id] WHERE [p.roster_member_id] = %i
             ))',
            $from,
            $into,
            $alone,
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
     * @param array<string,array<string,Stored>> $rows Of {@see self::capture()}
     *
     * @return TeamNow|null When it was retired and who plays in it; null when it is gone
     */
    private static function team(array $rows, int $teamId): ?array {
        $team = array_find($rows['session_teams'], static fn (array $row) => (int) $row['id'] === $teamId);
        if ($team === null) {
            return null;
        }
        $people = [];
        foreach ($rows['session_team_people'] as $row) {
            if ((int) $row['team_id'] === $teamId) {
                $people[] = (int) $row['member_id'];
            }
        }
        sort($people);

        return [$team['retired_at'] === null ? null : (string) $team['retired_at'], $people];
    }

    /**
     * @param Stored $row
     */
    private static function id(string $table, array $row): string {
        return implode('|', array_map(static fn (string $column) => (string) $row[$column], self::KEYS[$table]));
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
