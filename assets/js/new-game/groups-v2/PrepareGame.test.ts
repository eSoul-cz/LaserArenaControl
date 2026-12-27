// @vitest-environment happy-dom
import { loadTexts } from '@/copy';
import { memoryStorage, newForm } from '@/game-form/testing/catalog';
import { expect, it, vi } from 'vitest';
import { createApp, h, nextTick } from 'vue';
import { GroupsApi } from './api';
import { fakeGroup, FakeGroups, fakePerson, fakeTeam } from './fake';
import PrepareGame from './PrepareGame.vue';
import { useGroupStore } from './useGroupStore';
import { useVestPeople } from './useVestPeople';

vi.mock('@/includes/hub', () => ({ subscribeHub: vi.fn(() => () => {}) }));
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
