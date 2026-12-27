import { expect, test, type Page, type Route } from '@playwright/test';
import { existsSync, readFileSync } from 'node:fs';
import path from 'node:path';
import { expectNoAxeViolations } from '../design-system/ui/a11y-harness';

/*
 * The customers' tablet (/public/tablet) as built, with LAC's answers made here: naming, the public page while nothing is
 * sent, the group's parts for a finger at the two sizes of a tablet, the operator's version winning, and taking it back.
 */

const root = process.cwd();
const origin = 'http://lac.test';

const person = (id: number, name: string, teamId: number | null, extra: Record<string, unknown> = {}) => ({
    id,
    name,
    label: null,
    displayName: name,
    registered: false,
    stars: null,
    preferredVest: null,
    paused: false,
    teamId,
    addedBy: 'staff',
    played: 1,
    queued: 0,
    playing: false,
    onTurn: false,
    round: null,
    ...extra,
});
const team = (id: number, name: string, color: number, people: number[]) => ({
    id,
    name,
    color,
    people,
    paused: false,
    fixed: false,
    retired: false,
    continues: null,
    games: 0,
    sort: id,
});

function world() {
    const names = ['Adam', 'Bára', 'Cyril', 'Dana', 'Ema', 'Filip', 'Gita', 'Hugo'];
    const state = {
        sent: null as null | { groupId: number; revision: number; token: string },
        /** The next write is refused as changed by the operator. */
        refuse: false,
        writes: [] as { method: string; url: string; body: Record<string, unknown> | null; token: string | undefined }[],
        group: {
            id: 4,
            name: 'Kubovy narozeniny',
            state: 'active',
            revision: 3,
            games: 1,
            persons: names.map((name, i) => person(i + 1, name, i < 3 ? 11 : i < 6 ? 12 : null)),
            teams: [team(11, 'Draci', 0, [1, 2, 3]), team(12, 'Sokoli', 1, [4, 5, 6])],
            gamesPlayed: [
                {
                    code: 'abc123',
                    number: 1,
                    start: '2026-12-27T15:00:00+01:00',
                    state: 'finished',
                    mode: 'Team deathmatch',
                    solo: false,
                    sides: [
                        { color: 0, name: 'Draci', teamId: 11, score: 900, position: 1 },
                        { color: 1, name: 'Sokoli', teamId: 12, score: 700, position: 2 },
                    ],
                    players: [
                        { name: 'Adam', personId: 1, color: 0, score: 500, position: 1 },
                        { name: 'Dana', personId: 4, color: 1, score: 400, position: 2 },
                    ],
                },
            ],
            queue: [],
            suggestion: null,
            rotation: { round: 0 },
        },
    };
    return state;
}
type World = ReturnType<typeof world>;

async function open(page: Page, state: World, registered = true) {
    const manifest = JSON.parse(readFileSync(path.join(root, 'dist/vite/.vite/manifest.json'), 'utf8')) as Record<string, { file: string }>;
    const data = {
        component: 'public/Tablet',
        url: '/public/tablet',
        version: '1',
        props: {
            vests: [1, 2, 3, 4, 5, 6, 7, 8],
            teams: [
                { key: 0, color: '#d00', textColor: '#fff', defaultName: 'Červený tým' },
                { key: 1, color: '#0a7a0a', textColor: '#fff', defaultName: 'Zelený tým' },
                { key: 2, color: '#00f', textColor: '#fff', defaultName: 'Modrý tým' },
            ],
            errors: {},
            shell: {
                appName: 'LAC',
                version: 'next-0123abc (0123abcd)',
                locale: 'cs_CZ',
                theme: 'light',
                languages: [],
                menu: [],
                notices: [],
                eventsUrl: '',
                timer: { offset: 0, idleShowAfter: 30 },
            },
        },
    };
    const html = `<!DOCTYPE html><html lang="cs-CZ" data-theme="light"><head>
        <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="light">
        <title data-inertia="">LAC</title><link rel="stylesheet" href="/dist/fontawesome.css">
        ${existsSync(path.join(root, 'dist/theme.css')) ? '<link rel="stylesheet" href="/dist/theme.css">' : ''}<link rel="stylesheet" href="/dist/vite/${manifest['assets/css/app.css']!.file}"></head><body>
        <div id="app-announcer" class="visually-hidden" role="status" aria-atomic="false"></div>
        <div id="app-announcer-alert" class="visually-hidden" role="alert" aria-atomic="false"></div>
        <script data-page="app" type="application/json">${JSON.stringify(data).replaceAll('<', '\\u003C')}</script><div id="app"></div>
        <script type="module" src="/dist/vite/${manifest['assets/js/app.ts']!.file}"></script></body></html>`;

    if (registered) await page.addInitScript(() => localStorage.setItem('lac-tablet', JSON.stringify({ key: 'device-key', name: 'Herna' })));
    await page.route(`${origin}/**`, async (route: Route) => {
        const request = route.request();
        const url = new URL(request.url());
        const method = request.method();
        if (url.pathname.startsWith('/dist/') || url.pathname.startsWith('/assets/')) {
            if (url.pathname.endsWith('service-worker.js')) return route.fulfill({ status: 404, body: '' });
            return route.fulfill({ path: path.join(root, decodeURIComponent(url.pathname)) });
        }
        const body = method === 'GET' ? null : (request.postDataJSON() as Record<string, unknown> | null);
        if (method !== 'GET') state.writes.push({ method, url: url.pathname, body, token: request.headers()['x-tablet-token'] });
        if (url.pathname === '/public/tablet') return route.fulfill({ contentType: 'text/html', body: html });
        if (url.pathname === '/public') return route.fulfill({ contentType: 'text/html', body: '<!DOCTYPE html><title>Veřejná</title><h1>Veřejná stránka</h1>' });
        if (url.pathname === '/public/tablet/devices') return route.fulfill({ json: { id: 1, name: body!.name, key: 'device-key' } });
        if (url.pathname === '/public/tablet/device') return route.fulfill({ json: { id: 1, name: 'Herna', sent: state.sent } });
        if (url.pathname === '/players/public/find') return route.fulfill({ json: [] });
        if (url.pathname.startsWith('/public/tablet/group')) {
            if (!state.sent || request.headers()['x-tablet-token'] !== state.sent.token) {
                return route.fulfill({ status: 401, json: { title: 'Tato skupina už na tabletu není.', values: { reason: 'not-sent' } } });
            }
            if (url.pathname.endsWith('/games/abc123')) {
                return route.fulfill({ json: { url: `${origin}/liga/g/abc123`, qr: '<svg viewBox="0 0 1 1"><path d="M0 0h1v1H0z"/></svg>' } });
            }
            if (method !== 'GET' && state.refuse) {
                return route.fulfill({ status: 409, json: { title: 'x', values: { reason: 'operator' } } });
            }
            if (method !== 'GET') state.group.revision++;
            return route.fulfill({ json: state.group });
        }
        if (url.pathname.startsWith('/liga/')) return route.fulfill({ contentType: 'text/html', body: '<!DOCTYPE html><title>Liga</title><p>LaserLiga</p>' });
        return route.fulfill({ status: 404, body: '' });
    });
    await page.goto(`${origin}/public/tablet`);
}

const send = (state: World) => (state.sent = { groupId: 4, revision: state.group.revision, token: 'token-1' });
/** The tablet wakes up: it asks LAC again at once. */
const wake = (page: Page) => page.evaluate(() => window.dispatchEvent(new Event('online')));
const part = (page: Page, name: string) => page.getByRole('navigation', { name: 'Části stránky' }).getByRole('button', { name });

/** Everything that can be tapped and is seen is at least 44 px high; the vest rows' own look aside, nothing is excused. */
const smallTargets = (page: Page) =>
    page.evaluate(() =>
        [...document.querySelectorAll<HTMLElement>('button, select, input:not([type=checkbox]):not([type=radio])')]
            .filter((element) => element.checkVisibility() && !element.closest('.visually-hidden'))
            .map((element) => ({ element, box: element.getBoundingClientRect() }))
            .filter(({ box }) => box.width > 1 && box.height < 43.5)
            .map(({ element, box }) => `${element.className || element.tagName} ${element.getAttribute('aria-label') ?? element.textContent?.trim()} ${box.height}`),
    );
const overflow = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);

test('a new tablet is named once and shows the public page while nothing is sent', async ({ page }) => {
    const state = world();
    await open(page, state, false);
    await page.getByLabel('Jméno tabletu').fill('Herna');
    await page.getByRole('button', { name: 'Uložit jméno' }).click();
    await expect(page.frameLocator('iframe').getByRole('heading', { name: 'Veřejná stránka' })).toBeVisible();
    expect(state.writes).toEqual([{ method: 'POST', url: '/public/tablet/devices', body: { name: 'Herna' }, token: undefined }]);
});

for (const viewport of [
    { width: 1024, height: 768 },
    { width: 834, height: 1112 },
]) {
    test.describe(`${viewport.width} × ${viewport.height}, by finger`, () => {
        test.use({ viewport, hasTouch: true });

        test('every part fits, has targets for a finger and no axe violations; nothing is selected by holding', async ({ page }) => {
            const state = world();
            send(state);
            await open(page, state);
            await expect(page.getByRole('button', { name: /^Adam/ })).toBeVisible();
            const selectable = await page.getByRole('button', { name: /^Adam/ }).evaluate((element) => {
                const style = getComputedStyle(element);
                return [style.userSelect, style.getPropertyValue('-webkit-user-select')];
            });
            expect(selectable).toContain('none');
            for (const name of ['Lidé', 'Týmy', 'Připravit hru', 'Výsledky']) {
                await part(page, name).click();
                await expect(page.getByRole('heading', { level: 2, name })).toBeVisible();
                expect(await overflow(page), `${name} scrolls sideways`).toBeLessThanOrEqual(0);
                expect(await smallTargets(page), `${name}: small targets`).toEqual([]);
                await expectNoAxeViolations(page, name);
            }
        });
    });
}

test.describe('on the sent group', () => {
    test.use({ viewport: { width: 1024, height: 768 }, hasTouch: true });

    test('a tap on a person changes the team, saying what was shown; the operator wins in one line', async ({ page }) => {
        const state = world();
        send(state);
        await open(page, state);
        await page.getByRole('button', { name: /^Gita/ }).click();
        const sheet = page.getByRole('dialog', { name: 'Gita' });
        await sheet.getByRole('combobox', { name: 'Tým' }).click();
        await sheet.getByRole('option', { name: 'Sokoli' }).click();
        state.refuse = true;
        await sheet.getByRole('button', { name: 'Uložit' }).click();
        await expect(page.getByText('Obsluha to mezitím změnila, platí její verze.').first()).toBeVisible();
        expect(state.writes).toEqual([
            { method: 'PATCH', url: '/public/tablet/group/people/7', body: { teamId: 12, was: { teamId: null } }, token: 'token-1' },
        ]);
    });

    test('a game is prepared from two teams into the line, never onto the console', async ({ page }) => {
        const state = world();
        send(state);
        await open(page, state);
        await part(page, 'Připravit hru').click();
        await expect(page.getByRole('button', { name: 'Na vestu' })).toHaveCount(0);
        await page.getByRole('combobox', { name: 'První tým' }).fill('Drac');
        await page.keyboard.press('Enter');
        await page.getByRole('combobox', { name: 'Druhý tým' }).fill('Sok');
        await page.keyboard.press('Enter');
        await page.getByRole('button', { name: 'Do fronty' }).click();
        await expect.poll(() => state.writes.map((write) => [write.method, write.url])).toEqual([['POST', '/public/tablet/group/queue']]);
    });

    test('a result opens LaserLiga in a frame with its QR code, and a group taken back gives way to the public page', async ({ page }) => {
        const state = world();
        send(state);
        await open(page, state);
        await part(page, 'Výsledky').click();
        await page.getByRole('button', { name: 'Otevřít výsledek' }).click();
        await expect(page.getByRole('img', { name: 'QR kód s výsledky hry' })).toBeVisible();
        await expect(page.locator('iframe')).toHaveAttribute('src', `${origin}/liga/g/abc123?iframe=1`);
        state.sent = null;
        await wake(page);
        await expect(page.frameLocator('iframe').getByRole('heading', { name: 'Veřejná stránka' })).toBeVisible();
    });

    test('a changed group arrives on waking up, and a player is dragged to another team by the handle', async ({ page }) => {
        const state = world();
        send(state);
        await open(page, state);
        await expect(page.getByRole('button', { name: /^Adam/ })).toBeVisible();
        state.group.persons.push(person(9, 'Ivo', null));
        state.group.revision++;
        state.sent!.revision = state.group.revision;
        await wake(page);
        await expect(page.getByRole('button', { name: /^Ivo/ })).toBeVisible();

        await part(page, 'Týmy').click();
        const handle = page.getByRole('button', { name: 'Adam: přesunout nebo upravit' });
        const target = page.locator('.app-team-card[data-drop="team:12"] .app-team-card__name');
        const from = (await handle.boundingBox())!;
        await target.scrollIntoViewIfNeeded();
        const to = (await target.boundingBox())!;
        await page.mouse.move(from.x + from.width / 2, from.y + from.height / 2);
        await page.mouse.down();
        await page.mouse.move(to.x + to.width / 2, to.y + to.height / 2, { steps: 8 });
        await page.mouse.up();
        await expect.poll(() => state.writes.at(-1)).toMatchObject({ url: '/public/tablet/group/people/1', body: { teamId: 12, was: { teamId: 11 } } });
    });

    test('the field typed into stays above the on-screen keyboard', async ({ page }) => {
        const state = world();
        send(state);
        await open(page, state);
        await part(page, 'Lidé').click();
        const field = page.getByRole('textbox', { name: 'Název skupiny' });
        await expect(field).toBeVisible();
        // A keyboard takes the lower half: what is seen shrinks, the page does not.
        await page.evaluate(() => {
            Object.defineProperty(window.visualViewport, 'height', { get: () => 360, configurable: true });
            window.visualViewport!.dispatchEvent(new Event('resize'));
        });
        await expect(page.getByRole('navigation', { name: 'Části stránky' })).toBeHidden();
        const last = page.getByRole('button', { name: /^Hugo/ });
        await page.getByRole('combobox', { name: 'Jméno' }).focus();
        await expect.poll(async () => (await page.getByRole('combobox', { name: 'Jméno' }).boundingBox())!.y).toBeLessThan(316);
        await expect(last).toBeAttached();
    });
});
