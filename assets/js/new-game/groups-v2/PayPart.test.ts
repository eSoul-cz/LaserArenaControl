// @vitest-environment happy-dom
import { loadTexts } from '@/copy';
import { HttpError, type RequestOptions } from '@/utils/http';
import { expect, it, vi } from 'vitest';
import { createApp, h, nextTick, ref, shallowRef } from 'vue';
import { GroupsApi, type Send } from './api';
import { fakeGroup, FakeGroups, fakePerson } from './fake';
import PayPart from './PayPart.vue';
import { useGroupStore } from './useGroupStore';

vi.mock('@/design-system/ui/announce', async (original) => ({ ...(await original()), announce: vi.fn() }));
vi.mock('@/includes/hub', () => ({ subscribeHub: vi.fn(() => () => {}) }));
await loadTexts(['sessionGroups', 'shell', 'game']);

/** "Zpět" with one click to take back, answered by LAC with `status` and `reason`. */
async function takeBack(status: number, reason: string) {
    const fake = new FakeGroups([fakeGroup(1, 'Testers')]);
    const send = <T>(url: string, options?: RequestOptions) =>
        url === '/groups/1/payments/undo' ? Promise.reject(new HttpError(status, 'Refused', '', { values: { reason } })) : fake.send<T>(url, options);
    const store = useGroupStore(new GroupsApi(send as Send), '');
    const group = (await store.load(1))!;
    const undo = ref(['7']);
    const host = document.body.appendChild(document.createElement('div'));
    const app = createApp({
        render: () => h(PayPart, { group, store, teams: [], undo: undo.value, 'onUpdate:undo': (value: string[]) => (undo.value = value) }),
    });
    app.mount(host);
    const read = fake.log.length;
    [...host.querySelectorAll('button')].find((button) => button.textContent!.trim() === 'Zpět')!.click();
    // The refusal is shown and the group read again
    await vi.waitFor(() => expect(fake.log.length).toBeGreaterThan(read));
    await nextTick();
    app.unmount();
    return undo.value;
}

it('keeps a click that could not be taken back while a game was being saved', async () => {
    expect(await takeBack(409, 'busy')).toEqual(['7']);
});

it('drops a click LAC does not know any more, or can no longer take back whole', async () => {
    expect(await takeBack(422, 'invalid')).toEqual([]);
    expect(await takeBack(409, 'changed')).toEqual([]);
});

const game = (code: string, number: number, people: number[], state: 'finished' | 'playing' = 'finished') => ({
    code,
    number,
    start: null,
    state,
    mode: 'Team',
    solo: true,
    sides: [],
    players: people.map((personId, at) => ({ vest: at + 1, personId, name: '', color: 0 as const, score: 0, skill: null, position: null })),
    otherGroups: [],
});

/** The part over people who owe the game `g1`; payments wait for `release` while `hold` is on. */
async function part(names: string[], state: 'finished' | 'playing' = 'finished') {
    const ids = names.map((_, at) => 11 + at);
    const owed = state === 'finished' ? 1 : 0;
    const fake = new FakeGroups([
        fakeGroup(1, 'Testers', {
            persons: names.map((name, at) => fakePerson(11 + at, name, { owed, played: owed })),
            gamesPlayed: [game('g1', 1, ids, state)],
        }),
    ]);
    const server = { hold: false, fail: false, waiting: [] as (() => void)[] };
    const send = async <T>(url: string, options?: RequestOptions) => {
        if (url === '/groups/1/payments') {
            if (server.hold) await new Promise<void>((resolve) => server.waiting.push(resolve));
            if (server.fail) throw new HttpError(500, 'Down', '', {});
        }
        return fake.send<T>(url, options);
    };
    const store = useGroupStore(new GroupsApi(send as Send), '');
    await store.load(1);
    const undo = shallowRef<string[]>([]);
    const host = document.body.appendChild(document.createElement('div'));
    const app = createApp({
        render: () =>
            h(PayPart, { group: store.get(1)!, store, teams: [], undo: undo.value, 'onUpdate:undo': (value: string[]) => (undo.value = value) }),
    });
    app.mount(host);
    const settle = async () => {
        await new Promise((resolve) => setTimeout(resolve));
        await nextTick();
    };
    const release = async () => {
        server.hold = false;
        server.waiting.splice(0).forEach((resolve) => resolve());
        await settle();
    };
    const button = (text: string) => [...host.querySelectorAll('button')].find((item) => item.textContent!.trim() === text)!;
    const box = (name: string) => host.querySelector<HTMLInputElement>(`input[aria-label="${name}, hra 1"]`)!;
    const row = (name: string) =>
        [...host.querySelectorAll('tr[data-person]')].find((item) => item.querySelector('th')!.textContent!.trim() === name)!;
    const paid = () => fake.group(1).payments.map((payment) => fake.group(1).persons.find((person) => person.id === payment.personId)!.name);
    const click = async (element: HTMLElement) => {
        element.click();
        await settle();
    };
    return { fake, server, store, host, button, box, row, paid, click, settle, release, unmount: () => app.unmount() };
}

it('takes back the payment asked for last, also while it is not answered yet', async () => {
    const { server, box, paid, click, button, release, host, unmount } = await part(['Anna', 'Borek']);
    await click(box('Anna'));
    expect(host.querySelector('.app-group-pay__last')!.textContent).toContain('Anna');

    server.hold = true;
    await click(box('Borek'));
    await click(button('Zpět'));
    await release();

    expect(paid()).toEqual(['Anna']);
    unmount();
});

it('takes nothing back for a payment that then fails', async () => {
    const { server, box, paid, click, button, release, unmount } = await part(['Anna', 'Borek']);
    await click(box('Anna'));

    server.hold = server.fail = true;
    await click(box('Borek'));
    await click(button('Zpět'));
    await release();

    expect(paid()).toEqual(['Anna']);
    unmount();
});

it('keeps no step for a second click that changed nothing', async () => {
    const { server, paid, click, button, release, unmount } = await part(['Anna']);
    server.hold = true;
    await click(button('Zaplatil vše'));
    await click(button('Zaplatil vše'));
    await release();

    await click(button('Zpět'));

    expect(paid()).toEqual([]);
    unmount();
});

it('leaves the box empty when the payment failed', async () => {
    const { server, box, click, unmount } = await part(['Anna']);
    server.fail = true;

    await click(box('Anna'));

    expect(box('Anna').checked).toBe(false);
    unmount();
});

it('does not call somebody in the first, running game paid up', async () => {
    const { row, host, unmount } = await part(['Anna'], 'playing');

    expect(row('Anna').textContent).not.toContain('Zaplaceno');
    expect(row('Anna').textContent).toContain('nedohrál');
    expect([...host.querySelectorAll('.app-pay-table__section')].map((item) => item.textContent)).toEqual(['Ještě nedohráli žádnou hru (1)']);
    unmount();
});

it('pays by Enter the person chosen, however the list is sorted again meanwhile', async () => {
    const { fake, store, host, paid, settle, unmount } = await part(['Jan A', 'Jan B', 'Jan C']);
    const field = host.querySelector<HTMLInputElement>('.app-group-pay__bar input')!;
    const key = (name: string) => field.dispatchEvent(new KeyboardEvent('keydown', { key: name, bubbles: true }));
    field.value = 'jan';
    field.dispatchEvent(new Event('input'));
    await settle();
    key('ArrowDown');

    // Another window pays the first one: the ones who owe go first
    fake.change(1, (group) => {
        group.payments.push({ personId: 11, code: 'g1' });
        group.persons[0]!.owed = 0;
    });
    await store.load(1);
    await settle();
    key('Enter');
    await settle();

    expect(paid()).toEqual(['Jan A', 'Jan B']);
    unmount();
});

it('keeps rows and columns in their places until it is sorted again', async () => {
    const game = (code: string, number: number, people: number[]) => ({
        code,
        number,
        start: null,
        state: 'finished' as const,
        mode: 'Solo',
        solo: true,
        sides: [],
        players: people.map((personId, vest) => ({
            vest: vest + 1,
            personId,
            name: '',
            color: 0 as const,
            score: 0,
            skill: null,
            position: null,
        })),
        otherGroups: [],
    });
    const fake = new FakeGroups([
        fakeGroup(1, 'Testers', {
            persons: ['Anna', 'Bob', 'Cyril'].map((name, at) => fakePerson(at + 1, name, { owed: 1, played: 1 })),
            gamesPlayed: [game('g1', 1, [1, 2, 3])],
        }),
    ]);
    const store = useGroupStore(new GroupsApi(fake.send), '');
    await store.load(1);
    const host = document.body.appendChild(document.createElement('div'));
    const app = createApp({ render: () => h(PayPart, { group: store.get(1)!, store, teams: [], undo: [] }) });
    app.mount(host);
    const rows = () => [...host.querySelectorAll('tr[data-person]')].map((row) => row.querySelector('th')!.textContent!.trim());
    const columns = () => [...host.querySelectorAll('thead .app-pay-table__cell button')].map((button) => button.textContent!.trim());

    // Another window: Anna pays, an earlier game is given to the group and a newcomer arrives
    store.apply(
        fake.change(1, (group) => {
            group.payments.push({ personId: 1, code: 'g1' });
            group.persons[0]!.owed = 0;
            group.gamesPlayed = [game('g0', 1, [1, 2]), { ...group.gamesPlayed[0]!, number: 2 }];
            group.persons.push(fakePerson(4, 'Aaron'));
        }),
    );
    await nextTick();

    expect(rows()).toEqual(['Anna', 'Bob', 'Cyril', 'Aaron']);
    expect(columns()).toEqual(['Hra 2', 'Hra 1']);

    [...host.querySelectorAll('button')].find((button) => button.textContent!.trim() === 'Nezaplacené první')!.click();
    await nextTick();

    expect(columns()).toEqual(['Hra 1', 'Hra 2']);
    expect(rows()).toEqual(['Bob', 'Cyril', 'Anna', 'Aaron']);
    app.unmount();
});

it('pays by Enter the name typed, else who still owes, else who was there already', async () => {
    const { fake, store, host, paid, settle, unmount } = await part(['Evan', 'Jan A', 'Jan B']);
    const field = host.querySelector<HTMLInputElement>('.app-group-pay__bar input')!;
    const pay = async (text: string) => {
        field.value = text;
        field.dispatchEvent(new Event('input'));
        await settle();
        field.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
        await settle();
    };

    // The second "jan" is the one who still owes, not the one paid by the first
    await pay('jan');
    await pay('jan');
    expect(paid()).toEqual(['Jan A', 'Jan B']);

    // Eva came after the part was opened: her whole name still beats the start of Evan's
    store.apply(
        fake.change(1, (group) => {
            group.persons.push(fakePerson(20, 'Eva', { owed: 1, played: 1 }));
            group.gamesPlayed[0]!.players.push({ vest: 4, personId: 20, name: '', color: 0, score: 0, skill: null, position: null });
        }),
    );
    await settle();
    await pay('eva');
    expect(paid()).toEqual(['Jan A', 'Jan B', 'Eva']);
    unmount();
});
