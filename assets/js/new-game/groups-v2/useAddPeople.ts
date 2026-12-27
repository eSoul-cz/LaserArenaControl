/**
 * Adding people from a line, in the drawer and on the tablet: the registered players offered while typing, the team the
 * line points at (made first when it names a new one), pasted lists, and the question when the name is taken (G-13).
 */
import { activeTeams, NAME_MAX, nameKey, type PersonDraft, type PlayerRecord, type SessionGroup, type SessionTeam } from '@/design-system';
import { request } from '@/utils/http';
import { computed, shallowReactive, shallowRef } from 'vue';
import { sameNameConflict, type NewPerson, type SameNameConflict } from './api';
import { distinctNames, storedStars } from './people';
import type { GroupStore } from './useGroupStore';
import { madeTeam } from './useTeamKeys';

export interface AddPeopleOptions {
    group: () => SessionGroup;
    store: GroupStore;
    /** The lasting key of a team, as the lines choose teams. */
    keyOf: (team: SessionTeam) => number;
    maxSkill: () => 3 | 6;
    /** Where the registered players are searched; a customer is offered only what is public. */
    findUrl?: string;
}

interface Same {
    draft: PersonDraft;
    conflict: SameNameConflict;
}

export function useAddPeople({ group, store, keyOf, maxSkill, findUrl = '/players/find' }: AddPeopleOptions) {
    const suggestions = shallowRef<PlayerRecord[]>([]);
    let asked = 0;
    async function suggest(text: string) {
        const number = ++asked;
        try {
            const players = await request<PlayerRecord[]>(`${findUrl}?search=${encodeURIComponent(text)}`);
            if (number === asked) suggestions.value = players;
        } catch (error) {
            console.warn('Registered players cannot be searched', error);
        }
    }

    const newPerson = (draft: PersonDraft, teamId: number | null): NewPerson => ({
        name: draft.name,
        ...(draft.code !== null && { code: draft.code }),
        ...(draft.stars !== null && { stars: storedStars(draft.stars, maxSkill())! }),
        ...(draft.preferredVest !== null && { preferredVest: draft.preferredVest }),
        ...(teamId !== null && { teamId }),
    });

    /**
     * The id of the team a line points at, made first when the line names a new one. Read inside the write, so that a team
     * an earlier write has just made or replaced is the one.
     */
    async function teamId(choice: number | string | null): Promise<number | null> {
        if (choice === null) return null;
        const current = store.get(group().id)!;
        const teams = activeTeams(current);
        const found = teams.find((team) => (typeof choice === 'number' ? keyOf(team) === choice : nameKey(team.name) === nameKey(choice)));
        if (found || typeof choice === 'number') return found?.id ?? null;
        const made = await store.api.addTeam(current.id, { name: choice });
        store.apply(made);
        return madeTeam(made, new Set(teams.map((team) => team.id)))?.id ?? null;
    }

    const same = shallowReactive<{ ask: Same | null }>({ ask: null });
    /** The name of the second one, as it may be changed. */
    const secondName = shallowRef('');
    const secondTaken = computed(() => group().persons.some((person) => nameKey(person.displayName) === nameKey(secondName.value)));

    async function add(draft: PersonDraft, line: { restore(draft: PersonDraft): void } | null) {
        const id = group().id;
        const answer = await store.write<SessionGroup | { same: SameNameConflict }>(id, async (api) => {
            const team = await teamId(draft.team);
            try {
                return await api.addPeople(id, [newPerson(draft, team)]);
            } catch (error) {
                const conflict = sameNameConflict(error);
                if (conflict) return { same: conflict };
                throw error;
            }
        });
        if (answer === undefined) line?.restore(draft);
        else if ('same' in answer) {
            same.ask = { draft, conflict: answer.same };
            secondName.value = answer.same.suggestion.slice(0, NAME_MAX);
        }
    }

    /** The same person: nobody is added; a team chosen with the name gets them. */
    function isSame() {
        const { draft } = same.ask!;
        same.ask = null;
        if (draft.team === null) return;
        const id = group().id;
        void store.write(id, async (api) => api.addPeople(id, [newPerson(draft, await teamId(draft.team))], 'same'));
    }

    function isAnother() {
        const name = secondName.value.trim();
        if (!name || secondTaken.value) return;
        const { draft } = same.ask!;
        same.ask = null;
        const id = group().id;
        void store.write(id, async (api) => api.addPeople(id, [newPerson({ ...draft, name }, await teamId(draft.team))], 'new'));
    }

    function addLines(names: string[], team: number | string | null) {
        const id = group().id;
        void store.write(id, async (api) => {
            const teamTo = await teamId(team);
            const taken = store.get(id)!.persons.map((person) => person.displayName);
            return api.addPeople(
                id,
                distinctNames(names, taken).map((name) => ({ name, ...(teamTo !== null && { teamId: teamTo }) })),
                'new',
            );
        });
    }

    return {
        suggestions,
        suggest,
        add,
        addLines,
        same,
        secondName,
        secondTaken,
        typeSecond: (name: string) => (secondName.value = name),
        isSame,
        isAnother,
        close: () => (same.ask = null),
    };
}

export type AddPeople = ReturnType<typeof useAddPeople>;
