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
// The list asks what is on the console: nothing
vi.mock('@/utils/http', async (original) => ({ ...(await original()), request: vi.fn(() => Promise.reject(new Error('none'))) }));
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
