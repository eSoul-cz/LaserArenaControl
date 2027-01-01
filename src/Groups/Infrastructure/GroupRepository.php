<?php

declare(strict_types=1);

namespace App\Groups\Infrastructure;

use App\Arena\Tables\Models\Table;
use App\Competition\Models\Tournament;
use App\Gate\Hiding\HidingState;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use Dibi\Row;
use Lsr\Db\Connection;
use Psr\Clock\ClockInterface;

/**
 * Reads and writes of LAC's tables of the session groups, and what they need of `game_players` and `games`. Every read
 * takes many groups or games at once, so that a screen costs the same number of queries however large a group is.
 * Writes run in the transaction of their caller.
 */
final readonly class GroupRepository
{
    /** A group with its state; `%sql` takes the conditions */
    private const string GROUPS = 'SELECT [g.id_group] AS [id], [g.name], [g.active], [g.created_at], [s.group_id] IS NOT NULL AS [adopted],
            [s.revision], [s.results_hidden_until],
            GREATEST(
                COALESCE([s.last_activity_at], [g.created_at]),
                COALESCE((SELECT MAX(COALESCE([ga.end], [ga.start])) FROM [games] [ga] WHERE [ga.group_id] = [g.id_group]), [g.created_at])
            ) AS [last_activity]
        FROM [game_groups] [g]
        LEFT JOIN [session_group_state] [s] ON [s.group_id] = [g.id_group]';

    /** How many payment clicks of a group can be taken back */
    private const int UNDO_KEPT = 20;

    public function __construct(private Connection $db, private ClockInterface $clock) {
    }

    /** @phpstan-impure */
    public function find(int $id): ?GroupRow {
        $row = $this->db->query(self::GROUPS . ' WHERE [g.id_group] = %i', $id)->fetch();

        return $row instanceof Row ? $this->group($row) : null;
    }

    /**
     * The groups of the drawer: the session groups, and the active groups that are none yet, unless a table or a
     * tournament holds them.
     *
     * @return list<GroupRow> The last active first
     */
    public function page(bool $active, string $search, int $limit, int $offset): array {
        $conditions = [
            ['[g.active] = %i', (int) $active],
            [
                '([s.group_id] IS NOT NULL OR ([g.active] = 1'
                . ' AND NOT EXISTS (SELECT 1 FROM %n [tb] WHERE [tb.id_group] = [g.id_group])'
                . ' AND NOT EXISTS (SELECT 1 FROM %n [tn] WHERE [tn.id_group] = [g.id_group])))',
                Table::TABLE,
                Tournament::TABLE,
            ],
        ];
        if ($search !== '') {
            $conditions[] = [
                '([g.name] LIKE %~like~ OR EXISTS (SELECT 1 FROM [roster_members] [m]'
                . ' WHERE [m.session_group_id] = [g.id_group] AND [m.name] LIKE %~like~))',
                $search,
                $search,
            ];
        }

        return array_map($this->group(...), $this->db->query(
            self::GROUPS . ' WHERE %and ORDER BY [last_activity] DESC, [g.id_group] DESC %lmt %ofs',
            $conditions,
            $limit,
            $offset,
        )->fetchAll());
    }

    /**
     * @return list<GroupRow> All active groups, for the clearing up
     */
    public function active(): array {
        return array_map($this->group(...), $this->db->query(self::GROUPS . ' WHERE [g.active] = 1')->fetchAll());
    }

    /** @return list<int> Ids of all groups of `game_groups` */
    public function ids(): array {
        return array_map(
            static fn (Row $row): int => (int) $row->id_group,
            $this->db->query('SELECT [id_group] FROM [game_groups] ORDER BY [id_group]')->fetchAll(),
        );
    }

    /**
     * @return list<array{string, int}> Name of each session group with games none of whose players is one of its people,
     *                                  and the number of those games
     */
    public function unlinkedGames(): array {
        return array_map(
            static fn (Row $row) => [(string) $row->name, (int) $row->games],
            $this->db->query(
                'SELECT [s.name], COUNT(*) AS [games] FROM [session_groups] [s] JOIN [games] [g] ON [g.group_id] = [s.id]
                 WHERE NOT EXISTS (
                     SELECT 1 FROM [game_players] [p] WHERE [p.game_id] = [g.id] AND [p.roster_member_id] IS NOT NULL
                 )
                 GROUP BY [s.id], [s.name] ORDER BY [s.id]',
            )->fetchAll(),
        );
    }

    /** @return list<int> Ids of the groups a table or a tournament holds */
    public function heldGroups(): array {
        return array_map(
            static fn (Row $row): int => (int) $row->id_group,
            $this->db->query(
                'SELECT [id_group] FROM %n WHERE [id_group] IS NOT NULL
                 UNION SELECT [id_group] FROM %n WHERE [id_group] IS NOT NULL',
                Table::TABLE,
                Tournament::TABLE,
            )->fetchAll(),
        );
    }

    /** @return Row|null The row of `game_groups`, as it is stored now; locked until the end of the transaction */
    public function legacyRow(int $groupId): ?Row {
        $row = $this->db->query('SELECT * FROM [game_groups] WHERE [id_group] = %i FOR UPDATE', $groupId)->fetch();

        return $row instanceof Row ? $row : null;
    }

    /**
     * Runs the work with row locks of others waited for this long at most, instead of the server's fifty seconds.
     *
     * @param Closure(): void $work
     */
    public function waitingAtMost(int $seconds, Closure $work): void {
        $this->db->query('SET @lac_lock_wait = @@SESSION.innodb_lock_wait_timeout, SESSION innodb_lock_wait_timeout = %i', $seconds);
        try {
            $work();
        } finally {
            $this->db->query('SET SESSION innodb_lock_wait_timeout = @lac_lock_wait');
        }
    }

    /**
     * Waits for other writes of the group; every write of a group takes this first. The row of `game_groups`, then the
     * state: the order in which the old endpoint and the taking over lock them, so that two writes cannot block each
     * other.
     *
     * @return bool False when there is no such group
     */
    public function lock(int $groupId): bool {
        $found = $this->db->query('SELECT [id_group] FROM [game_groups] WHERE [id_group] = %i FOR UPDATE', $groupId)
            ->fetch() instanceof Row;
        $this->db->query('SELECT [revision] FROM [session_group_state] WHERE [group_id] = %i FOR UPDATE', $groupId)->fetch();

        return $found;
    }

    /** @return int The new revision */
    public function touch(int $groupId): int {
        $this->db->query(
            'UPDATE [session_group_state] SET [last_activity_at] = %dt WHERE [group_id] = %i',
            new DateTimeImmutable(),
            $groupId,
        );

        return $this->bump($groupId);
    }

    /** A new revision without it counting as activity of the group */
    public function bump(int $groupId): int {
        $this->db->query('UPDATE [session_group_state] SET [revision] = [revision] + 1 WHERE [group_id] = %i', $groupId);

        return (int) $this->db->query('SELECT [revision] FROM [session_group_state] WHERE [group_id] = %i', $groupId)->fetchSingle();
    }

    /**
     * "Skrýt výsledky této skupiny", on or off. On, it ends by itself at the next 5:00, as the gate's own switch does
     * ({@see HidingState}); on again, the period starts anew.
     *
     * `results_hidden` stays off: a version before this one hides by it without an end, and one gone back to must hide no
     * group again.
     */
    public function hideResults(int $groupId, bool $hidden): void {
        $this->updateState($groupId, ['results_hidden' => 0, 'results_hidden_until' => $hidden ? $this->nextEnd() : null]);
    }

    /**
     * The hidings of a version that knew no end, before the update or gone back to: each ends at the next 5:00.
     */
    public function takeOverHidings(): void {
        $this->db->query(
            'UPDATE [session_group_state] SET %a WHERE [results_hidden] = 1',
            ['results_hidden' => 0, 'results_hidden_until' => $this->nextEnd()],
        );
    }

    /**
     * Whether a group of a game hides its results: the group it is set to, or a group of one of its people.
     *
     * @param list<int> $memberIds
     * @param int|null  $at        The hiding had not ended at this unix time; null for now
     */
    public function resultsHidden(?int $groupId, array $memberIds, ?int $at = null): bool {
        $conditions = self::groupsOfGame($groupId, $memberIds);

        return $conditions !== [] && $this->db->query(
            'SELECT 1 FROM [session_group_state] WHERE [results_hidden_until] > %i AND (%or) LIMIT 1',
            $at ?? $this->now(),
            $conditions,
        )->fetchSingle() !== null;
    }

    /** @return array<int,array{name:string,until:int}> The active groups that hide their results, by id */
    public function hiddenGroups(): array {
        $groups = [];
        foreach ($this->db->query(
            'SELECT [g.id_group], [g.name], [s.results_hidden_until] FROM [session_group_state] [s]'
            . ' JOIN [game_groups] [g] ON [g.id_group] = [s.group_id]'
            . ' WHERE [s.results_hidden_until] > %i AND [g.active] = 1 ORDER BY [g.id_group]',
            $this->now(),
        )->fetchAll() as $row) {
            $groups[(int) $row->id_group] = ['name' => (string) $row->name, 'until' => (int) $row->results_hidden_until];
        }

        return $groups;
    }

    /** Whether a hiding ended in the last day: an older one covers no game a gate could still show. */
    public function hidingEnded(): bool {
        $now = $this->now();

        return $this->db->query(
            'SELECT 1 FROM [session_group_state] WHERE [results_hidden_until] BETWEEN %i AND %i LIMIT 1',
            $now - 86_400,
            $now,
        )->fetchSingle() !== null;
    }

    /**
     * The groups of a game whose hiding has ended, but had not when the game was loaded.
     *
     * @param list<int> $memberIds
     *
     * @return list<array{id:int,name:string}>
     */
    public function endedSince(?int $groupId, array $memberIds, int $loaded): array {
        $conditions = self::groupsOfGame($groupId, $memberIds);
        if ($conditions === []) {
            return [];
        }
        $groups = [];
        foreach ($this->db->query(
            'SELECT [g.id_group], [g.name] FROM [session_group_state] [s] JOIN [game_groups] [g] ON [g.id_group] = [s.group_id]'
            . ' WHERE [s.results_hidden_until] > %i AND [s.results_hidden_until] <= %i AND (%or) ORDER BY [g.id_group]',
            $loaded,
            $this->now(),
            $conditions,
        )->fetchAll() as $row) {
            $groups[] = ['id' => (int) $row->id_group, 'name' => (string) $row->name];
        }

        return $groups;
    }

    /**
     * @param array<string,mixed> $values
     */
    public function updateState(int $groupId, array $values): void {
        $this->db->query('UPDATE [session_group_state] SET %a WHERE [group_id] = %i', $values, $groupId);
    }

    /**
     * @param list<int> $groupIds
     *
     * @return list<MemberRow> In the order they were added
     */
    public function members(array $groupIds): array {
        if ($groupIds === []) {
            return [];
        }
        $members = [];
        foreach ($this->db->query(
            'SELECT [m.id], [p.group_id], [m.name], [m.code], [p.label], [p.stars], [p.preferred_vest], [p.paused_at], [p.free], [p.added_by]
             FROM [session_people] [p] JOIN [roster_members] [m] ON [m.id] = [p.member_id]
             WHERE [p.group_id] IN %in ORDER BY [m.id]',
            $groupIds,
        )->fetchAll() as $row) {
            $members[] = new MemberRow(
                (int) $row->id,
                (int) $row->group_id,
                (string) $row->name,
                $row->label === null ? null : (string) $row->label,
                $row->code === null ? null : (string) $row->code,
                $row->stars === null ? null : (int) $row->stars,
                $row->preferred_vest === null ? null : (int) $row->preferred_vest,
                $row->paused_at !== null,
                (bool) $row->free,
                (string) $row->added_by,
            );
        }

        return $members;
    }

    public function insertMember(
        int     $groupId,
        string  $name,
        ?string $code = null,
        ?string $label = null,
        ?int    $stars = null,
        ?int    $preferredVest = null,
        bool    $free = false,
        string  $addedBy = 'staff',
        string  $source = 'entered',
    ): int {
        $this->db->query(
            'INSERT INTO [roster_members] %v',
            ['session_group_id' => $groupId, 'name' => $name, 'code' => $code, 'source' => $source],
        );
        $id = $this->db->getInsertId();
        $this->db->query(
            'INSERT INTO [session_people] %v',
            [
                'member_id'      => $id,
                'group_id'       => $groupId,
                'label'          => $label,
                'stars'          => $stars,
                'preferred_vest' => $preferredVest,
                'free'           => (int) $free,
                'added_by'       => $addedBy,
                'added_at'       => new DateTimeImmutable(),
            ],
        );

        return $id;
    }

    /**
     * @param array<string,mixed> $member Columns of `roster_members`
     * @param array<string,mixed> $person Columns of `session_people`
     */
    public function updateMember(int $id, array $member, array $person): void {
        if ($member !== []) {
            $this->db->query('UPDATE [roster_members] SET %a WHERE [id] = %i', $member, $id);
        }
        if ($person !== []) {
            $this->db->query('UPDATE [session_people] SET %a WHERE [member_id] = %i', $person, $id);
        }
    }

    public function deleteMember(int $id): void {
        $this->db->query('DELETE FROM [roster_members] WHERE [id] = %i', $id);
    }

    /**
     * @return list<array{int,int}> Pairs of people marked as two
     */
    public function distinctPairs(int $groupId): array {
        return array_map(
            static fn (Row $row): array => [(int) $row->member_id, (int) $row->other_id],
            $this->db->query(
                'SELECT [d.member_id], [d.other_id] FROM [session_distinct] [d]
                 JOIN [session_people] [p] ON [p.member_id] = [d.member_id] WHERE [p.group_id] = %i',
                $groupId,
            )->fetchAll(),
        );
    }

    public function addDistinct(int $member, int $other): void {
        $this->db->query(
            'INSERT IGNORE INTO [session_distinct] %v',
            ['member_id' => min($member, $other), 'other_id' => max($member, $other)],
        );
    }

    /**
     * @param list<int> $memberIds
     *
     * @return array<int,list<array{id:int,code:string,system:string,start:DateTimeInterface,skill:int}>> The stored games
     *                                                        of each member, the oldest first
     */
    public function memberGames(array $memberIds): array {
        if ($memberIds === []) {
            return [];
        }
        $games = [];
        foreach ($this->db->query(
            'SELECT [p.roster_member_id] AS [member_id], [g.id], [g.code], [g.system], [g.start], [p.skill]
             FROM [game_players] [p] JOIN [games] [g] ON [g.id] = [p.game_id]
             WHERE [p.roster_member_id] IN %in ORDER BY [g.start], [g.id]',
            $memberIds,
        )->fetchAll() as $row) {
            $games[(int) $row->member_id][] = [
                'id'     => (int) $row->id,
                'code'   => (string) $row->code,
                'system' => (string) $row->system,
                'start'  => $row->start,
                'skill'  => (int) $row->skill,
            ];
        }

        return $games;
    }

    /**
     * @param list<int> $groupIds
     *
     * @return array<int,list<array{code:string,system:string,start:DateTimeInterface}>> The stored games set to each group
     */
    public function groupGames(array $groupIds): array {
        if ($groupIds === []) {
            return [];
        }
        $games = [];
        foreach ($this->db->query(
            'SELECT [group_id], [code], [system], [start] FROM [games] WHERE [group_id] IN %in',
            $groupIds,
        )->fetchAll() as $row) {
            $games[(int) $row->group_id][] = ['code' => (string) $row->code, 'system' => (string) $row->system, 'start' => $row->start];
        }

        return $games;
    }

    /**
     * The stored games of a group: set to it, or with one of its people.
     *
     * @param list<int> $memberIds
     *
     * @return list<Row> The oldest first
     */
    public function games(int $groupId, array $memberIds): array {
        $conditions = [['[group_id] = %i', $groupId]];
        if ($memberIds !== []) {
            $conditions[] = ['[id] IN (SELECT [game_id] FROM [game_players] WHERE [roster_member_id] IN %in)', $memberIds];
        }

        return $this->db->query(
            'SELECT [id], [code], [system], [start], [end], [mode_name], [game_type], [group_id],
                    (SELECT [mode_id] FROM [game_legacy_modes] WHERE [game_id] = [games.id]) AS [mode_id]
             FROM [games] WHERE %or ORDER BY [start], [id]',
            $conditions,
        )->fetchAll();
    }

    /**
     * @param list<int> $gameIds
     *
     * @return array<int,list<Row>> Players of each game by their vests, with the colour of their team and the group of
     *                              their person
     */
    public function players(array $gameIds): array {
        if ($gameIds === []) {
            return [];
        }
        $players = [];
        foreach ($this->db->query(
            'SELECT [p.id], [p.game_id], [p.vest], [p.name], [p.score], [p.skill], [p.position], [p.roster_member_id],
                    [p.user_id], [t.color], [m.session_group_id] AS [member_group]
             FROM [game_players] [p]
             LEFT JOIN [game_teams] [t] ON [t.id] = [p.team_id]
             LEFT JOIN [roster_members] [m] ON [m.id] = [p.roster_member_id]
             WHERE [p.game_id] IN %in ORDER BY [p.game_id], [p.vest]',
            $gameIds,
        )->fetchAll() as $row) {
            $players[(int) $row->game_id][] = $row;
        }

        return $players;
    }

    /**
     * @param list<int> $gameIds
     *
     * @return array<int,list<Row>> Teams of each game
     */
    public function gameTeams(array $gameIds): array {
        if ($gameIds === []) {
            return [];
        }
        $teams = [];
        foreach ($this->db->query(
            'SELECT [game_id], [color], [name], [score], [position] FROM [game_teams] WHERE [game_id] IN %in ORDER BY [position], [color]',
            $gameIds,
        )->fetchAll() as $row) {
            $teams[(int) $row->game_id][] = $row;
        }

        return $teams;
    }

    /**
     * @param list<string> $codes
     *
     * @return array<string,array<int,int>> Team by game code and colour
     */
    public function teamGames(int $groupId, array $codes): array {
        if ($codes === []) {
            return [];
        }
        $teams = [];
        foreach ($this->db->query(
            'SELECT [s.game_code], [s.color], [s.team_id] FROM [session_team_games] [s]
             JOIN [session_teams] [t] ON [t.id] = [s.team_id] AND [t.group_id] = %i
             WHERE [s.game_code] IN %in',
            $groupId,
            $codes,
        )->fetchAll() as $row) {
            $teams[(string) $row->game_code][(int) $row->color] = (int) $row->team_id;
        }

        return $teams;
    }

    /** Which team played as which side; a team with a game keeps its people from then on */
    public function playedAs(string $code, int $color, int $teamId): void {
        $this->db->query(
            'INSERT INTO [session_team_games] %v ON DUPLICATE KEY UPDATE [team_id] = %i',
            ['game_code' => $code, 'color' => $color, 'team_id' => $teamId],
            $teamId,
        );
        $this->db->query(
            'UPDATE [session_teams] SET [fixed_at] = %dt WHERE [id] = %i AND [fixed_at] IS NULL',
            new DateTimeImmutable(),
            $teamId,
        );
    }

    /**
     * @return list<Row> All teams, the retired too, with the number of their games
     */
    public function teams(int $groupId): array {
        return $this->db->query(
            'SELECT [t.*], (SELECT COUNT(DISTINCT [game_code]) FROM [session_team_games] [g] WHERE [g.team_id] = [t.id]) AS [games]
             FROM [session_teams] [t] WHERE [t.group_id] = %i ORDER BY [t.sort], [t.id]',
            $groupId,
        )->fetchAll();
    }

    /**
     * @return array<int,list<int>> People of each team of the group, the retired too
     */
    public function teamPeople(int $groupId): array {
        $people = [];
        foreach ($this->db->query(
            'SELECT [p.team_id], [p.member_id] FROM [session_team_people] [p]
             JOIN [session_teams] [t] ON [t.id] = [p.team_id] WHERE [t.group_id] = %i ORDER BY [p.sort], [p.member_id]',
            $groupId,
        )->fetchAll() as $row) {
            $people[(int) $row->team_id][] = (int) $row->member_id;
        }

        return $people;
    }

    /**
     * @param array<string,mixed> $values
     */
    public function insertTeam(array $values): int {
        $this->db->query('INSERT INTO [session_teams] %v', $values);

        return $this->db->getInsertId();
    }

    /**
     * @param array<string,mixed> $values
     */
    public function updateTeam(int $teamId, array $values): void {
        $this->db->query('UPDATE [session_teams] SET %a WHERE [id] = %i', $values, $teamId);
    }

    public function deleteTeam(int $teamId): void {
        $this->db->query('DELETE FROM [session_teams] WHERE [id] = %i', $teamId);
    }

    /**
     * @param list<int> $memberIds
     */
    public function setTeamPeople(int $teamId, array $memberIds): void {
        $this->db->query('DELETE FROM [session_team_people] WHERE [team_id] = %i', $teamId);
        foreach ($memberIds as $sort => $memberId) {
            $this->db->query(
                'INSERT INTO [session_team_people] %v',
                ['team_id' => $teamId, 'member_id' => $memberId, 'sort' => $sort],
            );
        }
    }

    /**
     * @param list<int> $memberIds
     *
     * @return array<int,list<string|null>> Paid games of each member, null for one paid ahead
     */
    public function payments(array $memberIds): array {
        if ($memberIds === []) {
            return [];
        }
        $payments = [];
        foreach ($this->db->query(
            'SELECT [member_id], [game_code] FROM [session_payments] WHERE [member_id] IN %in ORDER BY [id]',
            $memberIds,
        )->fetchAll() as $row) {
            $payments[(int) $row->member_id][] = $row->game_code === null ? null : (string) $row->game_code;
        }

        return $payments;
    }

    public function addPayment(int $memberId, ?string $code): void {
        $this->db->query(
            'INSERT IGNORE INTO [session_payments] %v',
            ['member_id' => $memberId, 'game_code' => $code, 'paid_at' => new DateTimeImmutable()],
        );
    }

    /**
     * The result of a load is in: what was paid for the running game is paid for it.
     *
     * @param list<int> $memberIds Who was on the vests
     */
    public function paidAs(string $loadId, string $code, array $memberIds): void {
        if ($memberIds === []) {
            return;
        }
        $this->db->query(
            'UPDATE IGNORE [session_payments] SET [game_code] = %s WHERE [member_id] IN %in AND [game_code] = %s',
            $code,
            $memberIds,
            $loadId,
        );
        // Who has the result paid already keeps the other payment as a game paid ahead
        $this->db->query(
            'UPDATE [session_payments] SET [game_code] = NULL WHERE [member_id] IN %in AND [game_code] = %s',
            $memberIds,
            $loadId,
        );
    }

    /** What one person paid for a game is now what another one paid for it, unless they paid it themselves */
    public function movePayment(int $from, int $to, string $code): void {
        $this->db->query(
            'UPDATE IGNORE [session_payments] SET [member_id] = %i WHERE [member_id] = %i AND [game_code] = %s',
            $to,
            $from,
            $code,
        );
    }

    /** No team of the group played the game */
    public function forgetPlayedAs(string $code, int $groupId): void {
        $this->db->query(
            'DELETE [s] FROM [session_team_games] [s] JOIN [session_teams] [t] ON [t.id] = [s.team_id] WHERE [s.game_code] = %s AND [t.group_id] = %i',
            $code,
            $groupId,
        );
    }

    public function removePayment(int $memberId, ?string $code): void {
        $this->db->query(
            'DELETE FROM [session_payments] WHERE [member_id] = %i AND %and LIMIT 1',
            $memberId,
            [$code === null ? ['[game_code] IS NULL'] : ['[game_code] = %s', $code]],
        );
    }

    /**
     * @param list<int> $groupIds
     *
     * @return list<Row> Prepared games in their order, without the loaded and played ones
     */
    public function queue(array $groupIds, bool $withLoaded = false): array {
        if ($groupIds === []) {
            return [];
        }

        return $this->db->query(
            'SELECT * FROM [session_queue] WHERE [group_id] IN %in AND (%b OR [loaded_code] IS NULL) ORDER BY [sort], [id]',
            $groupIds,
            $withLoaded,
        )->fetchAll();
    }

    /**
     * @param array<string,mixed> $values
     */
    public function insertQueue(array $values): void {
        $this->db->query('INSERT INTO [session_queue] %v', $values);
    }

    /**
     * @param array<string,mixed> $values
     */
    public function updateQueue(int $itemId, array $values): void {
        $this->db->query('UPDATE [session_queue] SET %a WHERE [id] = %i', $values, $itemId);
    }

    public function deleteQueue(int $itemId): void {
        $this->db->query('DELETE FROM [session_queue] WHERE [id] = %i', $itemId);
    }

    /**
     * @param list<string> $loadIds
     *
     * @return array<string,Row> Loads of session groups by load id
     */
    public function loads(array $loadIds): array {
        if ($loadIds === []) {
            return [];
        }
        $loads = [];
        foreach ($this->db->query('SELECT * FROM [session_loads] WHERE [load_id] IN %in', $loadIds)->fetchAll() as $row) {
            $loads[(string) $row->load_id] = $row;
        }

        return $loads;
    }

    /**
     * @return list<Row> The loads that may still be imported, with whoever of any group is on their vests
     */
    public function openLoads(): array {
        return $this->db->query('SELECT [load_id], [vests] FROM [session_loads]')->fetchAll();
    }

    /**
     * @param array<int,int>       $vests Member by vest
     * @param array<int,list<int>> $teams Vests by team
     */
    public function recordLoad(string $loadId, int $groupId, array $vests, array $teams, ?int $queueId = null): void {
        $values = [
            'group_id' => $groupId,
            'vests'    => json_encode((object) $vests, JSON_THROW_ON_ERROR),
            'teams'    => json_encode((object) $teams, JSON_THROW_ON_ERROR),
            'queue_id' => $queueId,
            // The application's time, as the times it is compared with
            'created_at' => new DateTimeImmutable(),
        ];
        $this->db->query(
            'INSERT INTO [session_loads] %v ON DUPLICATE KEY UPDATE %a',
            ['load_id' => $loadId, ...$values],
            $values,
        );
        // A game not imported within a month was never played
        $this->db->query('DELETE FROM [session_loads] WHERE [created_at] < %dt', new DateTimeImmutable('-31 days'));
    }

    /** Whether a game of the group was loaded after `$since` */
    public function loadedSince(int $groupId, DateTimeInterface $since): bool {
        return $this->db->query(
            'SELECT 1 FROM [session_loads] WHERE [group_id] = %i AND [created_at] >= %dt LIMIT 1',
            $groupId,
            $since,
        )->fetch() !== null;
    }

    /**
     * Put a person in the place of another one in the teams, the retired too; where both are, the other one stays as it
     * is and goes with its member.
     */
    public function renameInTeams(int $from, int $to): void {
        $this->db->query('UPDATE IGNORE [session_team_people] SET [member_id] = %i WHERE [member_id] = %i', $to, $from);
    }

    /**
     * Put back into the line the games loaded on the console that were never started.
     *
     * @param list<string>|null $loads Only those of these loads; null is every one of the console
     *
     * @return list<int> Their groups
     */
    public function backInLine(int $system, ?array $loads = null): array {
        if ($loads === []) {
            return [];
        }
        $where = $loads === null ? '%n = %i' : '%n = %i AND [loaded_code] IN %in';
        $args = ['loaded_system', $system, ...($loads === null ? [] : [$loads])];
        $groups = array_values(array_unique(array_map(
            static fn (Row $row) => (int) $row->group_id,
            $this->db->query('SELECT [group_id] FROM [session_queue] WHERE ' . $where, ...$args)->fetchAll(),
        )));
        if ($groups !== []) {
            $this->db->query('UPDATE [session_queue] SET [loaded_code] = NULL, [loaded_system] = NULL WHERE ' . $where, ...$args);
        }

        return $groups;
    }

    /**
     * The game of the load was started: out of the line for good, also when it was back in it already.
     *
     * @return bool Whether anything changed
     */
    public function markStarted(int $itemId, string $loadId): bool {
        $this->db->query(
            'UPDATE [session_queue] SET [loaded_code] = %s, [loaded_system] = NULL WHERE [id] = %i',
            $loadId,
            $itemId,
        );

        return $this->db->getAffectedRows() > 0;
    }

    /** The game of the load ended with nothing played: back into the line, unless it was loaded again since */
    public function markNotPlayed(int $itemId, string $loadId): bool {
        $this->db->query(
            'UPDATE [session_queue] SET [loaded_code] = NULL, [loaded_system] = NULL WHERE [id] = %i AND [loaded_code] = %s',
            $itemId,
            $loadId,
        );

        return $this->db->getAffectedRows() > 0;
    }

    /** @return int The id of the click */
    public function addUndo(int $groupId, string $change): int {
        $this->db->query('INSERT INTO [session_undo] %v', ['group_id' => $groupId, 'change' => $change]);
        $id = $this->db->getInsertId();
        // Only the last clicks are kept
        $oldest = $this->db->query(
            'SELECT [id] FROM [session_undo] WHERE [group_id] = %i ORDER BY [id] DESC LIMIT 1 OFFSET %i',
            $groupId,
            self::UNDO_KEPT,
        )->fetchSingle();
        if ($oldest !== null) {
            $this->db->query('DELETE FROM [session_undo] WHERE [group_id] = %i AND [id] <= %i', $groupId, $oldest);
        }

        return $id;
    }

    /**
     * Use up a click of the group.
     *
     * @return string|false|null What it changed; null when it was taken back already, false when the group has no such click
     */
    public function takeUndo(int $groupId, int $id): string|false|null {
        // Locked and read as it is now, so that the same click twice at once is taken back once
        $row = $this->db->query(
            'SELECT [change] FROM [session_undo] WHERE [id] = %i AND [group_id] = %i FOR UPDATE',
            $id,
            $groupId,
        )->fetch();
        if ($row === null) {
            return false;
        }
        if ($row->change === null) {
            return null;
        }
        $this->db->query('UPDATE [session_undo] SET [change] = NULL WHERE [id] = %i', $id);

        return (string) $row->change;
    }

    /**
     * @param list<int> $memberIds
     *
     * @return array<int,int> Session group by person
     */
    public function memberGroups(array $memberIds): array {
        if ($memberIds === []) {
            return [];
        }
        $groups = [];
        foreach ($this->db->query('SELECT [member_id], [group_id] FROM [session_people] WHERE [member_id] IN %in', $memberIds)->fetchAll() as $row) {
            $groups[(int) $row->member_id] = (int) $row->group_id;
        }

        return $groups;
    }

    /**
     * A prepared game put on the vests of a console leaves the line.
     *
     * @return bool False when the group has no such prepared game
     */
    public function loadQueued(int $groupId, int $itemId, string $loadId, int $system): bool {
        $item = $this->db->query('SELECT 1 FROM [session_queue] WHERE [id] = %i AND [group_id] = %i', $itemId, $groupId);
        if ($item->fetch() === null) {
            return false;
        }
        $this->db->query(
            'UPDATE [session_queue] SET [loaded_code] = %s, [loaded_system] = %i WHERE [id] = %i AND [group_id] = %i',
            $loadId,
            $system,
            $itemId,
            $groupId,
        );

        return true;
    }

    /**
     * @param list<int> $memberIds
     *
     * @return list<int> The session groups a game belongs to: its own and its people's
     */
    public function sessionGroups(?int $groupId, array $memberIds): array {
        $conditions = [['[group_id] = %i', $groupId ?? 0]];
        if ($memberIds !== []) {
            $conditions[] = ['[group_id] IN (SELECT [group_id] FROM [session_people] WHERE [member_id] IN %in)', $memberIds];
        }

        return array_map(
            static fn (Row $row): int => (int) $row->group_id,
            $this->db->query('SELECT [group_id] FROM [session_group_state] WHERE %or ORDER BY [group_id]', $conditions)->fetchAll(),
        );
    }

    public function updateLoad(string $loadId, string $vests): void {
        $this->db->query('UPDATE [session_loads] SET [vests] = %s WHERE [load_id] = %s', $vests, $loadId);
    }

    /**
     * @param list<string> $codes
     *
     * @return array<string,int> LaserLiga ratings by player code
     */
    public function ratings(array $codes): array {
        if ($codes === []) {
            return [];
        }
        $ratings = [];
        foreach ($this->db->query('SELECT [code], [rank] FROM [players] WHERE [code] IN %in', $codes)->fetchAll() as $row) {
            // 100 is what a new account starts with: it says nothing
            if ((int) $row->rank !== 100) {
                $ratings[(string) $row->code] = (int) $row->rank;
            }
        }

        return $ratings;
    }

    /**
     * @param list<string> $codes
     *
     * @return array<string,int> Ids of the arena's players by their codes
     */
    public function users(array $codes): array {
        if ($codes === []) {
            return [];
        }
        $users = [];
        foreach ($this->db->query('SELECT [id_user], [code] FROM [players] WHERE [code] IN %in', $codes)->fetchAll() as $row) {
            $users[(string) $row->code] = (int) $row->id_user;
        }

        return $users;
    }

    /**
     * @param list<int> $userIds
     *
     * @return array<int,string> Player codes by the ids of the arena's players
     */
    public function codes(array $userIds): array {
        if ($userIds === []) {
            return [];
        }
        $codes = [];
        foreach ($this->db->query('SELECT [id_user], [code] FROM [players] WHERE [id_user] IN %in', $userIds)->fetchAll() as $row) {
            $codes[(int) $row->id_user] = (string) $row->code;
        }

        return $codes;
    }

    /** Give the games of a person to another one, or to nobody */
    public function relinkPlayers(int $from, ?int $to): void {
        $this->db->query('UPDATE [game_players] SET %a WHERE [roster_member_id] = %i', ['roster_member_id' => $to], $from);
    }

    /**
     * The entry of a phone whose person was merged away goes on with who stays, who is not the phone's to change: without
     * this the phone would say the staff removed them.
     */
    public function moveJoinEntries(int $from, int $to): void {
        $this->db->query('UPDATE [session_join_entries] SET %a WHERE [member_id] = %i', ['member_id' => $to, 'owned' => 0], $from);
    }

    /**
     * The names the people of the group have played under: those their games say, and those remembered of games taken
     * from them and of entries merged into them.
     *
     * @return list<array{int,string}> Person and name
     */
    public function playedNames(int $groupId): array {
        return array_map(
            static fn (Row $row): array => [(int) $row->member_id, (string) $row->name],
            $this->db->query(
                'SELECT [g.roster_member_id] AS [member_id], [g.name] FROM [game_players] [g]
                 JOIN [session_people] [p] ON [p.member_id] = [g.roster_member_id] WHERE [p.group_id] = %i
                 UNION
                 SELECT [n.member_id], [n.name] FROM [session_person_names] [n]
                 JOIN [session_people] [p] ON [p.member_id] = [n.member_id] WHERE [p.group_id] = %i',
                $groupId,
                $groupId,
            )->fetchAll(),
        );
    }

    public function rememberName(int $memberId, string $name): void {
        if ($name !== '') {
            $this->db->query('INSERT IGNORE INTO [session_person_names] %v', ['member_id' => $memberId, 'name' => $name]);
        }
    }

    /** The names remembered of a person become names of who they are merged into */
    public function moveNames(int $from, int $into): void {
        $this->db->query(
            'INSERT IGNORE INTO [session_person_names] ([member_id], [name])
             SELECT %i, [name] FROM [session_person_names] WHERE [member_id] = %i',
            $into,
            $from,
        );
    }

    public function linkPlayer(int $playerId, ?int $memberId): void {
        $this->db->query('UPDATE [game_players] SET %a WHERE [id] = %i', ['roster_member_id' => $memberId], $playerId);
    }

    /** The unix time the hidings are told by */
    public function now(): int {
        return $this->clock->now()->getTimestamp();
    }

    /**
     * The groups a game belongs to, of `session_group_state`: the group it is set to and those of its people.
     *
     * @param list<int> $memberIds
     *
     * @return list<array<int,mixed>>
     */
    private static function groupsOfGame(?int $groupId, array $memberIds): array {
        $conditions = [];
        if ($groupId !== null) {
            $conditions[] = ['[group_id] = %i', $groupId];
        }
        if ($memberIds !== []) {
            $conditions[] = ['[group_id] IN (SELECT [session_group_id] FROM [roster_members] WHERE [id] IN %in)', $memberIds];
        }

        return $conditions;
    }

    private function nextEnd(): int {
        return HidingState::nextEnd($this->clock->now())->getTimestamp();
    }

    private function group(Row $row): GroupRow {
        return new GroupRow(
            (int) $row->id,
            (string) $row->name,
            (bool) $row->active,
            $row->created_at,
            (bool) $row->adopted,
            (int) ($row->revision ?? 0),
            $row->last_activity,
            $row->results_hidden_until > $this->now(),
        );
    }
}
