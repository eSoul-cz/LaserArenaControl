// @vitest-environment happy-dom
import { useNotifications } from '@/composables/useNotifications';
import { loadTexts } from '@/copy';
import { catalog, memoryStorage, newForm } from '@/game-form/testing/catalog';
import { expect, it, vi } from 'vitest';
import { createApp, h, nextTick } from 'vue';
import { GroupsApi } from './api';
import { fakeGroup, FakeGroups, fakePerson, fakeTeam } from './fake';
import PrepareGame from './PrepareGame.vue';
import { useGroupStore } from './useGroupStore';
import { useVestPeople } from './useVestPeople';

vi.mock('@/includes/hub', () => ({ subscribeHub: vi.fn(() => () => {}) }));
// Spoken after a moment: the timer would outlive the test's page
vi.mock('@/design-system/ui/announce', async (original) => ({ ...(await original()), announce: vi.fn() }));
await loadTexts(['sessionGroups', 'shell', 'game']);

it('puts the two teams found by typing into the line, and never makes a new one', async () => {
    const fake = new FakeGroups([
        fakeGroup(1, 'Testers', {
            persons: [fakePerson(11, 'Anna', { teamId: 21 }), fakePerson(12, 'Bob', { teamId: 22 })],
            teams: [fakeTeam(21, 'Draci', 0), fakeTeam(22, 'Sovy', 1)],
        }),
    ]);
    const store = useGroupStore(new GroupsApi(fake.send), '');
    const group = (await store.load(1))!;
    const people = useVestPeople({ form: newForm(), store, vests: [], storage: memoryStorage() });
    const host = document.body.appendChild(document.createElement('div'));
    const app = createApp({ render: () => h(PrepareGame, { group, store, people, teams: [], vests: [] }) });
    app.mount(host);
    const [first, second] = host.querySelectorAll<HTMLInputElement>('[role="combobox"]');

    async function type(input: HTMLInputElement, text: string) {
        input.value = text;
        input.dispatchEvent(new Event('input'));
        await nextTick();
        input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
        input.dispatchEvent(new FocusEvent('blur'));
        await nextTick();
    }
    await type(first!, 'sov');
    await type(second!, 'Nobody');
    expect(second!.value).toBe('');
    await type(second!, 'dra');
    const submit = () => host.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }));
    // A double click
    submit();
    submit();

    await vi.waitFor(() => expect(fake.log.at(-1)).toMatchObject({ method: 'POST', url: '/groups/1/queue' }));
    expect((fake.log.at(-1)!.body!.sides as { teamId: number }[]).map((side) => side.teamId)).toEqual([22, 21]);
    // Every queued write has had its turn once a later one has
    await store.write(1, () => Promise.resolve());
    expect(fake.log.filter((request) => request.method === 'POST')).toHaveLength(1);
    app.unmount();
});

/** A class of five; Anna and Bob have played, the game on the form is typed by hand. */
async function prepare() {
    const fake = new FakeGroups([
        fakeGroup(1, 'Testers', {
            persons: [
                fakePerson(11, 'Anna', { played: 1 }),
                fakePerson(12, 'Bob', { played: 1 }),
                fakePerson(13, 'Cyril', { onTurn: true }),
                fakePerson(14, 'Dana', { onTurn: true }),
                fakePerson(15, 'Emil', { onTurn: true, paused: true }),
            ],
        }),
    ]);
    const store = useGroupStore(new GroupsApi(fake.send), '');
    await store.load(1);
    const form = newForm();
    const vests = catalog().vests.map(({ num }) => ({ num, status: 'ok' as const }));
    const people = useVestPeople({ form, store, vests, storage: memoryStorage() });
    const host = document.body.appendChild(document.createElement('div'));
    const loaded = vi.fn();
    const app = createApp({
        render: () => h(PrepareGame, { group: store.get(1)!, store, people, teams: [...catalog().teams], vests: [1, 2], onLoaded: loaded }),
    });
    app.mount(host);
    const button = (text: string) => [...host.querySelectorAll('button')].find((item) => item.textContent!.trim() === text)!;
    const tab = async (name: string) => {
        [...host.querySelectorAll<HTMLButtonElement>('[role="tab"]')].find((item) => item.textContent!.trim() === name)!.click();
        await nextTick();
    };
    const vestNames = () => form.activeVests.value.map((vest) => form.players[vest]!.name).sort();
    return { fake, store, form, host, app, button, tab, vestNames, loaded };
}

it('suggests who is next by turns and puts exactly them on the vests, as the next game in the line', async () => {
    const { fake, form, app, button, tab, vestNames, loaded } = await prepare();
    form.setName(6, 'Typed by hand');
    await tab('Střídání');

    button('Na vesty').click();
    // A double click
    button('Na vesty').click();

    await vi.waitFor(() => expect(loaded).toHaveBeenCalledOnce());
    const written = fake.log.filter((request) => request.method === 'POST');
    expect(written).toHaveLength(1);
    expect(written[0]).toMatchObject({ url: '/groups/1/queue/generate', body: { people: [13, 14], games: 1 } });
    expect(vestNames()).toEqual(['Cyril', 'Dana']);
    expect(form.lineup()?.queueItem).toBe(fake.group(1).queue[0]!.id);
    expect(useNotifications().notifications.value.at(-1)?.content).toContain('Rozepsaná hra byla přepsána');
    app.unmount();
});

it('leaves the vests alone when something was typed while the suggested game was being saved', async () => {
    const { fake, form, app, button, tab, vestNames, loaded } = await prepare();
    await tab('Střídání');

    button('Na vesty').click();
    form.setName(6, 'Meanwhile');

    await vi.waitFor(() => expect(fake.group(1).queue).toHaveLength(1));
    // What follows the answer has run by now
    await new Promise((resolve) => setTimeout(resolve));
    expect(vestNames()).toEqual(['Meanwhile']);
    expect(loaded).not.toHaveBeenCalled();
    app.unmount();
});

it('takes the people picked by hand straight onto the vests, without a game in the line', async () => {
    const { fake, form, host, app, button, tab, vestNames, loaded } = await prepare();
    await tab('Z hráčů');
    expect(button('Rovnou na vesty').disabled).toBe(true);
    host.querySelector<HTMLInputElement>('[type="checkbox"]')!.click();
    await nextTick();
    for (const box of [...host.querySelectorAll<HTMLInputElement>('li [type="checkbox"]')].slice(0, 2)) box.click();
    await nextTick();

    button('Rovnou na vesty').click();
    await nextTick();

    expect(vestNames()).toEqual(['Cyril', 'Dana']);
    expect(form.lineup()).toMatchObject({ group: 1, queueItem: null });
    expect(loaded).toHaveBeenCalledOnce();
    expect(fake.log.filter((request) => request.method !== 'GET')).toHaveLength(0);
    // The picks are done with: the next game starts from nothing
    expect(button('Rovnou na vesty').disabled).toBe(true);
    app.unmount();
});

it('says how many of a person’s games are only prepared, beside those played', async () => {
    const fake = new FakeGroups([
        fakeGroup(1, 'Testers', { persons: [fakePerson(11, 'Anna', { played: 3, queued: 2 }), fakePerson(12, 'Bob', { played: 3 })] }),
    ]);
    const store = useGroupStore(new GroupsApi(fake.send), '');
    const group = (await store.load(1))!;
    const people = useVestPeople({ form: newForm(), store, vests: [], storage: memoryStorage() });
    const host = document.body.appendChild(document.createElement('div'));
    const app = createApp({ render: () => h(PrepareGame, { group, store, people, teams: [...catalog().teams], vests: [1, 2] }) });
    app.mount(host);
    [...host.querySelectorAll<HTMLButtonElement>('[role="tab"]')].find((item) => item.textContent!.trim() === 'Z hráčů')!.click();
    await nextTick();

    // Who has less to come is the next one
    expect([...host.querySelectorAll('li')].map((row) => row.textContent!.replace(/\s+/g, ' ').trim())).toEqual([
        expect.stringMatching(/^Bob her: 3(?! \+)/),
        expect.stringMatching(/^Anna her: 3 \+ 2 připravené/),
    ]);
    app.unmount();
});
