// @vitest-environment happy-dom
import { newForm } from '@/game-form/testing/catalog';
import { afterEach, expect, it, vi } from 'vitest';
import { effectScope, nextTick } from 'vue';
import { GroupsApi } from './api';
import { fakeGroup, FakeGroups } from './fake';
import { useGroupStore } from './useGroupStore';
import { useHiddenGroups } from './useHiddenGroups';

vi.mock('@/includes/hub', () => ({ subscribeHub: vi.fn(() => () => {}) }));

it('names the hidden groups that are chosen or playing, and shows one on a click', async () => {
    const fake = new FakeGroups([
        fakeGroup(1, 'Testers', { resultsHidden: true }),
        fakeGroup(6, 'Birthday', { resultsHidden: true, playing: true }),
        fakeGroup(7, 'School', { resultsHidden: true }),
    ]);
    const form = newForm();
    const hidden = useHiddenGroups(useGroupStore(new GroupsApi(fake.send), ''), form);
    const names = () => hidden.groups.value.map((group) => group.name);

    await vi.waitFor(() => expect(names()).toEqual(['Birthday']));
    form.group.value = 1;
    await nextTick();
    expect(names()).toEqual(['Testers', 'Birthday']);

    hidden.show(6);
    await vi.waitFor(() => expect(names()).toEqual(['Testers']));
    expect(fake.groups.get(6)!.resultsHidden).toBe(false);
});

afterEach(() => vi.useRealTimers());

it('reads the groups again when their hiding ends, as nothing tells the page', async () => {
    vi.useFakeTimers({ now: new Date('2026-12-30T22:00:00+01:00') });
    const fake = new FakeGroups([fakeGroup(6, 'Birthday', { resultsHidden: true, playing: true })]);
    fake.hiddenUntil = Date.parse('2026-12-31T05:00:00+01:00') / 1000;
    const store = useGroupStore(new GroupsApi(fake.send), '');
    const scope = effectScope();
    const hidden = scope.run(() => useHiddenGroups(store, newForm()))!;
    await store.load(6);
    await vi.waitFor(() => expect(hidden.groups.value).toHaveLength(1));

    // What the server answers from five on
    fake.groups.get(6)!.resultsHidden = false;
    await vi.advanceTimersByTimeAsync(7 * 3_600_000 - 60_000);
    expect(store.get(6)!.resultsHidden).toBe(true);
    await vi.advanceTimersByTimeAsync(62_000);

    expect(hidden.groups.value).toEqual([]);
    expect(store.get(6)!.resultsHidden).toBe(false);
    scope.stop();
});
