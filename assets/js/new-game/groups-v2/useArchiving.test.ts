// @vitest-environment happy-dom
import { useNotifications } from '@/composables/useNotifications';
import { loadTexts } from '@/copy';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { effectScope } from 'vue';
import { GroupsApi } from './api';
import { fakeGroup, FakeGroups } from './fake';
import { UNDO_MS, useArchiving } from './useArchiving';
import { useGroupStore } from './useGroupStore';

vi.mock('@/includes/hub', () => ({ subscribeHub: vi.fn(() => () => {}) }));
await loadTexts(['sessionGroups', 'shell']);

beforeEach(() => void vi.useFakeTimers());
afterEach(() => void vi.useRealTimers());

function setup() {
    const fake = new FakeGroups([fakeGroup(1, 'Testers')]);
    const archived = vi.fn();
    const scope = effectScope();
    const archiving = scope.run(() => useArchiving(useGroupStore(new GroupsApi(fake.send), ''), archived))!;
    const sent = () => fake.log.filter(({ url }) => url === '/groups/1/archive').length;
    const notice = () => useNotifications().notifications.value.find((item) => item.action);
    return { archiving, archived, scope, sent, notice };
}

it('archives only when the time to take it back is over, and not at all when it was taken back', async () => {
    const { archiving, archived, scope, sent, notice } = setup();
    archiving.archive({ id: 1, name: 'Testers' }, 10);
    expect(notice()!.content).toBe('10 lidí nezaplatilo');
    await vi.advanceTimersByTimeAsync(UNDO_MS - 1);
    expect(sent()).toBe(0);
    notice()!.action!.run();
    await vi.advanceTimersByTimeAsync(UNDO_MS);
    expect([sent(), archiving.pending(1), notice()]).toEqual([0, false, undefined]);

    archiving.archive({ id: 1, name: 'Testers' }, 1);
    await vi.advanceTimersByTimeAsync(UNDO_MS);
    expect([sent(), archived.mock.calls.length, notice()]).toEqual([1, 1, undefined]);
    scope.stop();
});

it('does at once what was asked for when the page is left before the time is up', () => {
    const { archiving, scope, sent } = setup();
    archiving.archive({ id: 1, name: 'Testers' }, 2);
    window.dispatchEvent(new Event('pagehide'));
    expect(sent()).toBe(1);
    scope.stop();
});

it('still archives when the page is left while an earlier write holds the request back', async () => {
    const fake = new FakeGroups([fakeGroup(1, 'Testers')]);
    let release = () => {};
    const slow = new Promise<void>((resolve) => (release = resolve));
    const store = useGroupStore(
        new GroupsApi(async <T>(url: string, options?: Parameters<typeof fake.send>[1]) => {
            if (url === '/groups/1' && options?.method === 'PATCH') await slow;
            return fake.send<T>(url, options);
        }),
        '',
    );
    const scope = effectScope();
    const archiving = scope.run(() => useArchiving(store))!;
    const sent = () => fake.log.filter(({ url }) => url === '/groups/1/archive').length;

    void store.write(1, (api) => api.rename(1, 'Later'));
    archiving.archive({ id: 1, name: 'Testers' }, 2);
    await vi.advanceTimersByTimeAsync(UNDO_MS);
    window.dispatchEvent(new Event('pagehide'));
    expect(sent()).toBe(1);

    // The queued write does not send it a second time
    release();
    await vi.advanceTimersByTimeAsync(0);
    expect(sent()).toBe(1);
    scope.stop();
});
