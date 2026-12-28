/**
 * People of session groups on the vests of the new game form: one person or a whole team, the question when the game is
 * for another group, the offer of who is not on a vest yet and the notes under the rows.
 */
import { useNotifications } from '@/composables/useNotifications';
import { langText } from '@/copy';
import {
    announce,
    nameKey,
    sentences,
    type Person,
    type SessionGroup,
    type SessionTeam,
    type TeamKey,
    type Vest,
    type VestNote,
} from '@/design-system';
import { asSkill, isActive, starScale } from '@/game-form/players';
import type { GameMode } from '@/game-form/types';
import type { GameForm } from '@/game-form/useGameForm';
import { computed, ref, shallowRef, toValue, watch, type ComputedRef, type MaybeRefOrGetter, type Ref, type ShallowRef } from 'vue';
import { shownStars } from './people';
import type { GroupStore } from './useGroupStore';
import { assignVests } from './vests';

const RESPECT_KEY = 'lac-groups-respect-vest';

/** What the operator is asked before people go onto the vests. */
export type VestQuestion =
    /** The game is for another group (`current` is its name). */
    | { kind: 'group'; group: string; current: string; switch(): void; add(): void }
    | { kind: 'colour'; team: SessionTeam; colours: TeamKey[]; pick(colour: TeamKey): void }
    | { kind: 'vests'; team: SessionTeam; free: number; waiting: number; put(): void };

/** A game to put into the form: a prepared one (`queueItem`) or two suggested teams. */
export interface GameToLoad {
    solo: boolean;
    sides: readonly { color: TeamKey; teamId: number | null; people: readonly number[] }[];
    queueItem?: number;
}

export interface VestPeopleOptions {
    form: GameForm;
    store: GroupStore;
    vests: MaybeRefOrGetter<readonly Pick<Vest, 'num' | 'status'>[]>;
    modes?: MaybeRefOrGetter<readonly Pick<GameMode, 'id' | 'type'>[]>;
    storage?: Pick<Storage, 'getItem' | 'setItem'>;
}

export interface VestPeople {
    /** "Respektovat preferenci vesty", kept in the browser. */
    respect: Ref<boolean>;
    question: Readonly<ShallowRef<VestQuestion | null>>;
    dismiss(): void;
    /** The vest of each person on one. */
    onVests: ComputedRef<Map<number, number>>;
    /** The group of the game, when it is one with people. */
    formGroup: ComputedRef<SessionGroup | undefined>;
    offer: ComputedRef<Person[]>;
    notes: ComputedRef<Record<number, VestNote>>;
    /** Onto the given vest (dragged there), or the next free one. */
    put(group: SessionGroup, person: Person, vest?: number): void;
    /** A click on a person: onto a vest, and off it. */
    toggle(group: SessionGroup, person: Person): void;
    toggleTeam(group: SessionGroup, team: SessionTeam): void;
    teamOnVests(group: SessionGroup, team: SessionTeam): boolean;
    /** Two people of the group are one; the vests follow. */
    merge(groupId: number, person: number, into: number): Promise<void>;
    /** A whole game of the group into the form, in place of who is on the vests now. */
    loadGame(group: SessionGroup, game: GameToLoad): void;
    /** The vest a person is being dragged over. */
    dropTarget: Readonly<ShallowRef<number | null>>;
    aim(vest: number | null): void;
}

export function useVestPeople({ form, store, vests, modes = [], storage = localStorage }: VestPeopleOptions): VestPeople {
    const respect = ref(storage.getItem(RESPECT_KEY) !== '0');
    watch(respect, (value) => storage.setItem(RESPECT_KEY, value ? '1' : '0'));

    const question = shallowRef<VestQuestion | null>(null);
    /** Groups whose people the operator adds to the game of another group. */
    const guests = new Set<number>();
    watch(form.group, () => guests.clear(), { flush: 'sync' });
    watch(
        () => form.activeVests.value.length,
        (count) => {
            if (count > 0) return;
            guests.clear();
            form.setLineup(null);
        },
    );

    /** The vest of each person on one. */
    const onVests = computed(() => {
        const map = new Map<number, number>();
        for (const vest of form.activeVests.value) {
            const person = form.players[vest]!.personId;
            if (person !== undefined) map.set(person, vest);
        }
        return map;
    });

    /** The group of the game, when it is one of the groups with people. */
    const formGroup = computed(() => (typeof form.group.value === 'number' ? store.get(form.group.value) : undefined));
    watch(
        form.group,
        (id) => {
            // Only read: a group is taken over when somebody opens it.
            if (typeof id === 'number' && !store.get(id)) void store.load(id, true);
        },
        { immediate: true },
    );

    function skillOf(group: SessionGroup, person: Person) {
        if (person.stars !== null || person.averageSkill === null) return asSkill(shownStars(person.stars, form.maxSkill.value) ?? undefined);
        // Without stars set, the games say: on the scale of the group's people who played.
        const ratings = group.persons.flatMap((other) => (other.averageSkill === null ? [] : [other.averageSkill]));
        return starScale(ratings, form.maxSkill.value)(person.averageSkill);
    }

    const teamOf = (group: SessionGroup, person: Person) => group.teams.find((team) => team.id === person.teamId && !team.retired);

    function place(group: SessionGroup, person: Person, vest: number, colour: TeamKey | null): void {
        form.putPerson(vest, { id: person.id, name: person.displayName, code: person.code, skill: skillOf(group, person) }, colour);
    }

    /** Runs `add` once the game is for the group, asking first when it is for another one. */
    function adopt(group: SessionGroup, add: () => void): void {
        const chosen = form.group.value;
        if (chosen === group.id || guests.has(group.id)) return add();
        if (chosen === null || chosen === 'new') {
            form.groupCreated(group.id, group.name);
            return add();
        }
        question.value = {
            kind: 'group',
            group: group.name,
            current: form.groupOptions.value.find((option) => option.id === chosen)?.name ?? form.customGroupName.value,
            switch: () => {
                question.value = null;
                form.groupCreated(group.id, group.name);
                add();
            },
            add: () => {
                question.value = null;
                guests.add(group.id);
                add();
            },
        };
    }

    const taken = () => new Set(form.activeVests.value);

    /** Onto the given vest (dragged there), or the next free one. */
    function put(group: SessionGroup, person: Person, target?: number): void {
        const at = onVests.value.get(person.id);
        if (at !== undefined) {
            // Already on: only a drag to another vest moves them, and the two trade.
            if (target !== undefined && target !== at) form.swap(at, target);
            return;
        }
        adopt(group, () => {
            const vest = target ?? assignVests([person], toValue(vests), taken(), respect.value).get(person.id);
            if (vest === undefined) return announce(langText('sessionGroups.vests.none'), true);
            const before = form.players[vest]!;
            const replaced = isActive(before) ? before.name : null;
            place(group, person, vest, teamOf(group, person)?.color ?? null);
            announce(
                replaced === null
                    ? langText('sessionGroups.vests.put', { name: person.displayName, vest: String(vest) })
                    : langText('sessionGroups.vests.replaced', { name: person.displayName, vest: String(vest), before: replaced }),
            );
        });
    }

    function take(id: number): boolean {
        const vest = onVests.value.get(id);
        if (vest === undefined) return false;
        announce(langText('sessionGroups.vests.taken', { name: form.players[vest]!.name, vest: String(vest) }));
        form.clearPlayer(vest);
        return true;
    }

    /** A click on a person: onto a vest, and off it. */
    function toggle(group: SessionGroup, person: Person): void {
        if (!take(person.id)) put(group, person);
    }

    /** Who "the whole team" is: everybody not paused themselves. */
    const members = (group: SessionGroup, team: SessionTeam) =>
        team.people.flatMap((id) => group.persons.find((person) => person.id === id && !person.paused) ?? []);

    function teamOnVests(group: SessionGroup, team: SessionTeam): boolean {
        const people = members(group, team);
        return people.length > 0 && people.every((person) => onVests.value.has(person.id));
    }

    function putTeam(group: SessionGroup, team: SessionTeam, colour?: TeamKey | null, anyway = false): void {
        const people = members(group, team).filter((person) => !onVests.value.has(person.id));
        const mine = new Set(team.people);
        if (colour === undefined) {
            colour = team.color;
            if (!form.showTeams.value) colour = null;
            else {
                const used = new Set(
                    form.activeVests.value.flatMap((vest) => {
                        const player = form.players[vest]!;
                        return player.team === null || (player.personId !== undefined && mine.has(player.personId)) ? [] : [player.team];
                    }),
                );
                const allowed = form.allowedTeams.value;
                if (used.has(colour) || !allowed.includes(colour)) {
                    const free = allowed.filter((key) => !used.has(key));
                    question.value = {
                        kind: 'colour',
                        team,
                        // The team's own colour stays a choice, also when somebody else wears it.
                        colours: allowed.includes(colour) ? [...free.filter((key) => key !== team.color), team.color] : free,
                        pick: (picked) => {
                            question.value = null;
                            putTeam(group, team, picked, anyway);
                        },
                    };
                    return;
                }
            }
        }
        const free = toValue(vests).filter((vest) => vest.status !== 'broken' && !taken().has(vest.num)).length;
        if (people.length > free && !anyway) {
            const chosen = colour;
            question.value = {
                kind: 'vests',
                team,
                free,
                waiting: people.length,
                put: () => {
                    question.value = null;
                    putTeam(group, team, chosen, true);
                },
            };
            return;
        }
        const given = assignVests(people, toValue(vests), taken(), respect.value);
        for (const person of people) {
            const vest = given.get(person.id);
            if (vest !== undefined) place(group, person, vest, colour);
        }
        // Those of the team who were on a vest before play in the same colour.
        for (const id of team.people) {
            const vest = onVests.value.get(id);
            if (vest !== undefined && colour !== null) form.setTeam(vest, colour);
        }
        if (colour !== null) form.setTeamName(colour, team.name);
        announce(langText('sessionGroups.vests.team', { team: team.name, vests: [...given.values()].sort((a, b) => a - b).join(', ') }));
    }

    function toggleTeam(group: SessionGroup, team: SessionTeam): void {
        if (!teamOnVests(group, team)) return adopt(group, () => putTeam(group, team));
        for (const id of team.people) take(id);
    }

    /** Who of the game's group is not on a vest, those whose turn it is first. */
    const offer = computed(() => {
        const group = formGroup.value;
        if (!group) return [];
        return group.persons
            .filter((person) => !person.paused && !onVests.value.has(person.id))
            .sort(
                (a, b) =>
                    Number(b.onTurn) - Number(a.onTurn) || a.played + a.queued - b.played - b.queued || a.displayName.localeCompare(b.displayName),
            );
    });

    /** Another person of a name the group already has: its own distinction, given by LAC. */
    async function other(group: SessionGroup, vest: number): Promise<void> {
        const name = form.players[vest]!.name.trim();
        const before = new Set(group.persons.map((person) => person.id));
        const answer = await store.write(group.id, (api) => api.addPeople(group.id, [{ name }], 'new'));
        const added = answer?.persons.find((person) => !before.has(person.id));
        // The row may hold somebody else by now.
        if (added && form.players[vest]!.name.trim() === name) {
            form.setPerson(vest, { id: added.id, name: added.displayName, code: added.code ?? '' });
        }
    }

    /** Two people of the group are one: the vest goes to who stays, else the next load would make the merged one again. */
    async function merge(groupId: number, person: number, into: number): Promise<void> {
        const answer = await store.write(groupId, (api) => api.merge(groupId, person, into));
        const stayed = answer?.persons.find((item) => item.id === into);
        const vest = onVests.value.get(person);
        if (!stayed || vest === undefined) return;
        // Who stays is on one vest only.
        if (onVests.value.has(into)) form.clearPlayer(vest);
        else form.setPerson(vest, { id: into, name: stayed.displayName, code: stayed.code ?? '' });
    }

    /** A rename, an account and a team's new colour or name are on the vests too, whichever window made them. */
    function follow(before: SessionGroup, group: SessionGroup): void {
        const persons = new Map(group.persons.map((person) => [person.id, person]));
        for (const was of before.persons) {
            const is = persons.get(was.id);
            const vest = onVests.value.get(was.id);
            if (!is || vest === undefined || (is.displayName === was.displayName && is.code === was.code)) continue;
            const { name, code } = form.players[vest]!;
            // What was typed over them on the vest stays.
            if (name !== was.displayName) continue;
            form.setPerson(vest, { id: is.id, name: is.displayName, code: code === (was.code ?? '') ? (is.code ?? '') : code });
        }
        for (const team of group.teams) {
            const was = before.teams.find((item) => item.id === team.id);
            if (!was || (was.color === team.color && was.name === team.name) || !form.showTeams.value) continue;
            if (!form.allowedTeams.value.includes(team.color)) continue;
            const vests = team.people.flatMap((id) => onVests.value.get(id) ?? []).filter((vest) => form.players[vest]!.team === was.color);
            if (!vests.length) continue;
            const named = form.teams.value.find((item) => item.key === was.color)?.name === was.name;
            if (was.color !== team.color) for (const vest of vests) form.setTeam(vest, team.color);
            if (!named) continue;
            if (was.color !== team.color) form.resetTeamName(was.color);
            form.setTeamName(team.color, team.name);
        }
    }
    watch(formGroup, (group, before) => {
        if (group && before?.id === group.id) follow(before, group);
    });

    const notes = computed(() => {
        const result: Record<number, VestNote> = {};
        const group = formGroup.value;
        const seen = new Map<string, number>();
        for (const vest of form.activeVests.value) {
            const player = form.players[vest]!;
            const key = nameKey(player.name);
            const twin = seen.get(key);
            seen.set(key, twin ?? vest);
            if (player.personId !== undefined) {
                if (!group) continue;
                const person = group.persons.find((item) => item.id === player.personId);
                if (!person) {
                    result[vest] = { text: langText('sessionGroups.vests.guest') };
                } else if (respect.value && person.preferredVest !== null && person.preferredVest !== vest && !taken().has(person.preferredVest)) {
                    const wished = person.preferredVest;
                    result[vest] = {
                        text: langText('sessionGroups.vests.wishes', { vest: String(wished) }),
                        action: { label: langText('sessionGroups.vests.move', { vest: String(wished) }), run: () => form.swap(vest, wished) },
                    };
                }
                continue;
            }
            if (!group) continue;
            const person = group.persons.find((item) => nameKey(item.displayName) === key);
            const different = { label: langText('sessionGroups.vests.other'), run: () => void other(group, vest) };
            if (twin !== undefined) {
                result[vest] = { text: langText('sessionGroups.vests.twice', { vest: String(twin) }), action: different };
            } else if (person && person.played > 0) {
                result[vest] = {
                    text: langText('sessionGroups.vests.known', { name: person.displayName, games: String(person.played) }),
                    action: different,
                };
            }
        }
        return result;
    });

    const dismiss = () => (question.value = null);

    /**
     * The team of a side: the one with at least half of the colour's players among its people, none when two have half
     * each. LAC then takes a swap as the team's new people. A side that was put together from people (at least half of
     * the colour still are those) is no team, whatever teams they come from: naming one would rewrite it.
     */
    const sideTeams = computed(() => {
        const group = formGroup.value;
        const result: Record<number, number> = {};
        // Hidden teams are no sides: the colours of the rows stay with nobody's team.
        if (!group || !form.showTeams.value) return result;
        const sides = new Map<TeamKey, (number | null)[]>();
        for (const vest of form.activeVests.value) {
            const player = form.players[vest]!;
            if (player.team === null) continue;
            const team = group.persons.find((person) => person.id === player.personId)?.teamId ?? null;
            const side = sides.get(player.team);
            if (side) side.push(team);
            else sides.set(player.team, [team]);
        }
        const lineup = form.lineup();
        const loose = lineup?.group === group.id ? lineup.loose : [];
        const isLoose = (colour: TeamKey) => {
            const on = form.activeVests.value.filter((vest) => form.players[vest]!.team === colour);
            return loose.some((side) => on.filter((vest) => side.includes(form.players[vest]!.personId!)).length * 2 >= on.length);
        };
        for (const [colour, players] of sides) {
            if (isLoose(colour)) continue;
            const counts = new Map<number, number>();
            for (const team of players) if (team !== null) counts.set(team, (counts.get(team) ?? 0) + 1);
            const halves = [...counts].filter(([, count]) => count * 2 >= players.length);
            if (halves.length === 1) result[colour] = halves[0]![0];
        }
        return result;
    });
    watch(sideTeams, form.setSideTeams, { immediate: true, flush: 'sync' });

    function loadGame(group: SessionGroup, game: GameToLoad): void {
        const before = form.activeVests.value.map((vest) => form.players[vest]!.personId);
        // The form becomes this group's game: nobody of another group stays.
        for (const vest of [...form.activeVests.value]) form.clearPlayer(vest);
        form.groupCreated(group.id, group.name);
        const type = game.solo ? 'SOLO' : 'TEAM';
        if (form.mode.value.type !== type) {
            const mode = toValue(modes).find((item) => item.type === type);
            if (mode) form.modeId.value = mode.id;
        }
        const sides = game.sides.map((side) => ({
            ...side,
            team: group.teams.find((team) => team.id === side.teamId),
        }));
        const wanted = sides.flatMap((side) =>
            side.people.flatMap((id) => {
                const person = group.persons.find((item) => item.id === id);
                return person ? [{ person, colour: form.showTeams.value ? side.color : null }] : [];
            }),
        );
        // Those on a pause stay out, also where the team of a prepared game brought them
        const players = wanted.filter((player) => !player.person.paused);
        const paused = wanted.flatMap((player) => (player.person.paused ? [player.person.displayName] : []));
        const given = assignVests(
            players.map((player) => player.person),
            toValue(vests),
            new Set(),
            respect.value,
        );
        for (const { person, colour } of players) {
            const vest = given.get(person.id);
            if (vest !== undefined) place(group, person, vest, colour);
        }
        // A side that is no team must not keep the name a team left on its colour.
        for (const side of sides) {
            if (side.team) form.setTeamName(side.color, side.team.name);
            else form.resetTeamName(side.color);
        }
        form.setLineup({
            group: group.id,
            queueItem: game.queueItem ?? null,
            people: [...given.keys()],
            loose: sides.flatMap((side) => (side.teamId === null ? [side.people.filter((id) => given.has(id))] : [])),
        });
        const left = players.length - given.size;
        const said = [
            before.some((id) => id === undefined || !given.has(id)) ? langText('sessionGroups.vests.overwritten') : '',
            paused.length ? langText('sessionGroups.vests.without', { names: paused.join(', ') }) : '',
            left > 0 ? langText('sessionGroups.vests.short', { count: String(left) }) : '',
        ];
        if (said.some(Boolean)) useNotifications().notify({ type: 'warning', content: sentences(said) });
    }

    const dropTarget = shallowRef<number | null>(null);
    const aim = (vest: number | null) => (dropTarget.value = vest);

    return { respect, question, dismiss, onVests, formGroup, offer, notes, put, toggle, toggleTeam, teamOnVests, merge, loadGame, dropTarget, aim };
}
