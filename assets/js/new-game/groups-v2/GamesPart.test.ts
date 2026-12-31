// @vitest-environment happy-dom
import { loadTexts } from '@/copy';
import { memoryStorage, newForm } from '@/game-form/testing/catalog';
import { expect, it, vi } from 'vitest';
import { createApp, h, nextTick } from 'vue';
import { GroupsApi } from './api';
import { fakeGroup, FakeGroups, fakePerson } from './fake';
import GamesPart from './GamesPart.vue';
import { useGroupStore } from './useGroupStore';
import { useVestPeople } from './useVestPeople';

vi.mock('@/design-system/ui/announce', async (original) => ({ ...(await original()), announce: vi.fn() }));
vi.mock('@/includes/hub', () => ({ subscribeHub: vi.fn(() => () => {}) }));
await loadTexts(['sessionGroups', 'setup', 'shell', 'game']);

it('offers for a result only people who are not on another vest of that game', async () => {
    const player = (vest: number, personId: number, name: string) => ({
        vest,
        personId,
        name,
        color: 0 as const,
        score: 0,
        skill: null,
        position: null,
    });
    const fake = new FakeGroups([
        fakeGroup(1, 'Testers', {
            persons: [fakePerson(11, 'Anna'), fakePerson(12, 'Bob'), fakePerson(13, 'Cyril')],
            gamesPlayed: [
                {
                    code: 'g1',
                    number: 1,
                    start: null,
                    state: 'finished',
                    mode: 'Solo',
                    solo: true,
                    sides: [],
                    players: [player(1, 11, 'Anna'), player(2, 12, 'Bob')],
                    otherGroups: [],
                },
            ],
        }),
    ]);
    const store = useGroupStore(new GroupsApi(fake.send), '');
    const group = (await store.load(1))!;
    const people = useVestPeople({ form: newForm(), store, vests: [], storage: memoryStorage() });
    const host = document.body.appendChild(document.createElement('div'));
    const app = createApp({ render: () => h(GamesPart, { group, store, people, teams: [], vests: [] }) });
    app.mount(host);

    host.querySelector<HTMLButtonElement>('button[aria-label*="Anna"]')!.click();
    await nextTick();

    expect([...document.querySelectorAll('.app-group-games__people button')].map((button) => button.textContent!.trim())).toEqual(['Cyril']);
    app.unmount();
});

it('does not swap a result with a guest, who is nobody here', async () => {
    const player = (vest: number, personId: number | null, name: string) => ({
        vest,
        personId,
        name,
        color: 0 as const,
        score: 0,
        skill: null,
        position: null,
    });
    const fake = new FakeGroups([
        fakeGroup(1, 'Testers', {
            persons: [fakePerson(11, 'Anna')],
            gamesPlayed: [
                {
                    code: 'g1',
                    number: 1,
                    start: null,
                    state: 'finished',
                    mode: 'Solo',
                    solo: true,
                    sides: [],
                    players: [player(1, 11, 'Anna'), player(2, null, 'Karel')],
                    otherGroups: [],
                },
            ],
        }),
    ]);
    const store = useGroupStore(new GroupsApi(fake.send), '');
    const group = (await store.load(1))!;
    const people = useVestPeople({ form: newForm(), store, vests: [], storage: memoryStorage() });
    const host = document.body.appendChild(document.createElement('div'));
    const app = createApp({ render: () => h(GamesPart, { group, store, people, teams: [], vests: [] }) });
    app.mount(host);

    host.querySelectorAll<HTMLInputElement>('.app-played-game__body input[type="checkbox"]').forEach((box) => box.click());
    await nextTick();
    const swap = [...host.querySelectorAll('button')].find((button) => button.textContent!.trim() === 'Prohodit vybrané dva')!;

    expect(swap.disabled).toBe(true);
    app.unmount();
});
