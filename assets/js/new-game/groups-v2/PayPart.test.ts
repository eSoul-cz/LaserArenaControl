// @vitest-environment happy-dom
import { loadTexts } from '@/copy';
import { HttpError, type RequestOptions } from '@/utils/http';
import { expect, it, vi } from 'vitest';
import { createApp, h, nextTick, ref } from 'vue';
import { GroupsApi, type Send } from './api';
import { fakeGroup, FakeGroups } from './fake';
import PayPart from './PayPart.vue';
import { useGroupStore } from './useGroupStore';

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
