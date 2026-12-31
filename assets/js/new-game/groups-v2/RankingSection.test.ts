// @vitest-environment happy-dom
import { langText, loadTexts } from '@/copy';
import { expect, it, vi } from 'vitest';
import { createApp, h } from 'vue';
import { GroupsApi } from './api';
import { fakeGroup, FakeGroups, fakePerson } from './fake';
import RankingSection from './RankingSection.vue';
import { useGroupStore } from './useGroupStore';
import type { VestPeople } from './useVestPeople';

vi.mock('@/design-system/ui/announce', async (original) => ({ ...(await original()), announce: vi.fn() }));
vi.mock('@/includes/hub', () => ({ subscribeHub: vi.fn(() => () => {}) }));
await loadTexts(['sessionGroups', 'setup', 'shell', 'game']);

/** The question of "Vyhlásit pořadí skupiny" while the gate's own switch hides results, or does not. */
async function question(gateHides: boolean) {
    const fake = new FakeGroups([
        fakeGroup(1, 'Testers', {
            resultsHidden: true,
            persons: [fakePerson(11, 'Anna', { played: 1 })],
            gamesPlayed: [
                {
                    code: 'g1',
                    number: 1,
                    start: null,
                    state: 'finished',
                    mode: 'Solo',
                    solo: true,
                    sides: [],
                    players: [{ vest: 1, personId: 11, name: '', color: 0, score: 100, skill: 100, position: 1 }],
                    otherGroups: [],
                },
            ],
        }),
    ]);
    fake.gateHides = gateHides;
    const store = useGroupStore(new GroupsApi(fake.send), '');
    await store.load(1);
    const host = document.body.appendChild(document.createElement('div'));
    const people = { skillOf: () => null } as unknown as VestPeople;
    const app = createApp({ render: () => h(RankingSection, { group: store.get(1)!, store, people, teams: [] }) });
    app.mount(host);
    const ask = [...host.querySelectorAll('button')].find((button) => button.textContent!.trim() === langText('sessionGroups.rank.announce'))!;
    expect(ask.disabled).toBe(false);
    ask.click();
    // The gate's switch is read before the dialog opens
    await new Promise((resolve) => setTimeout(resolve));
    const text = document.querySelector('dialog p')!.textContent!.trim();
    app.unmount();
    document.body.innerHTML = '';
    return text;
}

it('promises that the group’s results show again only while the gate’s switch does not hide them', async () => {
    expect(await question(false)).toBe(langText('sessionGroups.rank.announceHidden'));
    expect(await question(true)).toBe(langText('sessionGroups.rank.announceGate'));
});
