// @vitest-environment happy-dom
import { resetLacEvents } from '@/composables/useLacEvents';
import { useNotifications } from '@/composables/useNotifications';
import { loadTexts } from '@/copy';
import { subscribeHub } from '@/includes/hub';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { GroupsApi, sameNameConflict } from './api';
import { fakeGroup, FakeGroups, fakePerson } from './fake';
import { distinctNames } from './people';
import { useGroupStore } from './useGroupStore';

vi.mock('@/includes/hub', () => ({ subscribeHub: vi.fn(() => () => {}) }));
await loadTexts(['shell']);

afterEach(() => {
    resetLacEvents();
    vi.mocked(subscribeHub).mockClear();
    for (const note of useNotifications().notifications.value) useNotifications().dismiss(note.id);
});

const server = () => new FakeGroups([fakeGroup(1, 'Testers', { persons: [fakePerson(11, 'Anna')] })]);
const hub = () => vi.mocked(subscribeHub).mock.calls[0]![1];
const event = (revision: number) => hub().message({ type: 'groups', data: { id: 1, revision }, time: 0 });

describe('the groups the page has read', () => {
    it('reads a group again when another window wrote it, and only then', async () => {
        const fake = server();
        const store = useGroupStore(new GroupsApi(fake.send), '/hub');
        await store.load(1);
        const reads = () => fake.log.filter((request) => request.url === '/groups/1').length;

        event(1);
        expect(reads()).toBe(1);

        fake.change(1, (group) => (group.name = 'Renamed'));
        event(2);
        await vi.waitFor(() => expect(store.get(1)!.name).toBe('Renamed'));
    });

    it('an older answer arriving late does not take a newer one back', async () => {
        const fake = server();
        const store = useGroupStore(new GroupsApi(fake.send), '');
        await store.load(1);
        const old = structuredClone(store.get(1)!);
        await store.write(1, (api) => api.rename(1, 'New'));

        store.apply(old);

        expect(store.get(1)!.name).toBe('New');
    });

    it('a refused write says why and shows what the server holds', async () => {
        const fake = server();
        const store = useGroupStore(new GroupsApi(fake.send), '');
        await store.load(1);
        fake.change(1, (group) => (group.name = 'Theirs'));

        const answer = await store.write(1, () => Promise.reject(new Error('refused')));

        expect(answer).toBeUndefined();
        expect(useNotifications().notifications.value).not.toHaveLength(0);
        expect(store.get(1)!.name).toBe('Theirs');
    });

    it('knows the conflict of an equal name', async () => {
        const fake = server();
        const conflict = await new GroupsApi(fake.send).addPeople(1, [{ name: 'ánna' }]).then(
            () => null,
            (error: unknown) => sameNameConflict(error),
        );

        expect(conflict).toEqual({ existing: [11], suggestion: 'ánna 2' });
    });
});

describe('pasted names', () => {
    it('gives each taken name its own number, within the longest name', () => {
        expect(distinctNames(['Anna', 'ANNA', 'Maximilián Dlouhý Ab'], ['anna', 'maximilian dlouhy ab'])).toEqual([
            'Anna 2',
            'ANNA 3',
            'Maximilián Dlouhý 2',
        ]);
    });
});
