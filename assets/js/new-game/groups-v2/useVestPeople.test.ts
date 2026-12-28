// @vitest-environment happy-dom
import { useNotifications } from '@/composables/useNotifications';
import { loadTexts } from '@/copy';
import { catalog, memoryStorage, newForm } from '@/game-form/testing/catalog';
import { useSavedForm } from '@/game-form/useSavedForm';
import { describe, expect, it, vi } from 'vitest';
import { effectScope, nextTick } from 'vue';
import { GroupsApi } from './api';
import { fakeGroup, FakeGroups, fakePerson, fakeTeam } from './fake';
import { useGroupStore } from './useGroupStore';
import { useVestPeople } from './useVestPeople';

vi.mock('@/includes/hub', () => ({ subscribeHub: vi.fn(() => () => {}) }));
// Spoken after a moment: the timer would outlive the test's page
vi.mock('@/design-system/ui/announce', async (original) => ({ ...(await original()), announce: vi.fn() }));
await loadTexts(['sessionGroups']);

// The ids of the form's catalog: its select lists "Testers" (1) and "Birthday" (6).
const testers = () =>
    fakeGroup(1, 'Testers', {
        persons: [
            fakePerson(11, 'Anna', { teamId: 21 }),
            fakePerson(12, 'Bob', { teamId: 21, preferredVest: 5, stars: 5 }),
            fakePerson(13, 'Cyril', { teamId: 22, played: 2 }),
            fakePerson(14, 'Dana', { teamId: 22, paused: true }),
            fakePerson(15, 'Emil'),
        ],
        teams: [fakeTeam(21, 'Draci', 0), fakeTeam(22, 'Sovy', 0)],
    });
const birthday = () => fakeGroup(6, 'Birthday', { persons: [fakePerson(61, 'Filip')] });

async function setup(vests = catalog().vests.map(({ num }) => ({ num, status: 'ok' as 'ok' | 'broken' }))) {
    const server = new FakeGroups([testers(), birthday()]);
    const store = useGroupStore(new GroupsApi(server.send), '');
    const form = newForm();
    const people = useVestPeople({ form, store, vests, storage: memoryStorage() });
    const a = (await store.load(1))!;
    const b = (await store.load(6))!;
    const person = (id: number) => [...a.persons, ...b.persons].find((item) => item.id === id)!;
    const rows = () => Object.fromEntries(form.activeVests.value.map((vest) => [vest, form.players[vest]!.name]));
    return { server, store, form, people, a, b, person, rows };
}

describe('people of a group on the vests', () => {
    it('the first one sets the game’s group and takes the wished vest; the next one the first free', async () => {
        const { form, people, a, person, rows } = await setup();
        people.put(a, person(12));
        people.put(a, person(11));

        expect(form.group.value).toBe(1);
        expect(rows()).toEqual({ 1: 'Anna', 5: 'Bob' });
        expect(form.players[5]).toMatchObject({ personId: 12, skill: 3, team: 0 });
        expect(form.toLoadBody('load').player[5]).toMatchObject({ person: '12' });
    });

    it('keeps stars of six apart from the form’s three: stored 5 is three of three, five of six', async () => {
        const { form, people, a, person } = await setup();
        people.put(a, person(12));
        expect(form.players[5]!.skill).toBe(3);

        form.clearPlayer(5);
        form.maxSkill.value = 6;
        people.put(a, person(12));
        expect(form.players[5]!.skill).toBe(5);
    });

    it('a wish does not count when the operator switches it off', async () => {
        const { people, a, person, rows } = await setup();
        people.respect.value = false;
        people.put(a, person(12));

        expect(rows()).toEqual({ 1: 'Bob' });
    });

    it('a second click takes the person off; another name on the row is nobody of the group', async () => {
        const { form, people, a, person, rows } = await setup();
        people.toggle(a, person(11));
        people.toggle(a, person(11));
        expect(rows()).toEqual({});

        people.toggle(a, person(11));
        form.setName(1, 'Annie');
        expect(form.players[1]!.personId).toBeUndefined();
        expect(form.toLoadBody('load').player[1]).not.toHaveProperty('person');
    });

    it('asks before adding into the game of another group; adding keeps the group, switching takes it', async () => {
        const { form, people, a, b, person, rows } = await setup();
        people.put(a, person(11));

        people.put(b, person(61));
        expect(people.question.value).toMatchObject({ kind: 'group', group: 'Birthday', current: 'Testers' });
        expect(rows()).toEqual({ 1: 'Anna' });

        const ask = people.question.value as Extract<typeof people.question.value, { kind: 'group' }>;
        ask.add();
        await nextTick();
        expect(rows()).toEqual({ 1: 'Anna', 2: 'Filip' });
        expect(form.group.value).toBe(1);
        expect(people.notes.value[2]?.text).toBeTruthy();

        // Asked once: the guests of that group come in without another question.
        people.toggle(b, person(61));
        people.put(b, person(61));
        expect(people.question.value).toBeNull();
    });

    it('dismissing the question adds nobody; switching sets the other group', async () => {
        const { form, people, a, b, person, rows } = await setup();
        people.put(a, person(11));
        people.put(b, person(61));
        people.dismiss();
        expect(rows()).toEqual({ 1: 'Anna' });

        people.put(b, person(61));
        (people.question.value as Extract<typeof people.question.value, { kind: 'group' }>).switch();
        expect(form.group.value).toBe(6);
        expect(rows()).toEqual({ 1: 'Anna', 2: 'Filip' });
    });

    it('dragging a person who is on a vest onto another one moves them', async () => {
        const { people, a, person, rows } = await setup();
        people.put(a, person(11));
        people.put(a, person(11), 4);

        expect(rows()).toEqual({ 4: 'Anna' });
    });

    it('a whole team goes on in its colour, without those on a pause, and off again', async () => {
        const { form, people, a, rows } = await setup();
        people.toggleTeam(a, a.teams[1]!);
        expect(rows()).toEqual({ 1: 'Cyril' });
        expect(form.players[1]!.team).toBe(0);
        expect(form.toLoadBody('load').team[0]).toEqual({ name: 'Sovy', team: '22' });

        people.toggleTeam(a, a.teams[1]!);
        expect(rows()).toEqual({});
    });

    it('the load names the team that has at least half of a side, so that a swap reaches LAC', async () => {
        const { form, people, a, person } = await setup();
        const named = () => form.toLoadBody('load').team[0]!.team;
        const join = (id: number) => {
            people.put(a, person(id));
            form.setTeam(people.onVests.value.get(id)!, 0);
        };
        people.toggleTeam(a, a.teams[0]!);
        expect(named()).toBe('21');

        // Two of Draci, two others: still Draci.
        join(15);
        join(14);
        expect(named()).toBe('21');

        // Three others outnumber them, and no other team has half.
        form.setName(people.onVests.value.get(14)!, 'Guest');
        join(13);
        expect(named()).toBeUndefined();
    });

    it('names no team for a side two teams have half of each', async () => {
        const { form, people, a, person } = await setup();
        for (const id of [11, 13]) people.put(a, person(id));
        for (const vest of form.activeVests.value) form.setTeam(vest, 0);

        expect(form.toLoadBody('load').team[0]).not.toHaveProperty('team');
    });

    it('asks for a colour when another team on the vests wears it', async () => {
        const { form, people, a } = await setup();
        people.toggleTeam(a, a.teams[0]!);
        people.toggleTeam(a, a.teams[1]!);

        const ask = people.question.value;
        expect(ask).toMatchObject({ kind: 'colour', colours: [1, 2, 3, 4, 5, 0] });
        (ask as Extract<typeof ask, { kind: 'colour' }>).pick(2);
        expect(form.players[2]).toMatchObject({ name: 'Cyril', team: 2 });
    });

    it('asks before putting only part of a team on when vests run out; a broken vest is no vest', async () => {
        const { people, a, rows } = await setup([
            { num: 1, status: 'broken' },
            { num: 2, status: 'ok' },
        ]);
        people.toggleTeam(a, a.teams[0]!);
        const ask = people.question.value;
        expect(ask).toMatchObject({ kind: 'vests', free: 1, waiting: 2 });
        expect(rows()).toEqual({});

        (ask as Extract<typeof ask, { kind: 'vests' }>).put();
        expect(rows()).toEqual({ 2: 'Anna' });
    });

    it('a typed name of somebody who has played can be made another person of that name', async () => {
        const { form, people, server } = await setup();
        form.group.value = 1;
        form.setName(1, 'cyril');
        expect(people.notes.value[1]?.action).toBeDefined();

        people.notes.value[1]!.action!.run();
        await vi.waitFor(() => expect(form.players[1]!.personId).toBeDefined());

        expect(form.players[1]!.name).toBe('cyril 2');
        expect(server.log.at(-1)).toMatchObject({ method: 'POST', body: { sameName: 'new' } });
    });

    it('a merge moves the vest to the one who stays; a second vest of theirs is cleared', async () => {
        const { form, people, store, a, person, rows } = await setup();
        people.put(a, person(11));
        people.put(a, person(15));
        await people.merge(1, 15, 11);

        expect(rows()).toEqual({ 1: 'Anna' });
        people.put(store.get(1)!, person(13));
        await people.merge(1, 13, 12);
        expect(rows()).toEqual({ 1: 'Anna', 2: 'Bob' });
        expect(form.players[2]).toMatchObject({ personId: 12 });
    });

    it('a rename and another colour of a team reach the vests, whichever window made them', async () => {
        const { server, store, form, people, a, person, rows } = await setup();
        people.put(a, person(11));
        people.put(a, person(15));
        server.change(1, (group) => {
            group.persons.find((item) => item.id === 11)!.name = 'Anička';
            group.persons.find((item) => item.id === 15)!.code = '1-ABC12';
            group.teams.find((item) => item.id === 21)!.color = 2;
        });
        await store.load(1);
        await nextTick();

        expect(rows()).toEqual({ 1: 'Anička', 2: 'Emil' });
        expect(form.players[1]!.team).toBe(2);
        expect(form.players[2]!.code).toBe('1-ABC12');
    });

    it('a "new group" choice is no group of another game', async () => {
        const { form, people, a, person, rows } = await setup();
        form.group.value = 'new';
        people.put(a, person(11));

        expect(people.question.value).toBeNull();
        expect(form.group.value).toBe(1);
        expect(rows()).toEqual({ 1: 'Anna' });
    });

    it('with hidden teams the load names no team of a side', async () => {
        const { form, people, a, person } = await setup();
        form.modeId.value = catalog().modes.find((mode) => mode.script === 'barvicky')!.id;
        people.put(a, person(11));
        people.put(a, person(12));
        form.hiddenTeams.value = true;

        expect(Object.values(form.toLoadBody('load').team ?? {}).filter((team) => team.team !== undefined)).toEqual([]);
    });

    it('reads the group the form names without taking it over', async () => {
        const { server, form } = await setup();
        server.groups.set(7, fakeGroup(7, 'Old', {}));
        form.group.value = 7;

        await vi.waitFor(() => expect(server.log.map((request) => request.url)).toContain('/groups/7?peek=1'));
    });

    it('offers who is not on a vest and not on a pause, whose turn it is first', async () => {
        const { server, store, form, people } = await setup();
        server.change(1, (group) => (group.persons[4]!.onTurn = true));
        await store.load(1);
        form.group.value = 1;

        expect(people.offer.value.map((item) => item.displayName)).toEqual(['Emil', 'Anna', 'Bob', 'Cyril']);
    });

    it('a prepared game takes over the vests, and the load says which one it was', async () => {
        const { form, people, a, b, person, rows } = await setup();
        people.put(b, person(61));

        people.loadGame(a, {
            solo: false,
            sides: [
                { color: 0, teamId: 21, people: [11, 12] },
                { color: 1, teamId: 22, people: [13] },
            ],
            queueItem: 900,
        });

        // The other group's person is gone, the wished vest kept, each side in its colour and name.
        expect(rows()).toEqual({ 1: 'Anna', 5: 'Bob', 2: 'Cyril' });
        const body = form.toLoadBody('load');
        expect(body).toMatchObject({
            groupSelect: '1',
            groupQueue: 900,
            team: { 0: { name: 'Draci', team: '21' }, 1: { name: 'Sovy', team: '22' } },
        });

        form.group.value = 6;
        expect(form.toLoadBody('load')).not.toHaveProperty('groupQueue');
    });

    it('a side without a team does not keep a team’s name on its colour', async () => {
        const { form, people, a } = await setup();
        people.loadGame(a, { solo: false, sides: [{ color: 0, teamId: 21, people: [11] }] });
        people.loadGame(a, { solo: false, sides: [{ color: 0, teamId: null, people: [15] }] });

        expect(form.toLoadBody('load').team[0]).toEqual({ name: 'Red team' });
    });

    it('leaves a paused member of a prepared team off the vests and says so', async () => {
        const { people, a, rows } = await setup();
        people.loadGame(a, { solo: false, sides: [{ color: 1, teamId: 22, people: [13, 14] }], queueItem: 900 });

        expect(Object.values(rows())).toEqual(['Cyril']);
        expect(useNotifications().notifications.value.at(-1)?.content).toBe('Bez: Dana (pauza).');
    });

    it('reads no team into a side put together from people, also when half of it is one team', async () => {
        const { form, people, a } = await setup();
        form.group.value = 1;
        people.loadGame(a, {
            solo: false,
            sides: [
                { color: 0, teamId: null, people: [11, 12, 13, 15] },
                { color: 1, teamId: 22, people: [14] },
            ],
        });

        expect(form.toLoadBody('load').team[0]).not.toHaveProperty('team');
    });

    it('drops the prepared game once other people took over the vests', async () => {
        const { form, people, a, person } = await setup();
        people.loadGame(a, { solo: false, sides: [{ color: 0, teamId: 21, people: [11, 12] }], queueItem: 900 });

        for (const vest of form.activeVests.value) form.clearPlayer(vest);
        people.put(a, person(13));
        people.put(a, person(15));

        expect(form.toLoadBody('load')).not.toHaveProperty('groupQueue');
    });

    it('a reload keeps which prepared game is on the vests and that its side is no team', async () => {
        const storage = memoryStorage();
        const scope = effectScope();
        const page = () =>
            scope.run(() => {
                const form = newForm(catalog(), storage);
                useSavedForm(form, storage, vi.fn()).restore();
                return form;
            })!;
        const { store, a } = await setup();
        const first = page();
        useVestPeople({
            form: first,
            store,
            vests: catalog().vests.map(({ num }) => ({ num, status: 'ok' as const })),
            storage: memoryStorage(),
        }).loadGame(a, {
            solo: false,
            sides: [{ color: 0, teamId: null, people: [11, 12] }],
            queueItem: 900,
        });
        await nextTick();

        const again = page();
        useVestPeople({ form: again, store, vests: catalog().vests.map(({ num }) => ({ num, status: 'ok' as const })), storage: memoryStorage() });

        expect(again.toLoadBody('load')).toMatchObject({ groupQueue: 900 });
        expect(again.toLoadBody('load').team[0]).not.toHaveProperty('team');
        scope.stop();
    });

    it('clearing the vests forgets the prepared game', async () => {
        const { form, people, a } = await setup();
        people.loadGame(a, { solo: false, sides: [{ color: 0, teamId: 21, people: [11] }], queueItem: 900 });
        await nextTick();
        form.clearPlayer(1);
        await nextTick();
        form.setName(1, 'Zed');

        expect(form.toLoadBody('load')).not.toHaveProperty('groupQueue');
    });

    it('a solo game switches to a solo mode and wears no colours', async () => {
        const server = new FakeGroups([testers()]);
        const store = useGroupStore(new GroupsApi(server.send), '');
        const form = newForm();
        const offer = catalog();
        const people = useVestPeople({
            form,
            store,
            vests: offer.vests.map(({ num }) => ({ num, status: 'ok' })),
            modes: offer.modes,
            storage: memoryStorage(),
        });
        const group = (await store.load(1))!;

        people.loadGame(group, { solo: true, sides: [{ color: 0, teamId: null, people: [11, 15] }] });

        expect(form.mode.value.type).toBe('SOLO');
        expect(form.activeVests.value).toEqual([1, 2]);
    });
});
