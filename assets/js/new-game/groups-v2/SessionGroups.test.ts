// @vitest-environment happy-dom
import { loadTexts } from '@/copy';
import { memoryStorage, newForm } from '@/game-form/testing/catalog';
import { HttpError, type RequestOptions } from '@/utils/http';
import { expect, it, vi } from 'vitest';
import { createApp, h, ref } from 'vue';
import { GroupsApi, type Send } from './api';
import { fakeGroup, FakeGroups, fakePerson } from './fake';
import SessionGroups from './SessionGroups.vue';
import { useArchiving } from './useArchiving';
import { useGroupStore } from './useGroupStore';
import { useVestPeople } from './useVestPeople';

vi.mock('@/design-system/ui/announce', async (original) => ({ ...(await original()), announce: vi.fn() }));
vi.mock('@/includes/hub', () => ({ subscribeHub: vi.fn(() => () => {}) }));
await loadTexts(['sessionGroups', 'shell', 'game', 'setup', 'dialogs']);

it('goes back to the list when the group cannot be read', async () => {
    const fake = new FakeGroups();
    // The first opening takes the group over, which LAC refuses while a game is being saved
    const send = <T>(url: string, options?: RequestOptions) =>
        url === '/groups/1'
            ? Promise.reject(new HttpError(409, 'A game is being saved', '', { values: { reason: 'busy' } }))
            : fake.send<T>(url, options);
    const store = useGroupStore(new GroupsApi(send as Send), '');
    const form = newForm();
    const people = useVestPeople({ form, store, vests: [], storage: memoryStorage() });
    const shown = ref<number | null>(1);
    const host = document.body.appendChild(document.createElement('div'));
    const app = createApp({
        render: () =>
            h(SessionGroups, {
                open: true,
                system: 1,
                store,
                people,
                archiving: useArchiving(store),
                form,
                teams: [],
                vests: [],
                group: shown.value,
                'onUpdate:group': (id: number | null) => (shown.value = id),
            }),
    });
    app.mount(host);

    await vi.waitFor(() => expect(shown.value).toBeNull());
    app.unmount();
});

it('offers a group from the running game when the system is named by its number, unless a group has the game', async () => {
    const offered = async (group: number | null) => {
        const fake = new FakeGroups();
        const send = <T>(url: string, options?: RequestOptions) =>
            url === '/groups/running?system=2' ? Promise.resolve({ code: 'evo6-playing', group, names: [] } as T) : fake.send<T>(url, options);
        const store = useGroupStore(new GroupsApi(send as Send), '');
        const form = newForm();
        const people = useVestPeople({ form, store, vests: [], storage: memoryStorage() });
        const host = document.body.appendChild(document.createElement('div'));
        const app = createApp({
            render: () =>
                h(SessionGroups, { open: true, system: 2, store, people, archiving: useArchiving(store), form, teams: [], vests: [], group: null }),
        });
        app.mount(host);
        await new Promise((resolve) => setTimeout(resolve));
        const found = [...host.querySelectorAll('button')].some((button) => button.textContent!.trim() === 'Skupina z běžící hry');
        app.unmount();
        host.remove();
        return found;
    };

    expect(await offered(null)).toBe(true);
    expect(await offered(5)).toBe(false);
});

it('while the form holds the running game there is one button, and the group gets the game and the form’s rows', async () => {
    const fake = new FakeGroups();
    const posted: unknown[] = [];
    const send = <T>(url: string, options?: RequestOptions) => {
        if (url === '/groups/running?system=2') return Promise.resolve({ code: 'evo5-playing', group: null, names: ['Ada', 'Bob'] } as T);
        if (url === '/groups' && options?.method === 'POST') {
            posted.push(options.body);
            return Promise.resolve(fakeGroup(9, 'Nová', { persons: [fakePerson(91, 'Ada'), fakePerson(92, 'Bob')] }) as T);
        }
        return fake.send<T>(url, options);
    };
    const store = useGroupStore(new GroupsApi(send as Send), '');
    const form = newForm();
    form.setName(1, 'Ada');
    form.setName(2, 'Bob');
    const people = useVestPeople({ form, store, vests: [], storage: memoryStorage() });
    const host = document.body.appendChild(document.createElement('div'));
    const app = createApp({
        render: () =>
            h(SessionGroups, {
                open: true,
                system: 2,
                store,
                people,
                archiving: useArchiving(store),
                form,
                teams: [],
                vests: [],
                // The list stays: the group that opens is not this test's matter
                group: null,
                'onUpdate:group': () => {},
            }),
    });
    app.mount(host);
    const button = (text: string) => [...host.querySelectorAll('button')].find((item) => item.textContent!.trim() === text);

    await vi.waitFor(() => expect(button('Skupina z běžící hry')).toBeDefined());
    expect(button('Skupina z této hry')).toBeUndefined();
    button('Skupina z běžící hry')!.click();

    await vi.waitFor(() => expect(form.players[2]!.personId).toBe(92));
    expect(posted).toEqual([{ fromGame: 'evo5-playing' }]);
    expect(form.group.value).toBe(9);
    app.unmount();
    host.remove();
});

it('offers both while the next game’s names are typed during a running one', async () => {
    const fake = new FakeGroups();
    const send = <T>(url: string, options?: RequestOptions) =>
        url === '/groups/running?system=2'
            ? Promise.resolve({ code: 'evo5-playing', group: null, names: ['Ada', 'Bob'] } as T)
            : fake.send<T>(url, options);
    const store = useGroupStore(new GroupsApi(send as Send), '');
    const form = newForm();
    form.setName(1, 'Cyril');
    form.setName(2, 'Dana');
    const people = useVestPeople({ form, store, vests: [], storage: memoryStorage() });
    const host = document.body.appendChild(document.createElement('div'));
    const app = createApp({
        render: () =>
            h(SessionGroups, { open: true, system: 2, store, people, archiving: useArchiving(store), form, teams: [], vests: [], group: null }),
    });
    app.mount(host);
    const texts = () => [...host.querySelectorAll('button')].map((item) => item.textContent!.trim());

    await vi.waitFor(() => expect(texts()).toContain('Skupina z běžící hry'));
    expect(texts()).toContain('Skupina z této hry');
    app.unmount();
    host.remove();
});

/** The list over the form's names; LAC has a game running with `playing` in it, or none. */
async function formPart(names: string[], playing: string[] | null) {
    const fake = new FakeGroups();
    const posted: unknown[] = [];
    const send = <T>(url: string, options?: RequestOptions) => {
        if (url === '/groups/running?system=2') return Promise.resolve({ code: playing && 'evo5-playing', group: null, names: playing ?? [] } as T);
        if (url === '/groups' && options?.method === 'POST') {
            posted.push(options.body);
            const persons = (playing ?? names).map((name, at) => fakePerson(91 + at, name));
            fake.groups.set(9, fakeGroup(9, 'Nová', { persons }));
            return Promise.resolve(structuredClone(fake.groups.get(9)) as T);
        }
        return fake.send<T>(url, options);
    };
    const store = useGroupStore(new GroupsApi(send as Send), '');
    const form = newForm();
    names.forEach((name, at) => form.setName(at + 1, name));
    const people = useVestPeople({ form, store, vests: [], storage: memoryStorage() });
    const long: number[] = [];
    const host = document.body.appendChild(document.createElement('div'));
    const app = createApp({
        render: () =>
            h(SessionGroups, {
                open: true,
                system: 2,
                store,
                people,
                archiving: useArchiving(store),
                form,
                teams: [],
                vests: [],
                group: null,
                'onUpdate:group': () => {},
                onLongName: (vest: number) => long.push(vest),
            }),
    });
    app.mount(host);
    const button = (text: string) => [...host.querySelectorAll('button')].find((item) => item.textContent!.trim() === text);
    const unmount = () => {
        app.unmount();
        host.remove();
    };
    return { fake, form, posted, long, button, unmount };
}

it('adds the rows of the form that do not play the running game as people too', async () => {
    const { fake, form, button, unmount } = await formPart(['Ada', 'Bob', 'Cyril'], ['Ada', 'Bob']);
    await vi.waitFor(() => expect(button('Skupina z běžící hry')).toBeDefined());

    button('Skupina z běžící hry')!.click();

    await vi.waitFor(() => expect(form.players[3]!.personId).toBeDefined());
    expect(fake.group(9).persons.map((person) => person.name)).toEqual(['Ada', 'Bob', 'Cyril']);
    expect(form.players[3]!.personId).toBe(fake.group(9).persons[2]!.id);
    unmount();
});

it('shows the row whose name is past the limit instead of having the whole group refused', async () => {
    const { posted, long, button, unmount } = await formPart(['Ada', 'Bartoloměj Vavřinec Novotný'], null);
    await vi.waitFor(() => expect(button('Skupina z této hry')).toBeDefined());

    button('Skupina z této hry')!.click();

    await vi.waitFor(() => expect(long).toEqual([2]));
    expect(posted).toEqual([]);
    unmount();
});

it('takes "Do archivu" back in the drawer itself, over which the toast does not reach', async () => {
    const fake = new FakeGroups([fakeGroup(4, 'Narozeniny', { persons: [fakePerson(91, 'Ada', { owed: 1, played: 1 })] })]);
    fake.tablets = [{ id: 1, name: 'U baru', groupId: 4, groupName: 'Narozeniny', online: true, lastSeen: '2026-12-28T10:00:00+01:00' }];
    const store = useGroupStore(new GroupsApi(fake.send), '');
    await store.load(4);
    const archiving = useArchiving(store);
    const form = newForm();
    const people = useVestPeople({ form, store, vests: [], storage: memoryStorage() });
    const host = document.body.appendChild(document.createElement('div'));
    const app = createApp({
        render: () => h(SessionGroups, { open: true, system: 2, store, people, archiving, form, teams: [], vests: [], group: 4 }),
    });
    app.mount(host);
    const button = (text: string) => [...host.querySelectorAll('button')].find((item) => item.textContent!.trim() === text);
    await vi.waitFor(() => expect([button('Do archivu'), button('Vzít zpět')]).not.toContain(undefined));

    button('Do archivu')!.click();
    // One way back, where the focus is: neither "Vrátit" nor the tablet's "Vzít zpět" beside it
    await vi.waitFor(() => expect(document.activeElement).toBe(button('Zpět')));
    expect([button('Vrátit'), button('Do archivu'), button('Vzít zpět')]).toEqual([undefined, undefined, undefined]);
    button('Zpět')!.click();

    await vi.waitFor(() => expect(document.activeElement).toBe(button('Do archivu')));
    expect(button('Zpět')).toBeUndefined();
    expect(archiving.pending(4)).toBe(false);
    app.unmount();
    host.remove();
});
