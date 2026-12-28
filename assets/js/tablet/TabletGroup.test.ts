// @vitest-environment happy-dom
import { resetLacEvents } from '@/composables/useLacEvents';
import { createCatalog, installCatalog, loadLocale, loadTexts } from '@/copy';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import { createApp } from 'vue';
import type { TabletGroup as Group } from './api';
import TabletGroup from './TabletGroup.vue';

vi.mock('@/includes/hub', () => ({ subscribeHub: vi.fn(() => () => {}) }));

beforeAll(async () => {
    await loadTexts(['dialogs', 'game', 'sessionGroups', 'setup', 'shell', 'tablet']);
    await loadLocale('cs_CZ');
});

const group = (): Group => ({
    id: 4,
    name: 'Oslava',
    revision: 3,
    persons: [
        {
            id: 7,
            displayName: 'Gita',
            registered: false,
            stars: null,
            preferredVest: null,
            paused: false,
            teamId: null,
            played: 0,
            queued: 0,
            playing: false,
            onTurn: false,
        },
    ],
    teams: [],
    gamesPlayed: [],
    queue: [],
    suggestion: null,
    rotation: { round: 0 },
    phone: false,
});
const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });

let unmount = () => {};
afterEach(() => {
    unmount();
    resetLacEvents();
    vi.unstubAllGlobals();
    vi.useRealTimers();
    document.body.innerHTML = '';
});

function open(answer: (method: string) => Response | Error) {
    vi.stubGlobal('fetch', (_url: string, options: RequestInit) => {
        const made = answer(options.method!);
        return made instanceof Error ? Promise.reject(made) : Promise.resolve(made);
    });
    const app = createApp(TabletGroup, {
        sent: { groupId: 4, revision: 3, token: 'token' },
        teams: [],
        vests: [1, 2, 3],
        eventsUrl: '',
        wake: 0,
    });
    installCatalog(app, createCatalog({ locale: 'cs_CZ' }));
    app.mount(document.body.appendChild(document.createElement('div')));
    unmount = () => app.unmount();
}
const text = () => document.body.textContent!;
const nameInSheet = () =>
    [...document.querySelectorAll<HTMLInputElement>('.app-person-sheet input')].find(
        (input) => input.type === 'text' && input.getAttribute('role') !== 'combobox',
    );

describe('the group on a tablet', () => {
    it('is read again when the first read failed, though nothing changed', async () => {
        vi.useFakeTimers();
        let reads = 0;
        open(() => (reads++ ? json(group()) : new TypeError('offline')));
        await vi.advanceTimersByTimeAsync(100);
        expect(text()).toContain('Tablet se připojuje');
        await vi.advanceTimersByTimeAsync(5_000);
        expect(text()).toContain('Gita');
    });

    it('keeps a person’s sheet with what was typed when the change is not taken, showing what the operator changed', async () => {
        const server = group();
        let refused = false;
        open((method) => {
            if (method === 'GET') return json(server);
            // The operator wished them a vest meanwhile
            server.persons[0]!.preferredVest = 2;
            server.revision++;
            refused = true;
            return json({ title: 'x', values: { reason: 'operator' } }, 409);
        });
        await expect.poll(() => document.querySelector('.app-person-row__name')).not.toBeNull();
        document.querySelector<HTMLButtonElement>('.app-person-row__name')!.click();
        await expect.poll(nameInSheet).toBeDefined();
        const name = nameInSheet()!;
        name.value = 'Gitka';
        name.dispatchEvent(new Event('input'));
        document.querySelector('form.app-person-sheet')!.dispatchEvent(new Event('submit', { cancelable: true }));

        await expect.poll(() => document.querySelector('.app-person-sheet [role="alert"]')?.textContent).toContain('Obsluha to mezitím změnila');
        expect(refused).toBe(true);
        expect(nameInSheet()!.value).toBe('Gitka');
        await expect.poll(() => document.querySelector<HTMLSelectElement>('.app-person-sheet__vest select')!.value).toBe('2');
    });
});
