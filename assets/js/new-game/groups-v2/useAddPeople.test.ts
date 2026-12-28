// @vitest-environment happy-dom
import { loadTexts } from '@/copy';
import { memoryStorage, newForm } from '@/game-form/testing/catalog';
import { expect, it, vi } from 'vitest';
import { createApp, effectScope, h, nextTick } from 'vue';
import { GroupsApi } from './api';
import { fakeGroup, FakeGroups, fakePerson } from './fake';
import PeoplePart from './PeoplePart.vue';
import { useAddPeople } from './useAddPeople';
import { useGroupStore } from './useGroupStore';
import { useVestPeople } from './useVestPeople';

vi.mock('@/includes/hub', () => ({ subscribeHub: vi.fn(() => () => {}) }));
vi.mock('@/utils/http', async (original) => ({ ...(await original()), request: vi.fn(() => Promise.resolve([])) }));
await loadTexts(['sessionGroups', 'shell', 'game', 'setup']);

it('takes the suggested second name when the next one is typed, loses nothing and takes it back', async () => {
    const fake = new FakeGroups([fakeGroup(1, 'Testers', { persons: [fakePerson(11, 'Honza')] })]);
    const store = useGroupStore(new GroupsApi(fake.send), '');
    await store.load(1);
    const people = useVestPeople({ form: newForm(), store, vests: [], storage: memoryStorage() });
    const host = document.body.appendChild(document.createElement('div'));
    const app = createApp({
        render: () => h(PeoplePart, { group: store.get(1)!, store, people, teams: [], vests: [], maxSkill: 3 }),
    });
    app.mount(host);
    const names = () => store.get(1)!.persons.map((person) => person.displayName);
    const input = () => host.querySelector<HTMLInputElement>('.app-person-add .app-player-name__input')!;
    const button = (text: string) => [...host.querySelectorAll('button')].find((item) => item.textContent!.trim() === text);
    async function type(name: string) {
        input().value = name;
        input().dispatchEvent(new Event('input'));
        await nextTick();
        input().form!.requestSubmit();
    }

    await type('Honza');
    await vi.waitFor(() => expect(button('Přidat jako Honza 2')).toBeDefined());
    expect(input().value).toBe('');
    await type('Jakub');
    await vi.waitFor(() => expect(names()).toEqual(['Honza', 'Honza 2', 'Jakub']));
    await vi.waitFor(() => expect(button('Je to ten samý')).toBeDefined());
    button('Je to ten samý')!.click();
    await vi.waitFor(() => expect(names()).toEqual(['Honza', 'Jakub']));

    // Asked and left without an answer: leaving the part takes the suggestion, so the name is not lost
    await type('Jakub');
    await vi.waitFor(() => expect(button('Přidat jako Jakub 2')).toBeDefined());
    app.unmount();
    await vi.waitFor(() => expect(names()).toEqual(['Honza', 'Jakub', 'Jakub 2']));
});

it('keeps a name that is taken when the part is left before LAC answers', async () => {
    const fake = new FakeGroups([fakeGroup(1, 'Testers', { persons: [fakePerson(11, 'Anna')] })]);
    const store = useGroupStore(new GroupsApi(fake.send), '');
    await store.load(1);
    const scope = effectScope();
    const adding = scope.run(() => useAddPeople({ group: () => store.get(1)!, store, keyOf: (team) => team.id, maxSkill: () => 3 }))!;

    void adding.add({ name: 'Anna', code: null, stars: null, preferredVest: null, team: null }, null);
    scope.stop();

    // The suggested second "Anna" is taken: nobody is left to ask
    await vi.waitFor(() => expect(fake.group(1).persons.map((person) => person.displayName)).toEqual(['Anna', 'Anna 2']));
});
