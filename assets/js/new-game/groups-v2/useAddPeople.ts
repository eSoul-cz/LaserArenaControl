/**
 * Adding people from a line, in the drawer and on the tablet: the registered players offered while typing, the team the
 * line points at (made first when it names a new one), pasted lists, and the question when the name is taken (G-13).
 * The question never takes the keyboard: the next name can be typed at once.
 */
import { activeTeams, NAME_MAX, nameKey, type PersonDraft, type PlayerRecord, type SessionGroup, type SessionTeam } from '@/design-system';
import { computed, getCurrentScope, onScopeDispose, shallowReactive, shallowRef, type ShallowRef } from 'vue';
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
    /** The offer to take a second person of a name back goes after this long (a tablet a child may tap later). */
    takenMs?: number;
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

interface LongName {
    group: number;
    name: string;
    team: number | string | null;
    at: number | null;
}

/** By the page's store: the names outlive the part that shows their group. */
const kept = new WeakMap<object, ShallowRef<LongName[]>>();

export function useAddPeople({ group, store, keyOf, maxSkill, takenMs }: AddPeopleOptions) {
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
    /** People just added whose name looks like somebody's: the sign stands by the line too, where the operator types. */
    const alike = shallowRef<{ id: number; at: number | null }[]>([]);
    /** Pasted names past the limit: not added, kept by the line of their group to be shortened. */
    const every = kept.get(store) ?? shallowRef<LongName[]>([]);
    kept.set(store, every);
    const long = computed(() => every.value.filter((entry) => entry.group === group().id));

    /** Back into its line, else beside it: nothing typed is lost. */
    function refused(draft: PersonDraft, line: Line | null, at: number | null) {
        if (!line?.restore(draft)) lost.value = [...lost.value, { draft, at }];
    }

    /** Marks those of the answer who were not in the group before and resemble an earlier one. */
    function signs(answer: SessionGroup, before: ReadonlySet<number>, at: number | null) {
        const found = answer.persons.filter((person) => !before.has(person.id) && person.similarTo.some((other) => before.has(other)));
        if (found.length) alike.value = [...alike.value, ...found.map(({ id }) => ({ id, at }))];
    }
    const ids = (id: number) => new Set(store.get(id)?.persons.map((person) => person.id));

    async function add(draft: PersonDraft, line: Line | null, at: number | null = null) {
        decide();
        const id = group().id;
        const answer = await store.write<SessionGroup | { same: SameNameConflict }>(id, async (api) => {
            const team = await teamId(id, draft.team);
            try {
                const before = ids(id);
                const added = await api.addPeople(id, [newPerson(draft, team)]);
                signs(added, before, at);
                return added;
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
            if (!person) return;
            const taken = { ...ask, id: person.id, name: person.displayName };
            same.taken = taken;
            if (takenMs !== undefined) setTimeout(() => same.taken?.id === taken.id && (same.taken = null), takenMs);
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

    /** A pasted list; a name past the limit is not cut, it waits by the line. */
    function addLines(names: string[], team: number | string | null, at: number | null = null) {
        decide();
        const fit = names.filter((name) => name.length <= NAME_MAX);
        const over = names.filter((name) => name.length > NAME_MAX);
        if (over.length) every.value = [...every.value, ...over.map((name) => ({ group: group().id, name, team, at }))];
        if (!fit.length) return;
        const id = group().id;
        void store.write(id, async (api) => {
            const teamTo = await teamId(id, team);
            const persons = store.get(id)!.persons;
            const before = ids(id);
            const answer = await api.addPeople(
                id,
                distinctNames(
                    fit,
                    persons.map((person) => person.displayName),
                ).map((name) => ({ name, ...(teamTo !== null && { teamId: teamTo }) })),
                'new',
            );
            signs(answer, before, at);
            return answer;
        });
    }

    /** A long name shortened by the line, or given up (null). */
    function shortened(entry: LongName, name: string | null) {
        every.value = every.value.filter((other) => other !== entry);
        if (name !== null) addLines([name], entry.team, entry.at);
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
        alike,
        long,
        shortened,
        isSame,
        isAnother,
        takeBack,
    };
}

export type AddPeople = ReturnType<typeof useAddPeople>;
