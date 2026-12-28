import { expect, test } from '@playwright/test';

import { openStory } from '../a11y-harness';

test('ten are offered, the rest on request', async ({ page }) => {
    await openStory(page, 'lac-nová-hra-appgroupoffer--nabidka');
    const offer = page.locator('.app-group-offer').first();
    await expect(offer.getByRole('button', { name: /^Hráč/ })).toHaveCount(10);
    await offer.getByRole('button', { name: 'Všichni (14)' }).press('Enter');
    await expect(offer.getByRole('button', { name: /^Hráč/ })).toHaveCount(14);
});
