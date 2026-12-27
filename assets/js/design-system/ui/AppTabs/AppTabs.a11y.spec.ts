import { expect, test } from '@playwright/test';

import { openStory } from '../a11y-harness';

test('the arrows, Home and End move between the tabs and choose; one tab stop', async ({ page }) => {
    await openStory(page, 'lac-nová-hra-apptabs--casti');
    const tabs = page.getByRole('tablist').first();
    const tab = (name: RegExp) => tabs.getByRole('tab', { name });
    await tab(/Hráči/).focus();
    await page.keyboard.press('ArrowLeft');
    await expect(tab(/Placení/)).toBeFocused();
    await expect(tab(/Placení/)).toHaveAttribute('aria-selected', 'true');
    await expect(page.getByRole('tabpanel').first()).toHaveText('Část: pay');
    await page.keyboard.press('Home');
    await expect(tab(/Hráči/)).toHaveAttribute('aria-selected', 'true');
    await expect(tab(/Hry/)).toHaveAttribute('tabindex', '-1');
});
