import { expect, test } from '@playwright/test';

import { openStory } from '../a11y-harness';

test('a card is named by its game and its actions say which one they act on', async ({ page }) => {
    await openStory(page, 'lac-nová-hra-appgamecard--karty');
    const card = page.getByRole('article', { name: 'Draci × Sovy' }).first();
    await expect(card.getByRole('button', { name: 'Na vesty' })).toHaveAccessibleDescription('Draci × Sovy');
});
