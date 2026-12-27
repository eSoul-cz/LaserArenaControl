import { expect, test } from '@playwright/test';

import { expectNoAxeViolations, openStory } from '../a11y-harness';

const STORY = 'lac-nová-hra-appresultshiding--vypnuto';

test('AppResultsHiding › chosen, shown again and announced by the keyboard', async ({ page }) => {
    await openStory(page, STORY);
    const control = page.locator('[data-theme="light"] .app-results-hiding');
    const opener = control.getByRole('button', { name: 'Skrýt výsledky' });
    await opener.focus();
    await page.keyboard.press('Enter');
    const dialog = page.getByRole('dialog', { name: 'Skrýt výsledky na tabuli' });
    await expect(dialog).toBeVisible();
    await expectNoAxeViolations(page, 'the choice of how long');

    await dialog.getByRole('spinbutton', { name: 'Počet her' }).fill('3');
    await page.keyboard.press('Enter');
    await expect(dialog).toBeHidden();
    await expect(control.getByText('Ještě pro 3 další hry', { exact: false })).toBeVisible();
    // The focus stays on the switch, so that Enter does not send the game.
    const show = control.getByRole('button', { name: 'Zobrazit', exact: true });
    await expect(show).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(opener).toBeFocused();

    await page.keyboard.press('Enter');
    await dialog.getByRole('button', { name: 'Dokud to nevypnu' }).press('Enter');
    await control.getByRole('button', { name: 'Vyhlásit výsledky' }).press('Enter');
    await expect(opener).toBeFocused();
});

test.describe('at 320 px by touch', () => {
    test.use({ viewport: { width: 320, height: 700 }, hasTouch: true, isMobile: true });

    test('AppResultsHiding › the choice and the strip fit', async ({ page }) => {
        await openStory(page, STORY);
        const control = page.locator('[data-theme="light"] .app-results-hiding');
        await control.getByRole('button', { name: 'Skrýt výsledky' }).tap();
        const dialog = page.getByRole('dialog', { name: 'Skrýt výsledky na tabuli' });
        await dialog.getByRole('button', { name: /^Na \d+ minut/ }).tap();
        await expect(control.getByRole('button', { name: 'Zobrazit', exact: true })).toBeInViewport();
    });
});
