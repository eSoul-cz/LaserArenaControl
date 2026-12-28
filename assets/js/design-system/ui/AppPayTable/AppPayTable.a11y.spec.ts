import { expect, test } from '@playwright/test';

import { openStory } from '../a11y-harness';

test('the arrows move between the boxes, Space pays, a whole game by its column', async ({ page }) => {
    await openStory(page, 'lac-nová-hra-apppaytable--tabulka');
    const table = page.getByRole('table').first();
    const log = page.locator('[data-log]').first();
    await table.getByRole('checkbox', { name: 'Anna, hra 1' }).focus();
    await page.keyboard.press('ArrowRight');
    await page.keyboard.press('ArrowDown');
    await expect(table.getByRole('checkbox', { name: /^Bořek.*hra 2/ })).toBeFocused();
    await page.keyboard.press('Space');
    await expect(log).toHaveText('2 b true');
    await table.getByRole('button', { name: /Celá hra 1 zaplacena/ }).press('Enter');
    await expect(log).toHaveText('game a');
});
