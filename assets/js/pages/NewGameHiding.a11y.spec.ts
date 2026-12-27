import { expect, test } from '@playwright/test';
import { open, type Server } from './newGamePage';

/*
 * The gate's switch to hide results on the built page "New game". What the server keeps is
 * tests/Integration/ResultsHidingTest.php.
 */
test('Hiding › set on one page, another window follows it by the events, and announces', async ({ page }) => {
    const waiting: PromiseWithResolvers<string>[] = [];
    const server: Server = {
        hub: true,
        answers: {
            '/hub': async (route) => {
                const next = Promise.withResolvers<string>();
                waiting.push(next);
                await route.fulfill({ contentType: 'text/event-stream', body: `retry: 50\n\n${await next.promise}` });
            },
        },
    };
    const sent = await open(page, server);
    const strip = page.locator('.app-results-hiding');
    await expect(strip.getByRole('button', { name: 'Skrýt výsledky' })).toBeEnabled();

    // Another operator switches it on; this page hears of it only by the event.
    server.hiding = { hidden: true, lingering: false, mode: 'games', until: Math.floor(Date.now() / 1000) + 3600, remaining: 2 };
    await expect.poll(() => waiting.length).toBeGreaterThan(0);
    waiting.shift()!.resolve(`data: ${JSON.stringify({ type: 'gate-reload', data: { type: 'results-hiding' }, time: 1 })}\n\n`);
    await expect(strip.getByText('Ještě pro 2 další hry', { exact: false })).toBeVisible();

    await strip.getByRole('button', { name: 'Vyhlásit výsledky' }).click();
    await expect(strip.getByRole('button', { name: 'Skrýt výsledky' })).toBeVisible();
    expect(sent.map((request) => request.url)).toEqual(['/api/results-hiding/announce']);
});
