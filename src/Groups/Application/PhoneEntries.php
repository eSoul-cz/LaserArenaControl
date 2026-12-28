<?php

declare(strict_types=1);

namespace App\Groups\Application;

use App\Core\Telemetry\Telemetry;
use App\Groups\Domain\Distinction;
use App\Groups\Domain\NameKey;
use App\Groups\Infrastructure\GroupRepository;
use App\Groups\Infrastructure\JoinRepository;
use App\Groups\Infrastructure\MemberRow;
use Dibi\Row;
use Throwable;

/**
 * What phones entered, made into people and teams of a group with the same services as the tablet's, and what LAC has of
 * each of them afterwards.
 *
 * A phone adds and edits only what it added. The operator's version holds: a phone's change is applied only while the
 * person or team is as LaserLiga was last told, and only the fields the phone changed.
 *
 * @phpstan-type Entry array{id:int,type:string,revision:int,removed:bool,name:string,code?:string|null,teamId?:int|null,teamEntry?:int|null,vest?:int|null,stars?:int|null}
 * @phpstan-type State array{entry:int,removed:bool,name?:string,team?:string|null,vest?:int|null,stars?:int|null}
 */
final readonly class PhoneEntries
{
    public function __construct(
        private GroupRepository $repository,
        private JoinRepository  $links,
        private People          $people,
        private Teams           $teams,
        private GroupChanges    $changes,
    ) {
    }

    /** @return array<int,State> What LaserLiga does not know yet, by entry */
    public function report(int $groupId): array {
        $report = [];
        $current = $this->current($groupId);
        foreach ($this->links->entries($groupId) as $id => $row) {
            $state = $current($row);
            if ($row->report || $row->agreed !== json_encode($state, JSON_THROW_ON_ERROR)) {
                $report[$id] = ['entry' => $id, ...$state];
            }
        }

        return $report;
    }

    /** @param array<int,State> $states What LaserLiga was told and did not answer with a newer change */
    public function told(int $groupId, array $states): void {
        foreach ($states as $id => $state) {
            unset($state['entry']);
            $this->links->agreed($groupId, $id, json_encode($state, JSON_THROW_ON_ERROR));
        }
    }

    /**
     * @param array<mixed> $entries As LaserLiga sent them
     *
     * @return list<Entry> Those not applied yet: an entry delivered again is left alone
     */
    public function unseen(int $groupId, array $entries): array {
        $rows = $this->links->entries($groupId);
        /** @var list<Entry> $entries */
        $entries = array_values($entries);
        $new = array_values(array_filter(
            $entries,
            static fn (array $entry): bool => (int) $entry['revision'] > (int) ($rows[(int) $entry['id']]->revision ?? 0),
        ));
        // Teams first: a person may name the team that came with it. What is taken back goes last, people before teams:
        // a team goes only empty
        $turn = static fn (array $entry): int => $entry['removed']
            ? ($entry['type'] === 'team' ? 3 : 2)
            : ($entry['type'] === 'team' ? 0 : 1);
        usort($new, static fn (array $a, array $b): int => [$turn($a), $a['id']] <=> [$turn($b), $b['id']]);

        return $new;
    }

    /**
     * Inside {@see GroupChanges::change()}. An entry that is refused takes nothing of the others with it: the cursor goes
     * on, and the phone is told what holds.
     *
     * @param list<Entry> $entries
     *
     * @throws Throwable
     */
    public function apply(int $groupId, array $entries): void {
        foreach ($entries as $entry) {
            try {
                // Its own savepoint: what a refused entry wrote of itself is taken back
                $this->changes->transaction(fn () => $this->take($groupId, $entry));
            } catch (GroupError $e) {
                Telemetry::logger(LOG_DIR, 'groups')->warning(
                    'Joining by phone: an entry was refused (' . $e->status . ' ' . $e->reason . ').',
                );
                $this->refused($groupId, $entry);
            }
        }
    }

    /**
     * @param Entry $entry
     *
     * @throws GroupError
     */
    private function take(int $groupId, array $entry): void {
        $row = $this->links->entries($groupId)[$entry['id']] ?? null;
        if ($row !== null) {
            $this->change($groupId, $row, $entry);
            return;
        }
        // Taken back before LAC saw it: nothing to do
        if ( ! $entry['removed']) {
            $entry['type'] === 'team' ? $this->addTeam($groupId, $entry) : $this->addPerson($groupId, $entry);
        }
    }

    /** @param Entry $entry */
    private function refused(int $groupId, array $entry): void {
        if ( ! isset($this->links->entries($groupId)[$entry['id']])) {
            // Nothing of it is in the group: the phone is told so
            $this->taken($groupId, $entry, $entry['type'] === 'team' ? 'team' : 'person', null, false);
            return;
        }
        $this->links->updateEntry(
            $groupId,
            $entry['id'],
            ['revision' => $entry['revision'], 'sent' => json_encode($entry, JSON_THROW_ON_ERROR), 'report' => 1],
        );
    }

    /** @param Entry $entry */
    private function addTeam(int $groupId, array $entry): void {
        $name = mb_substr(trim($entry['name']), 0, 50);
        $key = NameKey::of($name);
        $same = array_find(
            $this->repository->teams($groupId),
            static fn (Row $team): bool => $team->retired_at === null && NameKey::of((string) $team->name) === $key,
        );
        $teamId = $same === null ? $this->teams->add($groupId, $name, null, []) : (int) $same->id;
        $this->taken($groupId, $entry, 'team', $teamId, $same === null);
    }

    /** @param Entry $entry */
    private function addPerson(int $groupId, array $entry): void {
        $code = $entry['code'] ?? null;
        $existing = $code === null ? null : array_find(
            $this->repository->members([$groupId]),
            static fn (MemberRow $member): bool => $member->code === $code,
        );
        if ($existing !== null) {
            // The account is there already: the phone did not add this person, so it changes nothing of them
            $this->taken($groupId, $entry, 'person', $existing->id, false);

            return;
        }
        $name = mb_substr(trim($entry['name']), 0, $code === null ? NameKey::MAX_LENGTH : 50);
        $id = NameKey::of($name) === '' ? null : $this->people->add(
            $groupId,
            [[
                'name'          => $name,
                'code'          => $code,
                'label'         => null,
                'stars'         => self::stars($entry),
                'preferredVest' => $entry['vest'] ?? null,
                'teamId'        => $this->team($groupId, $entry),
                'addedBy'       => 'phone',
            ]],
            // Two children may well be called the same on two phones: a second person, marked by the list of people
            'new',
        )[0];
        $this->taken($groupId, $entry, 'person', $id, true);
    }

    /**
     * A phone changed or took back an entry LAC has.
     *
     * @param Entry $entry
     *
     * @throws GroupError
     */
    private function change(int $groupId, Row $row, array $entry): void {
        $values = ['revision' => $entry['revision'], 'sent' => json_encode($entry, JSON_THROW_ON_ERROR), 'report' => 1];
        if ( ! $row->owned) {
            // What the phone did not add it cannot change; taken back, it is only forgotten
            $entry['removed']
                ? $this->links->deleteEntry($groupId, $entry['id'])
                : $this->links->updateEntry($groupId, $entry['id'], $values);

            return;
        }
        $state = $this->current($groupId)($row);
        // The operator's version holds, and what is gone stays gone
        if ( ! $state['removed'] && $row->agreed === json_encode($state, JSON_THROW_ON_ERROR)) {
            $row->kind === 'team'
                ? $this->changeTeam($groupId, (int) $row->team_id, $entry)
                : $this->changePerson($groupId, (int) $row->member_id, self::sent($row), $entry);
            $values['agreed'] = json_encode($this->current($groupId)($row), JSON_THROW_ON_ERROR);
        }
        $this->links->updateEntry($groupId, $entry['id'], $values);
    }

    /** @param Entry $entry */
    private function changeTeam(int $groupId, int $teamId, array $entry): void {
        $teamId = $this->continued($groupId, $teamId)?->id;
        if ($teamId === null) {
            return;
        }
        if ( ! $entry['removed']) {
            $this->teams->update($groupId, (int) $teamId, ['name' => mb_substr(trim($entry['name']), 0, 50)]);

            return;
        }
        // Only a team nobody is in: others may have joined it since
        if (($this->repository->teamPeople($groupId)[(int) $teamId] ?? []) === []) {
            $this->teams->delete($groupId, (int) $teamId);
        }
    }

    /**
     * @param array<string,mixed> $sent What the phone had entered when it was last applied
     * @param Entry               $entry
     *
     * @throws GroupError
     */
    private function changePerson(int $groupId, int $personId, array $sent, array $entry): void {
        if ($entry['removed']) {
            try {
                $this->people->delete($groupId, $personId);
            } catch (GroupError $e) {
                // Who played or paid stays; LaserLiga is told so
                if ($e->status !== 409) {
                    throw $e;
                }
            }

            return;
        }
        $changes = [];
        if ($entry['name'] !== ($sent['name'] ?? null)) {
            $name = mb_substr(trim($entry['name']), 0, ($entry['code'] ?? null) === null ? NameKey::MAX_LENGTH : 50);
            if (NameKey::of($name) !== '') {
                $changes += $this->renamed($groupId, $personId, $name);
            }
        }
        if (($entry['vest'] ?? null) !== ($sent['vest'] ?? null)) {
            $changes['preferredVest'] = $entry['vest'] ?? null;
        }
        if (($entry['stars'] ?? null) !== ($sent['stars'] ?? null)) {
            $changes['stars'] = self::stars($entry);
        }
        if (
            ($entry['teamId'] ?? null) !== ($sent['teamId'] ?? null)
            || ($entry['teamEntry'] ?? null) !== ($sent['teamEntry'] ?? null)
        ) {
            $changes['teamId'] = $this->team($groupId, $entry);
        }
        if ($changes !== []) {
            $this->people->update($groupId, $personId, $changes);
        }
    }

    /** @return array{name:string,label:string|null} A name another one has gets the number a new person would */
    private function renamed(int $groupId, int $personId, string $name): array {
        $others = [];
        foreach ($this->repository->members([$groupId]) as $member) {
            if ($member->id !== $personId) {
                $others[] = $member->displayName();
            }
        }
        if ( ! in_array(NameKey::of($name), array_map(NameKey::of(...), $others), true)) {
            return ['name' => $name, 'label' => null];
        }
        // The number goes into the label as for a new person: of the name without the number it may have typed
        [$name, $label] = Distinction::split(Distinction::suggest($name, $others));

        return ['name' => $name, 'label' => $label];
    }

    /**
     * The team a phone chose: one of the group's, or one it added itself.
     *
     * @param Entry $entry
     */
    private function team(int $groupId, array $entry): ?int {
        $teamId = $entry['teamId'] ?? null;
        if ($teamId === null && isset($entry['teamEntry'])) {
            $teamId = $this->links->entries($groupId)[$entry['teamEntry']]->team_id ?? null;
        }
        $team = $teamId === null ? null : $this->continued($groupId, (int) $teamId);

        return $team === null ? null : (int) $team->id;
    }

    /** The team as it goes on today: a team that changed its people after it played is a new one that continues it */
    private function continued(int $groupId, int $teamId): ?Row {
        $teams = [];
        $next = [];
        foreach ($this->repository->teams($groupId) as $team) {
            $teams[(int) $team->id] = $team;
            if ($team->continues_team_id !== null) {
                $next[(int) $team->continues_team_id] = (int) $team->id;
            }
        }
        while (isset($teams[$teamId]) && $teams[$teamId]->retired_at !== null) {
            $teamId = $next[$teamId] ?? 0;
        }

        return $teams[$teamId] ?? null;
    }

    /**
     * What LAC has of an entry now, as LaserLiga is told it.
     *
     * @return callable(Row): array{removed:bool,name?:string,team?:string|null,vest?:int|null,stars?:int|null}
     */
    private function current(int $groupId): callable {
        $members = [];
        foreach ($this->repository->members([$groupId]) as $member) {
            $members[$member->id] = $member;
        }
        $teamOf = [];
        $teamPeople = $this->repository->teamPeople($groupId);
        foreach ($this->repository->teams($groupId) as $team) {
            if ($team->retired_at === null) {
                foreach ($teamPeople[(int) $team->id] ?? [] as $personId) {
                    $teamOf[$personId] = (string) $team->name;
                }
            }
        }

        return function (Row $row) use ($groupId, $members, $teamOf): array {
            if ($row->kind === 'team') {
                $team = $row->team_id === null ? null : $this->continued($groupId, (int) $row->team_id);

                return $team === null ? ['removed' => true] : ['removed' => false, 'name' => (string) $team->name];
            }
            $member = $members[(int) $row->member_id] ?? null;

            return $member === null ? ['removed' => true] : [
                'removed' => false,
                'name'    => $member->displayName(),
                'team'    => $teamOf[$member->id] ?? null,
                'vest'    => $member->preferredVest,
                'stars'   => $member->stars,
            ];
        };
    }

    /**
     * Note what a new entry became: the version both sides start from.
     *
     * @param Entry $entry
     */
    private function taken(int $groupId, array $entry, string $kind, ?int $id, bool $owned): void {
        $values = [
            'kind'      => $kind,
            'member_id' => $kind === 'person' ? $id : null,
            'team_id'   => $kind === 'team' ? $id : null,
            'owned'     => (int) $owned,
            'revision'  => $entry['revision'],
            'sent'      => json_encode($entry, JSON_THROW_ON_ERROR),
            'report'    => 1,
        ];
        $values['agreed'] = json_encode($this->current($groupId)(new Row($values)), JSON_THROW_ON_ERROR);
        $this->links->insertEntry($groupId, $entry['id'], $values);
    }

    /** @return array<string,mixed> */
    private static function sent(Row $row): array {
        return (array) json_decode((string) $row->sent, true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param Entry $entry */
    private static function stars(array $entry): ?int {
        $stars = $entry['stars'] ?? null;

        return $stars === null || $stars < 1 || $stars > 6 ? null : $stars;
    }
}
