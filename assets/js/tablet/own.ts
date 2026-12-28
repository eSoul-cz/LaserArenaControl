/**
 * A tablet's writes wait their turn, so what a tap showed can be older than the tablet's own write before it. What its own
 * writes changed is kept here: a later write says it showed that, and only what somebody else changed is refused.
 *
 * A field is `name`, `p<person>.<field>` or `t<team>.<field>`; a team is named by its lasting key, which stays when
 * another composition continues it (a team that has played is replaced, not changed).
 */
import type { SessionGroup } from '@/design-system';
import { useTeamKeys } from '@/new-game/groups-v2/useTeamKeys';

export type Fields = ReadonlyMap<string, unknown>;

/**
 * Whether a changed field is one the write names; `after` is the group it answered with, `before` the one the tablet had,
 * `moved` the people the write itself put elsewhere.
 */
export type Named = (field: string, after: Fields, before: Fields, moved: ReadonlySet<number>) => boolean;

export class OwnWrites {
    private readonly keyOf = useTeamKeys();
    /** The lasting key of every team seen, by its id. */
    private readonly keys = new Map<number, number>();
    private readonly written: { revision: number; changed: Map<string, unknown> }[] = [];
    /** The newest group LAC answered with. */
    latest: SessionGroup | undefined;

    see(group: SessionGroup): void {
        // Older first: a team that continues another takes its key.
        for (const team of [...group.teams].sort((a, b) => a.id - b.id)) this.keys.set(team.id, this.keyOf(team));
        if ((this.latest?.revision ?? -1) <= group.revision) this.latest = group;
    }

    key(teamId: number): number {
        return this.keys.get(teamId) ?? teamId;
    }

    /** The id the team of a key has now. */
    team(key: number): number {
        return this.latest?.teams.find((team) => !team.retired && this.key(team.id) === key)?.id ?? key;
    }

    fields(group: SessionGroup): Fields {
        const fields = new Map<string, unknown>([['name', group.name]]);
        for (const person of group.persons) {
            const at = `p${person.id}.`;
            fields.set(`${at}name`, person.displayName);
            fields.set(`${at}stars`, person.stars);
            fields.set(`${at}preferredVest`, person.preferredVest);
            fields.set(`${at}paused`, person.paused);
            fields.set(`${at}team`, person.teamId === null ? null : this.key(person.teamId));
        }
        for (const team of group.teams) {
            if (team.retired) continue;
            const at = `t${this.key(team.id)}.`;
            fields.set(`${at}name`, team.name);
            fields.set(`${at}color`, team.color);
            fields.set(`${at}paused`, team.paused);
            fields.set(`${at}people`, team.people);
        }
        return fields;
    }

    /**
     * @param moved Who the write moved between teams. A team's people are then recorded as they were with only these
     *     moves: the answer may hold people somebody else moved meanwhile.
     */
    record(before: SessionGroup, after: SessionGroup, named: Named, moved?: ReadonlySet<number>): void {
        const was = this.fields(before);
        const now = this.fields(after);
        const changed = new Map<string, unknown>();
        for (const field of new Set([...was.keys(), ...now.keys()])) {
            if (!named(field, now, was, moved ?? new Set())) continue;
            let value = now.get(field);
            if (moved && field.endsWith('.people') && was.has(field) && now.has(field)) {
                const [old, next] = [was.get(field) as number[], value as number[]];
                value = [...old.filter((id) => !moved.has(id)), ...next.filter((id) => moved.has(id))];
            }
            if (JSON.stringify(was.get(field)) !== JSON.stringify(value)) changed.set(field, value);
        }
        if (changed.size) this.written.push({ revision: after.revision, changed });
    }

    /**
     * What the tablet shows of a field as a write reaches LAC.
     *
     * @param seen  What the tap showed.
     * @param shown The revision the tap showed.
     */
    now<T>(field: string, seen: T, shown: number): T {
        const mine = this.written.findLast((write) => write.revision > shown && write.changed.has(field));
        return mine ? (mine.changed.get(field) as T) : seen;
    }

    /** The teams there are as a write reaches LAC: those the tap showed, with what its own writes made and removed. */
    teams(seen: readonly number[], shown: number): number[] {
        const teams = new Set(seen);
        for (const write of this.written) {
            if (write.revision <= shown) continue;
            for (const [field, value] of write.changed) {
                const key = /^t(\d+)\.people$/.exec(field)?.[1];
                if (key === undefined) continue;
                if (value === undefined) teams.delete(Number(key));
                else teams.add(Number(key));
            }
        }
        return [...teams];
    }
}
