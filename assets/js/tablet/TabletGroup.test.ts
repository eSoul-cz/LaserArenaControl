// @vitest-environment happy-dom
import { resetLacEvents } from '@/composables/useLacEvents';
import { createCatalog, installCatalog, loadLocale, loadTexts } from '@/copy';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import { createApp, h, nextTick, reactive } from 'vue';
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
            round: null,
            last: null,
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

function open(answer: (method: string) => Response | Error | Promise<Response>) {
    vi.stubGlobal('fetch', (_url: string, options: RequestInit) => {
        const made = answer(options.method!);
        return made instanceof Error ? Promise.reject(made) : Promise.resolve(made);
    });
    const props = reactive({
        sent: { groupId: 4, revision: 3, token: 'token' },
        teams: [],
        vests: [1, 2, 3],
        eventsUrl: '',
        wake: 0,
    });
    const app = createApp({ render: () => h(TabletGroup, props) });
    installCatalog(app, createCatalog({ locale: 'cs_CZ' }));
    app.mount(document.body.appendChild(document.createElement('div')));
    unmount = () => app.unmount();
    return props;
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

        await expect.poll(() => document.querySelector('.app-person-sheet [role="alert"]')?.textContent?.trim()).toBeTruthy();
        expect(refused).toBe(true);
        expect(nameInSheet()!.value).toBe('Gitka');
        await expect.poll(() => document.querySelector<HTMLSelectElement>('.app-person-sheet__vest select')!.value).toBe('2');
    });

    const alert = () => document.querySelector('.app-person-sheet [role="alert"]');
    const submit = () => document.querySelector('form.app-person-sheet')!.dispatchEvent(new Event('submit', { cancelable: true }));
    const person = (name: string) =>
        [...document.querySelectorAll<HTMLButtonElement>('.app-person-row__name')].find((button) => button.textContent!.includes(name))!;
    async function edit(name: string) {
        await expect.poll(() => person(name)).toBeDefined();
        person(name).click();
        await expect.poll(() => nameInSheet()?.value).toBe(name);
    }
    function type(value: string) {
        nameInSheet()!.value = value;
        nameInSheet()!.dispatchEvent(new Event('input'));
    }

    it('writes nothing when the team chosen in the sheet was removed meanwhile', async () => {
        const server = group();
        const team = (id: number, name: string, people: number[]) =>
            ({ id, name, color: 0, people, paused: false, retired: false, continues: null, games: 0, sort: id }) as never;
        server.teams = [team(1, 'Draci', [7]), team(2, 'Sokoli', [])];
        server.persons[0]!.teamId = 1;
        const writes: string[] = [];
        const props = open((method) => {
            if (method !== 'GET') writes.push(method);
            return json(server);
        });
        await edit('Gita');
        const field = document.querySelector<HTMLInputElement>('.app-person-sheet__team [role="combobox"]')!;
        field.click();
        await nextTick();
        [...document.querySelectorAll<HTMLElement>('.app-person-sheet__team [role="option"]')]
            .find((option) => option.textContent!.includes('Sokoli'))!
            .click();
        await nextTick();
        expect(field.value).toBe('Sokoli');
        server.teams = [server.teams[0]!];
        server.revision++;
        props.wake++;
        await new Promise((resolve) => setTimeout(resolve, 20));
        submit();

        await expect.poll(() => alert()?.textContent?.trim()).toBeTruthy();
        expect(writes).toEqual([]);
    });

    it('does not show one person’s failure in the sheet of another', async () => {
        const server = group();
        server.persons.push({ ...server.persons[0]!, id: 8, displayName: 'Hana' });
        let fail = () => {};
        const held = new Promise<Response>((resolve) => (fail = () => resolve(json({ title: 'x' }, 500))));
        open((method) => (method === 'GET' ? json(server) : held));
        await edit('Gita');
        type('Gitka');
        submit();
        document.querySelector<HTMLButtonElement>('dialog[open] .app-dialog__header button, .app-dialog__header button')!.click();
        await edit('Hana');
        fail();
        await new Promise((resolve) => setTimeout(resolve, 20));

        expect(alert()).toBeNull();
    });

    it('is read again while it is older than what was sent', async () => {
        vi.useFakeTimers();
        let reads = 0;
        const props = open(() => {
            const answer = group();
            if (reads++ > 1) {
                answer.revision = 4;
                answer.persons[0]!.displayName = 'Gitka';
            }
            return json(answer);
        });
        await vi.advanceTimersByTimeAsync(100);
        props.sent = { ...props.sent, revision: 4 };
        await vi.advanceTimersByTimeAsync(100);
        expect(text()).toContain('Gita');
        await vi.advanceTimersByTimeAsync(5_000);
        expect(text()).toContain('Gitka');
    });
});
