// @vitest-environment happy-dom
import { newForm } from '@/game-form/testing/catalog';
import { expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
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
