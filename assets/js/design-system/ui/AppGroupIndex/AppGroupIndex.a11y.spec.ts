import { expect, test } from '@playwright/test';

import { openStory } from '../a11y-harness';

test('a new group needs a name; the archive folds by keyboard', async ({ page }) => {
    await openStory(page, 'lac-nová-hra-appgroupindex--prazdne');
    await page.getByRole('button', { name: 'Vytvořit' }).press('Enter');
    await expect(page.getByRole('textbox', { name: 'Nová skupina' })).toHaveAttribute('aria-invalid', 'true');
    await expect(page.getByRole('status')).toHaveText('Žádné aktivní skupiny.');

    const archive = page.getByRole('button', { name: 'Archiv', exact: true });
    await expect(archive).toHaveAttribute('aria-expanded', 'true');
    await archive.press('Enter');
    await expect(archive).toHaveAttribute('aria-expanded', 'false');
    await expect(page.getByRole('button', { name: /z archivu/ })).toBeHidden();
});
