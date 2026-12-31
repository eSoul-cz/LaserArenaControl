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

vi.mock('@/design-system/ui/announce', async (original) => ({ ...(await original()), announce: vi.fn() }));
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

async function peoplePart() {
    const fake = new FakeGroups([fakeGroup(1, 'Testers', { persons: [fakePerson(11, 'Adam')] })]);
    const store = useGroupStore(new GroupsApi(fake.send), '');
    await store.load(1);
    const people = useVestPeople({ form: newForm(), store, vests: [], storage: memoryStorage() });
    const host = document.body.appendChild(document.createElement('div'));
    const app = createApp({
        render: () => h(PeoplePart, { group: store.get(1)!, store, people, teams: [], vests: [], maxSkill: 3 }),
    });
    app.mount(host);
    return {
        fake,
        host,
        app,
        names: () => store.get(1)!.persons.map((person) => person.displayName),
        input: () => host.querySelector<HTMLInputElement>('.app-person-add .app-player-name__input')!,
        button: (text: string) => [...host.querySelectorAll('button')].find((item) => item.textContent!.trim() === text),
    };
}

it('keeps a pasted name past the limit by the line until it is shortened, and adds the others', async () => {
    const { host, app, names, button } = await peoplePart();
    const paste = new Event('paste', { bubbles: true, cancelable: true });
    Object.defineProperty(paste, 'clipboardData', { value: { getData: () => 'Ema\nBartoloměj Vavřinec Novotný' } });
    host.querySelector('.app-person-add__name')!.dispatchEvent(paste);

    await vi.waitFor(() => expect(names()).toEqual(['Adam', 'Ema']));
    const long = host.querySelector<HTMLInputElement>('.app-same-name input')!;
    expect(long.value).toBe('Bartoloměj Vavřinec Novotný');
    expect(long.getAttribute('aria-invalid')).toBe('true');
    long.value = 'Bartoloměj Novotný';
    long.dispatchEvent(new Event('input'));
    await nextTick();
    long.form!.requestSubmit();

    await vi.waitFor(() => expect(names()).toEqual(['Adam', 'Ema', 'Bartoloměj Novotný']));
    await vi.waitFor(() => expect(button('Zrušit')).toBeUndefined());
    app.unmount();
    host.remove();
});

it('says by the line that the name just added looks like another, without taking the focus', async () => {
    const { fake, host, app, input, button } = await peoplePart();
    input().focus();
    input().value = 'Adan';
    input().dispatchEvent(new Event('input'));
    await nextTick();
    input().form!.requestSubmit();

    await vi.waitFor(() => expect(host.querySelector('.app-same-name')!.textContent).toContain('Podobné jméno: Adam'));
    expect(document.activeElement).toBe(input());
    button('Jsou to dva lidé')!.click();
    await vi.waitFor(() => expect(host.querySelector('.app-same-name')!.textContent).not.toContain('Podobné jméno'));
    expect(fake.log.some(({ url }) => url.endsWith('/distinct'))).toBe(true);
    app.unmount();
    host.remove();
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

it('keeps pasted names past the limit with their group while the page shows another one', async () => {
    const fake = new FakeGroups([fakeGroup(1, 'Testers'), fakeGroup(2, 'Others')]);
    const store = useGroupStore(new GroupsApi(fake.send), '');
    await store.load(1);
    await store.load(2);
    /** The names waiting by the lines of a part that shows the group, mounted anew. */
    const waiting = (id: number, paste: string[] = []) => {
        const scope = effectScope();
        const adding = scope.run(() => useAddPeople({ group: () => store.get(id)!, store, keyOf: (team) => team.id, maxSkill: () => 3 }))!;
        if (paste.length) adding.addLines(paste, null);
        const names = adding.long.value.map((entry) => entry.name);
        scope.stop();
        return names;
    };
    const long = 'Bartoloměj Vavřinec Novotný';

    expect(waiting(1, [long])).toEqual([long]);
    expect(waiting(2)).toEqual([]);
    expect(waiting(1)).toEqual([long]);
});
