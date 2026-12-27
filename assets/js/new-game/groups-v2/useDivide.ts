/** Dividing a group into teams, and its last division while the teams are as that left them. */
import type { SessionGroup } from '@/design-system';
import { computed, shallowReactive } from 'vue';
import type { Divide } from './api';
import type { GroupStore } from './useGroupStore';

interface Division {
    undo: string;
    /** The teams as the division left them. */
    teams: string;
    /** How many people it put into teams. */
    people: number;
}

/** By store and group: the offer to take it back stays while the operator looks at another part or group. */
const kept = new WeakMap<GroupStore, Map<number, Division>>();

const shape = (group: SessionGroup) =>
    JSON.stringify(group.teams.map(({ id, name, color, paused, retired, people }) => [id, name, color, paused, retired, people]));

export function useDivide(store: GroupStore, group: () => SessionGroup) {
    const divisions = kept.get(store) ?? shallowReactive(new Map<number, Division>());
    kept.set(store, divisions);

    const divided = computed(() => {
        const last = divisions.get(group().id);
        return last && last.teams === shape(group()) ? last : null;
    });

    async function divide(data: Divide): Promise<void> {
        const { id } = group();
        let before = new Map<number, number | null>();
        const answer = await store.write(id, (api) => {
            before = new Map(store.get(id)!.persons.map((person) => [person.id, person.teamId]));
            return api.divide(id, data);
        });
        if (!answer?.undo) return;
        const people = answer.persons.filter(
            (person) => !person.paused && person.teamId !== null && (data.who === 'all' || before.get(person.id) === null),
        ).length;
        divisions.set(id, { undo: answer.undo, teams: shape(answer), people });
    }

    /** True once it is taken back. */
    async function undo(): Promise<boolean> {
        const { id } = group();
        const last = divisions.get(id);
        if (!last) return false;
        // Once: a second click while the first runs finds nothing.
        divisions.delete(id);
        return !!(await store.write(id, (api) => api.undoDivide(id, last.undo)));
    }

    return { divided, divide, undo };
}
