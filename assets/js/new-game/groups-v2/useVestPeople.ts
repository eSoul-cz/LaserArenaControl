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
    similarNames,
    type NameOption,
    type Person,
    type QueuedGame,
    type SessionGroup,
    type SessionTeam,
    type SkillLevel,
    type TeamKey,
    type Vest,
    type VestNote,
} from '@/design-system';
import { asSkill, isActive, starScale } from '@/game-form/players';
import type { GameMode, PlayerRecord } from '@/game-form/types';
import type { GameForm } from '@/game-form/useGameForm';
import {
    computed,
    getCurrentScope,
    onScopeDispose,
    ref,
    shallowReactive,
    shallowRef,
    toValue,
    watch,
    type ComputedRef,
    type MaybeRefOrGetter,
    type Ref,
    type ShallowRef,
} from 'vue';
import { refusal } from './api';
import { shownStars } from './people';
import type { GroupStore } from './useGroupStore';
import { assignVests } from './vests';

const RESPECT_KEY = 'lac-groups-respect-vest';
/** How many of the group's people a name field offers. */
const OFFERED = 6;

/** A merge of two people that can still be taken back. */
export interface Merged {
    from: string;
    into: string;
}

/** What the operator is asked before people go onto the vests. */
export type VestQuestion =
    /** The game is for another group (`current` is its name). */
    | { kind: 'group'; group: string; current: string; switch(): void; add(): void }
    | { kind: 'colour'; team: SessionTeam; colours: TeamKey[]; pick(colour: TeamKey): void }
    | { kind: 'vests'; team: SessionTeam; free: number; waiting: number; put(): void };

/** What `loadGame` can take back. */
export interface WayBack {
    /** What happened: the form was replaced, or the game went into the line as well. */
    headline: string;
    undo(): void;
}

/** A game to put into the form: a prepared one (`queueItem`) or two suggested teams. */
export interface GameToLoad {
    solo: boolean;
    sides: readonly { color: TeamKey; teamId: number | null; people: readonly number[] }[];
    queueItem?: number;
    /** The click that loads it also put it into the line: the way back takes it out again. */
    added?: boolean;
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
    /** The group's people who fit what is typed, by vest; undefined while no group with people is chosen. */
    options: ComputedRef<Record<number, NameOption[]> | undefined>;
    /** A person chosen among them for this vest. */
    pick(vest: number, id: number): void;
    /** What is typed on the vest stays: the group's person of that name or account takes it. */
    commit(vest: number): void;
    /**
     * A LaserLiga account picked for the vest. A person of the group on it keeps it, and the load stores the account with
     * them, unless they or somebody else of the group has another one: then it is another player.
     */
    pickAccount(vest: number, record: PlayerRecord): void;
    /** Two people of the group are one; the vests follow. */
    merge(groupId: number, person: number, into: number): Promise<void>;
    /** The last merge of the group, while it can be taken back. */
    merged(groupId: number): Merged | undefined;
    unmerge(groupId: number): Promise<void>;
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
    /** For a load that has to wait: answers later whether the form is still as it is now. */
    formNow(): () => boolean;
    /**
     * After `loadGame` replaced rows or a click put its game into the line: says which, and puts the form back as it was
     * before. Null once the form has changed since, or was sent to the console.
     */
    wayBack: Readonly<ShallowRef<WayBack | null>>;
    /** The form goes to the console: what was there before is history. */
    forgetWayBack(): void;
    /** The vest a person is being dragged over. */
    dropTarget: Readonly<ShallowRef<number | null>>;
    aim(vest: number | null): void;
    /** The stars a vest of the person gets: the set ones, else what their games say. */
    skillOf(group: SessionGroup, person: Person): SkillLevel;
}

/** What a row shows of its player, apart from the team colour. */
const HELD = ['name', 'code', 'personId', 'skill', 'vip', 'birthday'] as const;

/** What is typed begins the name, or one of its words. */
const begins = (name: string, typed: string) => name.startsWith(typed) || name.split(' ').some((word) => word.startsWith(typed));

export function useVestPeople({ form, store, vests, modes = [], storage = localStorage }: VestPeopleOptions): VestPeople {
    const respect = ref(storage.getItem(RESPECT_KEY) !== '0');
    watch(respect, (value) => storage.setItem(RESPECT_KEY, value ? '1' : '0'));

    const question = shallowRef<VestQuestion | null>(null);
    /** Groups whose people the operator adds to the game of another group. */
    const guests = new Set<number>();
    /** People whose name was typed on a vest, with the account the row had before them. */
    const typed = shallowReactive(new Map<number, string>());
    watch(
        form.group,
        () => {
            guests.clear();
            // Who was taken for a typed name was the other group's: the new one takes its own.
            for (const vest of form.activeVests.value) {
                const { personId, name } = form.players[vest]!;
                // The same human under the same name: what they brought stays until another one takes the row.
                if (personId !== undefined && typed.has(personId)) form.setPerson(vest, { id: undefined, name, code: typed.get(personId)! }, false);
            }
            typed.clear();
        },
        { flush: 'sync' },
    );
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

    /** The stars of a person on the form's scale; null when nothing is known about them. */
    function levelOf(group: SessionGroup, person: Person): SkillLevel | null {
        if (person.stars !== null) return asSkill(shownStars(person.stars, form.maxSkill.value) ?? undefined);
        if (person.averageSkill === null) return null;
        // Without stars set, the games say: on the scale of the group's people who played.
        const ratings = group.persons.flatMap((other) => (other.averageSkill === null ? [] : [other.averageSkill]));
        return starScale(ratings, form.maxSkill.value)(person.averageSkill);
    }

    const teamOf = (group: SessionGroup, person: Person) => group.teams.find((team) => team.id === person.teamId && !team.retired);

    function place(group: SessionGroup, person: Person, vest: number, colour: TeamKey | null): void {
        typed.delete(person.id);
        form.putPerson(vest, { id: person.id, name: person.displayName, code: person.code, skill: levelOf(group, person) ?? 1 }, colour);
    }

    /** The person takes a row that somebody typed a name on. */
    function takeRow(group: SessionGroup, person: Person, vest: number): void {
        const level = levelOf(group, person);
        form.takePerson(vest, { id: person.id, name: person.displayName, code: person.code, skill: level }, teamOf(group, person)?.color ?? null);
    }

    function commit(vest: number): void {
        const group = formGroup.value;
        const player = form.players[vest];
        if (!group || !player || player.personId !== undefined || !isActive(player)) return;
        const key = nameKey(player.name);
        const person =
            (player.code ? group.persons.find((item) => item.code === player.code) : undefined) ??
            // An account of another code is another player of that name.
            group.persons.find((item) => nameKey(item.displayName) === key && (!player.code || !item.code));
        if (!person || onVests.value.has(person.id)) return;
        typed.set(person.id, player.code);
        takeRow(group, person, vest);
    }

    function pickAccount(vest: number, record: PlayerRecord): void {
        const group = formGroup.value;
        const id = form.players[vest]?.personId;
        const person = group?.persons.find((item) => item.id === id);
        form.pickPlayer(vest, record);
        if (
            !group ||
            !person ||
            (person.code !== null && person.code !== record.code) ||
            group.persons.some((item) => item.id !== person.id && item.code === record.code)
        ) {
            commit(vest);
            return;
        }
        form.setPerson(vest, { id: person.id, name: record.nickname, code: record.code }, false);
        if (typed.has(person.id)) typed.set(person.id, record.code);
    }

    function pick(vest: number, id: number): void {
        const group = formGroup.value;
        const person = group?.persons.find((item) => item.id === id);
        if (!group || !person) return;
        const at = onVests.value.get(id);
        if (at !== undefined && at !== vest) {
            // Already on another vest: they move here with their whole row.
            form.clearPlayer(vest);
            form.swap(at, vest);
            announce(langText('sessionGroups.vests.put', { name: person.displayName, vest: String(vest) }));
            return;
        }
        typed.delete(id);
        takeRow(group, person, vest);
    }

    // A group chosen after the names were typed takes its people from them.
    watch(
        () => formGroup.value?.id,
        (id) => {
            if (id !== undefined) for (const vest of form.activeVests.value) commit(vest);
        },
    );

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
            if (vest !== undefined && colour !== null) form.setTeam(vest, colour, true);
        }
        if (colour !== null) form.setTeamName(colour, team.name);
        announce(langText('sessionGroups.vests.team', { team: team.name, vests: [...given.values()].sort((a, b) => a - b).join(', ') }));
    }

    function toggleTeam(group: SessionGroup, team: SessionTeam): void {
        if (!teamOnVests(group, team)) return adopt(group, () => putTeam(group, team));
        for (const id of team.people) take(id);
    }

    const byTurn = (a: Person, b: Person) =>
        Number(b.onTurn) - Number(a.onTurn) || a.played + a.queued - b.played - b.queued || a.displayName.localeCompare(b.displayName);

    /** Who of the game's group is not on a vest, those whose turn it is first. */
    const offer = computed(() => {
        const group = formGroup.value;
        if (!group) return [];
        return group.persons.filter((person) => !person.paused && !onVests.value.has(person.id)).sort(byTurn);
    });

    function about(person: Person): string {
        const vest = onVests.value.get(person.id);
        if (vest !== undefined) return langText('sessionGroups.name.onVest', { vest: String(vest) });
        if (person.playing) return langText('sessionGroups.name.playing');
        return person.paused ? langText('sessionGroups.name.paused') : langText('sessionGroups.name.member');
    }

    /** Names by their key, once for a read of the group. */
    const keys = computed(() => (formGroup.value?.persons ?? []).map((person) => ({ person, key: nameKey(person.displayName) })));

    const options = computed(() => {
        if (!formGroup.value) return undefined;
        const result: Record<number, NameOption[]> = {};
        for (const vest of form.activeVests.value) {
            const player = form.players[vest]!;
            const typedKey = player.personId === undefined ? nameKey(player.name) : '';
            if (!typedKey) continue;
            const fits = keys.value.filter(({ key }) => begins(key, typedKey));
            if (!fits.length) continue;
            result[vest] = fits
                .map(({ person }) => person)
                .sort(
                    (a, b) =>
                        Number(onVests.value.has(a.id)) - Number(onVests.value.has(b.id)) || Number(a.paused) - Number(b.paused) || byTurn(a, b),
                )
                .slice(0, OFFERED)
                .map((person) => ({ id: person.id, name: person.displayName, note: about(person) }));
        }
        return result;
    });

    /** Another person of a name the group already has: its own distinction, given by LAC. */
    async function other(group: SessionGroup, vest: number): Promise<void> {
        const name = form.players[vest]!.name.trim();
        const before = new Set(group.persons.map((person) => person.id));
        const answer = await store.write(group.id, (api) => api.addPeople(group.id, [{ name }], 'new'));
        const added = answer?.persons.find((person) => !before.has(person.id));
        // The row may hold somebody else by now.
        if (added && form.players[vest]!.name.trim() === name) {
            const taken = form.players[vest]!.personId;
            // Another person has another account.
            form.setPerson(vest, { id: added.id, name: added.displayName, code: '' }, true);
            if (taken !== undefined) typed.delete(taken);
        }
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
            // Who took the colour from their person still has it from them
            if (was.color !== team.color) for (const vest of vests) form.setTeam(vest, team.color, form.players[vest]!.personTeam);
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
            const known = (person: Person): VestNote => ({
                text: langText('sessionGroups.vests.known', { name: person.displayName, games: String(person.played) }),
                action: { label: langText('sessionGroups.vests.other'), run: () => void other(group!, vest) },
            });
            if (player.personId !== undefined) {
                if (!group) continue;
                const person = group.persons.find((item) => item.id === player.personId);
                if (!person) {
                    result[vest] = { text: langText('sessionGroups.vests.guest') };
                } else if (typed.has(person.id) && person.played > 0) {
                    result[vest] = known(person);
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
            if (twin !== undefined) {
                result[vest] = {
                    text: langText('sessionGroups.vests.twice', { vest: String(twin) }),
                    action: { label: langText('sessionGroups.vests.other'), run: () => void other(group, vest) },
                };
            } else if (person) {
                if (person.played > 0) result[vest] = known(person);
            } else {
                // A new name that begins exactly one person's, or is one letter from one: a quiet sign in the row.
                const free = keys.value.filter(({ person }) => !onVests.value.has(person.id));
                const begun = free.filter((item) => begins(item.key, key));
                const alike =
                    begun.length === 1
                        ? begun[0]!.person
                        : begun.length === 0
                          ? free.find(({ person }) => similarNames(player.name, person.displayName))?.person
                          : undefined;
                if (alike) {
                    result[vest] = {
                        text: langText('sessionGroups.vests.similar', { name: alike.displayName }),
                        sign: langText('sessionGroups.vests.sign', { name: alike.displayName }),
                        action: { label: langText('sessionGroups.vests.useSimilar', { name: alike.displayName }), run: () => pick(vest, alike.id) },
                    };
                }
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
            const own = group.persons.find((person) => person.id === player.personId);
            // A guest of another group says nothing about which team the side is
            if (player.personId !== undefined && !own) continue;
            const team = own?.teamId ?? null;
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

    /** Takes the last game put on the vests back off them, while the form is as that left it. */
    const wayBack = shallowRef<WayBack | null>(null);
    let forgetWayBack = () => {};
    // The message outlives the page: it must not offer a form that is gone
    if (getCurrentScope()) onScopeDispose(() => forgetWayBack());

    /** Out of the line again, unless somebody changed it or a console took it meanwhile: that is asked of LAC itself. */
    function unline(groupId: number, added: QueuedGame) {
        const held = (game: QueuedGame) => JSON.stringify([game.solo, game.sides]);
        void store.write(groupId, async (api) => {
            const group = await api.get(groupId);
            const now = group.queue.find((game) => game.id === added.id);
            return now && held(now) === held(added) ? api.unqueue(groupId, added.id) : group;
        });
    }

    /**
     * Keeps the form and what is remembered beside it; what it returns offers them back under `text`, with whatever else
     * has to be undone with them.
     */
    function beforeReplacing(): (headline: string, text: string, also?: () => void) => void {
        const restore = form.keep();
        const wasGuests = [...guests];
        const wasTyped = [...typed];
        return (headline, text, also) => {
            forgetWayBack();
            const { notify, dismiss: close } = useNotifications();
            const undo = () => {
                if (wayBack.value !== offered) return;
                forgetWayBack();
                restore();
                for (const group of wasGuests) guests.add(group);
                for (const [person, code] of wasTyped) typed.set(person, code);
                also?.();
            };
            const offered = { headline, undo };
            const message = notify({
                type: 'warning',
                content: text,
                autohide: false,
                action: { label: langText('sessionGroups.archiving.undo'), run: undo },
            });
            // Anything changed by hand, another game brought in: the kept form is no longer the one replaced
            const stop = watch(form.fingerprint, () => forgetWayBack());
            forgetWayBack = () => {
                stop();
                close(message);
                wayBack.value = null;
                forgetWayBack = () => {};
            };
            wayBack.value = offered;
        };
    }

    /** Prepared games put on the vests so far. */
    let loads = 0;

    function loadGame(group: SessionGroup, game: GameToLoad): void {
        loads++;
        const before = form.activeVests.value.map((vest) => [vest, { ...form.players[vest]! }] as const);
        const offerBack = beforeReplacing();
        const names = form.ownTeamNames();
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
        // Only what a row held can be lost: others joining, or a colour where there was none, take nothing away
        const namesNow = form.ownTeamNames();
        const lost = before.some(([vest, was]) => {
            const now = form.players[vest]!;
            if (HELD.some((field) => now[field] !== was[field])) return true;
            return was.team !== null && (now.team !== was.team || (was.team in names && namesNow[was.team] !== names[was.team]));
        });
        const added = game.added ? group.queue.find((item) => item.id === game.queueItem) : undefined;
        // What there is to take back: something typed, or the game the click put into the line
        const headline = lost ? langText('sessionGroups.vests.overwritten') : added ? langText('sessionGroups.vests.queuedSuggestion') : '';
        const said = [
            headline,
            paused.length ? langText('sessionGroups.vests.without', { names: paused.join(', ') }) : '',
            left > 0 ? langText('sessionGroups.vests.short', { count: String(left) }) : '',
        ];
        if (headline) offerBack(headline, sentences(said), added && (() => unline(group.id, added)));
        else if (said.some(Boolean)) useNotifications().notify({ type: 'warning', content: sentences(said) });
    }

    const merges = shallowReactive(new Map<number, Merged & { undo: string; restore(): void }>());

    /**
     * The row of one person becomes the other's, or leaves where the other is on a vest already: one person is on one vest.
     * What it returns undoes that.
     */
    function repoint(from: number, to: Person): () => void {
        const vest = onVests.value.get(from);
        if (vest === undefined) return () => {};
        const before = { ...form.players[vest]! };
        // Taken back only into the game it was taken from: not into a cleared form or another loaded game
        const replaced = () => `${form.cleared.value}/${loads}`;
        const then = replaced();
        if (onVests.value.has(to.id)) {
            form.clearPlayer(vest);
            announce(langText('sessionGroups.vests.taken', { name: before.name, vest: String(vest) }));
            return () => {
                if (replaced() === then && !isActive(form.players[vest]!)) form.restorePlayer(vest, before);
            };
        }
        form.setPerson(vest, { id: to.id, name: to.displayName, code: to.code ?? '' });
        return () => {
            if (replaced() === then && form.players[vest]!.personId === to.id) {
                form.setPerson(vest, { id: from, name: before.name, code: before.code });
            }
        };
    }

    async function merge(groupId: number, person: number, into: number): Promise<void> {
        const from = store.get(groupId)?.persons.find((item) => item.id === person)?.displayName ?? '';
        const answer = await store.write(groupId, (api) => api.merge(groupId, person, into));
        const stayed = answer?.persons.find((item) => item.id === into);
        if (!answer || !stayed) return;
        merges.set(groupId, { from, into: stayed.displayName, undo: answer.undo, restore: repoint(person, stayed) });
    }

    async function unmerge(groupId: number): Promise<void> {
        const last = merges.get(groupId);
        if (!last) return;
        // Once: a second click while the first runs finds nothing.
        merges.delete(groupId);
        const answer = await store.write(groupId, async (api) => {
            try {
                return await api.unmerge(groupId, last.undo);
            } catch (error) {
                // Still to be taken back after "a game is being saved" or no answer; gone only when LAC says so
                if (refusal(error) !== 'nothing-to-undo' && !merges.has(groupId)) merges.set(groupId, last);
                throw error;
            }
        });
        if (!answer) return;
        last.restore();
        announce(langText('sessionGroups.merge.undone', { name: last.from, into: last.into }));
    }

    const dropTarget = shallowRef<number | null>(null);
    const aim = (vest: number | null) => (dropTarget.value = vest);

    return {
        respect,
        question,
        dismiss,
        onVests,
        formGroup,
        offer,
        notes,
        options,
        pick,
        commit,
        pickAccount,
        merge,
        merged: (groupId) => merges.get(groupId),
        unmerge,
        put,
        toggle,
        toggleTeam,
        teamOnVests,
        loadGame,
        formNow: () => {
            const then = form.fingerprint();
            return () => form.fingerprint() === then;
        },
        wayBack,
        forgetWayBack: () => forgetWayBack(),
        dropTarget,
        aim,
        skillOf: (group, person) => levelOf(group, person) ?? 1,
    };
}
