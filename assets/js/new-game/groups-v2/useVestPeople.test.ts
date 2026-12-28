// @vitest-environment happy-dom
import { useNotifications } from '@/composables/useNotifications';
import { loadTexts } from '@/copy';
import { catalog, memoryStorage, newForm } from '@/game-form/testing/catalog';
import { useSavedForm } from '@/game-form/useSavedForm';
import { HttpError } from '@/utils/http';
import { beforeEach, describe, expect, it, vi } from 'vitest';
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
    const people = useVestPeople({ form, store, vests, modes: catalog().modes, storage: memoryStorage() });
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

    it('keeps a person on the vest an account is picked for; the load then stores it with them', async () => {
        const { form, people, a, person } = await setup();
        people.put(a, person(11));

        people.pickAccount(1, { nickname: 'Thor', code: '9-THOR1', rank: 500 });

        expect(form.players[1]).toMatchObject({ personId: 11, name: 'Thor', code: '9-THOR1', team: 0 });
        expect(form.toLoadBody('load').player[1]).toMatchObject({ person: '11', code: '9-THOR1' });
    });

    it('an account of somebody else than the vest’s person is another player; the vest keeps its colour', async () => {
        const { form, people, store, server } = await setup();
        server.change(1, (group) => (group.persons.find((item) => item.id === 11)!.code = '9-ANNA1'));
        const group = (await store.load(1))!;
        people.put(
            group,
            group.persons.find((item) => item.id === 11)!,
        );

        people.pickAccount(1, { nickname: 'Thor', code: '9-THOR1', rank: 500 });

        expect(form.players[1]).toMatchObject({ personId: undefined, name: 'Thor', code: '9-THOR1', team: 0 });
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

    it('guests of another group do not change which team a side is', async () => {
        const { server, store, form, people, a, b, person } = await setup();
        server.change(6, (group) => group.persons.push(fakePerson(62, 'Gita')));
        await store.load(6);
        people.toggleTeam(a, a.teams[0]!);
        form.clearPlayer(people.onVests.value.get(12)!);
        for (const guest of [61, 62]) {
            people.put(store.get(b.id)!, store.get(b.id)!.persons.find((item) => item.id === guest) ?? person(guest));
            if (people.question.value?.kind === 'group') people.question.value.add();
            form.setTeam(people.onVests.value.get(guest)!, 0);
        }

        // One of Draci with two guests is still Draci
        expect(form.toLoadBody('load').team[0]).toEqual({ name: 'Draci', team: '21' });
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

describe('a name typed on a vest while a group is chosen', () => {
    async function chosen() {
        const made = await setup();
        made.form.group.value = 1;
        await nextTick();
        const type = (vest: number, name: string) => made.form.setName(vest, name);
        const offered = (vest: number) => (made.people.options.value![vest] ?? []).map((option) => option.name);
        return { ...made, type, offered };
    }

    it('offers nothing of a group while none is chosen', async () => {
        const { form, people } = await setup();
        form.setName(1, 'An');

        expect(people.options.value).toBeUndefined();
    });

    it('offers the group’s people by the beginning of a word, those on turn first and those on a vest last and marked', async () => {
        const { people, a, person, type, offered } = await chosen();
        a.persons.push(fakePerson(16, 'Adam', { onTurn: true }), fakePerson(17, 'Petr Adamec'), fakePerson(18, 'Ada'));
        people.put(a, person(11));
        people.put(
            a,
            a.persons.find((item) => item.id === 18)!,
        );
        type(7, 'a');

        expect(offered(7)).toEqual(['Adam', 'Petr Adamec', 'Ada', 'Anna']);
        const notes = people.options.value![7]!.map((option) => option.note);
        expect(notes[0]).toBe('ve skupině');
        expect(notes[3]).toBe('na vestě 1');
    });

    it('takes the person of a name that is the same without accents and case, with their stars and account', async () => {
        const { form, people, a, type } = await chosen();
        Object.assign(a.persons[1]!, { code: '1-BOBBB', stars: 6 });
        form.maxSkill.value = 6;
        type(3, '  bob ');
        form.update(3, { vip: true });

        people.commit(3);

        expect(form.players[3]).toMatchObject({ name: 'Bob', personId: 12, code: '1-BOBBB', skill: 6, team: 0, vip: true });
    });

    it('keeps the stars the operator set on the row, and the team', async () => {
        const { form, people, type } = await chosen();
        type(3, 'bob');
        form.update(3, { skill: 2, team: 1 });

        people.commit(3);

        expect(form.players[3]).toMatchObject({ personId: 12, skill: 2, team: 1 });
    });

    it('leaves a new name and a second row of one name as they are', async () => {
        const { form, people, a, person, type } = await chosen();
        people.put(a, person(11));
        type(2, 'Anna');
        type(3, 'Zoe');

        people.commit(2);
        people.commit(3);

        expect(form.players[2]!.personId).toBeUndefined();
        expect(form.players[3]!.personId).toBeUndefined();
    });

    it('a chosen suggestion who is on a vest moves to this one', async () => {
        const { people, a, person, type, rows } = await chosen();
        people.put(a, person(11));
        type(4, 'An');

        people.pick(4, 11);

        expect(rows()).toEqual({ 4: 'Anna' });
    });

    it('a new name that begins exactly one person’s gets their sign in the row, one of two gets none', async () => {
        const { form, people, type, store } = await chosen();
        type(3, 'Cyr');
        people.commit(3);
        expect(people.notes.value[3]!.sign).toBe('Cyril?');
        await store.write(1, (api) => api.addPeople(1, [{ name: 'Cyrus' }]));
        expect(people.notes.value[3]).toBeUndefined();
        type(3, 'Cyri');
        people.notes.value[3]!.action!.run();

        expect(form.players[3]).toMatchObject({ name: 'Cyril', personId: 13 });
    });

    it('a similar name gets a quiet sign that takes the person when clicked', async () => {
        const { form, people, type } = await chosen();
        type(3, 'Cyrill');
        people.commit(3);
        expect(form.players[3]!.personId).toBeUndefined();

        const note = people.notes.value[3]!;
        expect(note.text).toBe('Podobné jméno: Cyril');
        note.action!.run();

        expect(form.players[3]).toMatchObject({ name: 'Cyril', personId: 13 });
    });

    it('a taken name of somebody who has played can still be somebody else', async () => {
        const { form, people, server, type } = await chosen();
        type(3, 'cyril');
        people.commit(3);

        const note = people.notes.value[3]!;
        note.action!.run();
        await vi.waitFor(() => expect(form.players[3]!.name).toBe('Cyril 2'));
        expect(server.log.at(-1)).toMatchObject({ method: 'POST', body: { sameName: 'new' } });
        expect(form.players[3]!.personId).not.toBe(13);
        expect(form.players[3]!.code).toBe('');
    });

    it('somebody else of that name keeps none of the stars and colour the first one brought', async () => {
        const { form, people, a, type } = await chosen();
        a.persons.find((person) => person.id === 13)!.stars = 5;
        type(3, 'cyril');
        people.commit(3);
        expect(form.players[3]).toMatchObject({ skill: 3, team: 0 });

        people.notes.value[3]!.action!.run();

        await vi.waitFor(() => expect(form.players[3]!.name).toBe('Cyril 2'));
        expect(form.players[3]).toMatchObject({ skill: 1, handSkill: false, team: null });
    });

    it('lets go of a taken person when another group is chosen', async () => {
        const { form, people, type } = await chosen();
        type(3, 'bob');
        people.commit(3);

        form.group.value = 6;
        await nextTick();

        expect(form.players[3]!.personId).toBeUndefined();
    });
});

describe('a merge of two people', () => {
    it('moves the vest to the one who stays, and undoing it gives the vest back', async () => {
        const { server, form, people, a, person } = await setup();
        people.put(a, person(11));

        await people.merge(1, 11, 15);
        expect(form.players[1]).toMatchObject({ personId: 15, name: 'Emil' });
        expect(people.merged(1)).toMatchObject({ from: 'Anna', into: 'Emil' });

        await people.unmerge(1);

        expect(form.players[1]).toMatchObject({ personId: 11, name: 'Anna' });
        expect(people.merged(1)).toBeUndefined();
        expect(server.log.at(-1)).toMatchObject({ method: 'POST', url: '/groups/1/merge/undo' });
    });

    it('clears the second row of one who stays, and undoing it fills it again', async () => {
        const { form, people, a, person, rows } = await setup();
        people.put(a, person(11));
        people.put(a, person(15));
        await people.merge(1, 15, 11);
        expect(rows()).toEqual({ 1: 'Anna' });

        await people.unmerge(1);
        expect(rows()).toEqual({ 1: 'Anna', 2: 'Emil' });
        expect(form.players[2]!.personId).toBe(15);
    });

    it('leaves one vest to the two who were both on one and are one person, and undoing it gives both back', async () => {
        const { form, people, a, person, rows } = await setup();
        people.put(a, person(11));
        people.put(a, person(15));
        const anna = Number(Object.entries(rows()).find(([, name]) => name === 'Anna')![0]);
        form.update(anna, { vip: true });
        const before = rows();

        await people.merge(1, 11, 15);
        expect(Object.values(rows())).toEqual(['Emil']);

        await people.unmerge(1);
        expect(rows()).toEqual(before);
        expect(form.players[anna]).toMatchObject({ personId: 11, vip: true });
    });

    it('stays to be taken back after LAC could not while a game was being saved, not once LAC has nothing to take back', async () => {
        const { store, people, a, person } = await setup();
        people.put(a, person(11));
        await people.merge(1, 11, 15);
        const refused = (reason: string) => new HttpError(409, reason, '', { values: { reason } });
        const unmerge = vi.spyOn(store.api, 'unmerge').mockRejectedValueOnce(refused('busy')).mockRejectedValueOnce(refused('nothing-to-undo'));

        await people.unmerge(1);
        expect(people.merged(1)).toMatchObject({ from: 'Anna' });

        await people.unmerge(1);
        expect(people.merged(1)).toBeUndefined();
        expect(unmerge).toHaveBeenCalledTimes(2);
    });
});

describe('the way back after a game took the place of what was typed', () => {
    const game = { solo: false, sides: [{ color: 0 as const, teamId: 21, people: [11, 12] }], queueItem: 900 };
    const lastMessage = () => useNotifications().notifications.value.at(-1);
    // The stack of messages is the application's: earlier tests left theirs in it
    beforeEach(() => {
        const { notifications, dismiss } = useNotifications();
        for (const { id } of notifications.value) dismiss(id);
    });

    it('puts the whole form back exactly as it was: names, accounts, stars, marks, teams, mode, group', async () => {
        const { form, people, a } = await setup();
        form.group.value = 6;
        form.pickPlayer(1, { nickname: 'Registered', code: '1-ABC12', rank: 400, birthdayToday: true });
        form.setName(5, 'Typed by hand');
        form.update(5, { skill: 3, team: 2, vip: true });
        form.setTeamName(2, 'Sharks');
        const snapshot = () => ({
            rows: structuredClone(Object.fromEntries(Object.entries(form.players).map(([vest, row]) => [vest, { ...row }]))),
            body: form.toLoadBody('load'),
            saved: form.toExport(),
            mode: form.modeId.value,
            group: form.group.value,
            maxSkill: form.maxSkill.value,
        });
        const before = snapshot();

        // Without teams: the mode changes too
        people.loadGame(a, { ...game, solo: true });
        expect([form.group.value, form.modeId.value]).toEqual([1, 2]);
        expect(lastMessage()).toMatchObject({ autohide: false, action: { label: 'Zpět' } });
        lastMessage()!.action!.run();

        expect(snapshot()).toEqual(before);
        expect(people.wayBack.value).toBeNull();
        expect(useNotifications().notifications.value.some((message) => message.action)).toBe(false);
    });

    it('is gone once a row changes by hand or the form goes to the console', async () => {
        const { form, people, a } = await setup();
        form.setName(3, 'Typed');
        people.loadGame(a, game);
        const offered = people.wayBack.value!.undo;
        form.setName(6, 'Somebody later');
        await nextTick();
        expect(people.wayBack.value).toBeNull();
        expect(lastMessage()?.action).toBeUndefined();
        // A button still on screen for that moment does nothing
        offered();
        expect(form.players[6]!.name).toBe('Somebody later');

        people.loadGame(a, game);
        expect(people.wayBack.value).not.toBeNull();
        people.forgetWayBack();
        expect(people.wayBack.value).toBeNull();
        expect(useNotifications().notifications.value.some((message) => message.action)).toBe(false);
    });

    it('outlives the same game loaded twice; another game offers the form as it was just before it', async () => {
        const { form, people, a, rows } = await setup();
        form.setName(3, 'Typed');
        people.loadGame(a, game);
        people.loadGame(a, game);
        await nextTick();
        people.wayBack.value!.undo();
        expect(rows()).toEqual({ 3: 'Typed' });

        people.loadGame(a, game);
        const first = rows();
        people.loadGame(a, { solo: false, sides: [{ color: 1, teamId: 22, people: [13] }] });
        await nextTick();
        people.wayBack.value!.undo();
        expect(rows()).toEqual(first);
    });

    it('says nothing and offers nothing when every row stays as it was and others only join', async () => {
        const { form, people, a, person, rows } = await setup();
        // Anna as a click on her name put her, without a colour; the game brings her one, and Bob
        form.group.value = 1;
        people.put({ ...a, teams: [] }, person(11));
        expect(rows()).toEqual({ 1: 'Anna' });

        people.loadGame(a, { solo: false, sides: [{ color: 0, teamId: 21, people: [11, 15] }] });

        expect(rows()).toEqual({ 1: 'Anna', 2: 'Emil' });
        expect(people.wayBack.value).toBeNull();
        expect(useNotifications().notifications.value).toEqual([]);
    });

    it('is gone once another prepared game is loaded, also one that leaves every row as it was', async () => {
        const { form, people, a } = await setup();
        form.setName(3, 'Typed');
        people.loadGame(a, game);
        await nextTick();

        people.loadGame(a, { ...game, queueItem: 901 });
        await nextTick();

        expect(people.wayBack.value).toBeNull();
    });

    it('is offered when the load takes away a team name typed by hand, though the rows stay', async () => {
        const { form, people, a } = await setup();
        people.loadGame(a, game);
        form.setTeamName(0, 'Sharks');
        await nextTick();

        people.loadGame(a, game);
        await nextTick();
        people.wayBack.value!.undo();

        expect(form.toLoadBody('load').team[0]).toMatchObject({ name: 'Sharks' });
    });

    it('keeps a game that stood in the line before the load there', async () => {
        const { server, store, form, people, a } = await setup();
        form.setName(3, 'Typed');
        people.loadGame(a, game);

        people.wayBack.value!.undo();
        await store.write(1, () => Promise.resolve(undefined));

        expect(server.log.filter((request) => request.method !== 'GET')).toEqual([]);
    });

    it('is not offered when nothing was typed', async () => {
        const { people, a } = await setup();
        people.loadGame(a, game);
        expect(people.wayBack.value).toBeNull();
    });
});
