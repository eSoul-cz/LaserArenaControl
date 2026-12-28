/**
 * Adding people from a line, in the drawer and on the tablet: the registered players offered while typing, the team the
 * line points at (made first when it names a new one), pasted lists, and the question when the name is taken (G-13).
 * The question never takes the keyboard: the next name can be typed at once.
 */
import { activeTeams, nameKey, type PersonDraft, type PlayerRecord, type SessionGroup, type SessionTeam } from '@/design-system';
import { getCurrentScope, onScopeDispose, shallowReactive, shallowRef } from 'vue';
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
}

/** A name that is there already, waiting for an answer under the line it was typed into. */
export interface SameName {
    group: number;
    draft: PersonDraft;
    conflict: SameNameConflict;
    /** The line: the part's own (null), or the one in a team's card, by the team's lasting key. */
    at: number | null;
}

/** A second one who was taken under the suggested name because the next name came; it can be taken back. */
export interface TakenName extends SameName {
    id: number;
    name: string;
}

interface Line {
    restore(draft: PersonDraft): boolean;
}

export function useAddPeople({ group, store, keyOf, maxSkill }: AddPeopleOptions) {
    const suggestions = shallowRef<PlayerRecord[]>([]);
    let asked = 0;
    async function suggest(text: string) {
        const number = ++asked;
        try {
            const players = await store.api.findPlayers(text);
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
    async function teamId(id: number, choice: number | string | null): Promise<number | null> {
        if (choice === null) return null;
        const current = store.get(id)!;
        const teams = activeTeams(current);
        const found = teams.find((team) => (typeof choice === 'number' ? keyOf(team) === choice : nameKey(team.name) === nameKey(choice)));
        if (found || typeof choice === 'number') return found?.id ?? null;
        const made = await store.api.addTeam(current.id, { name: choice });
        store.apply(made);
        return madeTeam(made, new Set(teams.map((team) => team.id)))?.id ?? null;
    }

    const same = shallowReactive<{ ask: SameName | null; taken: TakenName | null }>({ ask: null, taken: null });
    /** Names LAC did not take while the next one was in the line: shown until they are tried again. */
    const lost = shallowRef<{ draft: PersonDraft; at: number | null }[]>([]);

    /** Back into its line, else beside it: nothing typed is lost. */
    function refused(draft: PersonDraft, line: Line | null, at: number | null) {
        if (!line?.restore(draft)) lost.value = [...lost.value, { draft, at }];
    }

    async function add(draft: PersonDraft, line: Line | null, at: number | null = null) {
        decide();
        const id = group().id;
        const answer = await store.write<SessionGroup | { same: SameNameConflict }>(id, async (api) => {
            const team = await teamId(id, draft.team);
            try {
                return await api.addPeople(id, [newPerson(draft, team)]);
            } catch (error) {
                const conflict = sameNameConflict(error);
                if (conflict) return { same: conflict };
                throw error;
            }
        });
        if (answer === undefined) refused(draft, line, at);
        else if ('same' in answer) {
            // Two such names typed before the first answer: the earlier one takes its suggestion
            decide();
            same.ask = { group: id, draft, conflict: answer.same, at };
            if (left) decide();
        }
    }

    function retry(entry: { draft: PersonDraft; at: number | null }) {
        lost.value = lost.value.filter((other) => other !== entry);
        void add(entry.draft, null, entry.at);
    }

    /** An answer that LAC did not take: the question comes back, or the name is kept beside the line. */
    function unanswered(ask: SameName) {
        if (same.ask === null) same.ask = ask;
        else refused(ask.draft, null, ask.at);
    }

    /** The same person: nobody is added; a team chosen with the name gets them. */
    async function isSame() {
        const ask = same.ask;
        if (!ask) return;
        same.ask = null;
        const { draft, group: id } = ask;
        if (draft.team === null) return;
        const done = await store.write(id, async (api) => api.addPeople(id, [newPerson(draft, await teamId(id, draft.team))], 'same'));
        if (done === undefined) unanswered(ask);
    }

    /** A second one of that name, under the suggested distinction. */
    async function second(ask: SameName) {
        const { draft, group: id } = ask;
        const made = await store.write(id, async (api) => {
            const team = await teamId(id, draft.team);
            const before = new Set(store.get(id)?.persons.map((person) => person.id));
            const answer = await api.addPeople(id, [newPerson(draft, team)], 'new');
            store.apply(answer);
            return { person: answer.persons.find((person) => !before.has(person.id)) };
        });
        if (made === undefined) unanswered(ask);
        return made?.person;
    }

    async function isAnother() {
        const ask = same.ask;
        if (!ask) return;
        same.ask = null;
        await second(ask);
    }

    /** The next name came without an answer: the suggestion is taken, and can be taken back. */
    function decide() {
        const ask = same.ask;
        if (!ask) return;
        same.ask = null;
        void second(ask).then((person) => {
            if (person) same.taken = { ...ask, id: person.id, name: person.displayName };
        });
    }

    /** It was the same one after all. */
    async function takeBack() {
        const taken = same.taken;
        if (!taken) return;
        same.taken = null;
        const { draft, group: id } = taken;
        const done = await store.write(id, async (api) => {
            const answer = await api.removePerson(id, taken.id);
            store.apply(answer);
            if (draft.team === null) return answer;
            return api.addPeople(id, [newPerson(draft, await teamId(id, draft.team))], 'same');
        });
        if (done === undefined) same.taken ??= taken;
    }

    function addLines(names: string[], team: number | string | null) {
        decide();
        const id = group().id;
        void store.write(id, async (api) => {
            const teamTo = await teamId(id, team);
            const taken = store.get(id)!.persons.map((person) => person.displayName);
            return api.addPeople(
                id,
                distinctNames(names, taken).map((name) => ({ name, ...(teamTo !== null && { teamId: teamTo }) })),
                'new',
            );
        });
    }

    // Leaving the part answers it too, also a question that comes after: the name stays typed nowhere else.
    let left = false;
    if (getCurrentScope()) {
        onScopeDispose(() => {
            left = true;
            decide();
        });
    }

    return {
        suggestions,
        suggest,
        add,
        addLines,
        same,
        lost,
        retry,
        isSame,
        isAnother,
        takeBack,
    };
}

export type AddPeople = ReturnType<typeof useAddPeople>;
