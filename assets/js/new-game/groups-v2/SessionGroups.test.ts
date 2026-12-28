// @vitest-environment happy-dom
import { loadTexts } from '@/copy';
import { memoryStorage, newForm } from '@/game-form/testing/catalog';
import { HttpError, type RequestOptions } from '@/utils/http';
import { expect, it, vi } from 'vitest';
import { createApp, h, ref } from 'vue';
import { GroupsApi, type Send } from './api';
import { FakeGroups } from './fake';
import SessionGroups from './SessionGroups.vue';
import { useGroupStore } from './useGroupStore';
import { useVestPeople } from './useVestPeople';

vi.mock('@/includes/hub', () => ({ subscribeHub: vi.fn(() => () => {}) }));
await loadTexts(['sessionGroups', 'shell']);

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
            url === '/groups/running?system=2' ? Promise.resolve({ code: 'evo6-playing', group } as T) : fake.send<T>(url, options);
        const store = useGroupStore(new GroupsApi(send as Send), '');
        const form = newForm();
        const people = useVestPeople({ form, store, vests: [], storage: memoryStorage() });
        const host = document.body.appendChild(document.createElement('div'));
        const app = createApp({
            render: () => h(SessionGroups, { open: true, system: 2, store, people, form, teams: [], vests: [], group: null }),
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
