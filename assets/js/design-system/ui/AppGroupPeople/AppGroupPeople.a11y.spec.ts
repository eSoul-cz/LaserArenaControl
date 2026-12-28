import { expect, test } from '@playwright/test';

import { expectNoAxeViolations, openStory } from '../a11y-harness';

const story = (name: string) => `lac-nová-hra-appgrouppeople--${name}`;

test('the team select filters, chooses by keyboard and offers a new team of a typed name', async ({ page }) => {
    await openStory(page, story('vyber-tymu'));
    const field = page.getByRole('combobox', { name: 'Tým' });
    await field.fill('so');
    await page.keyboard.press('Enter');
    await expect(field).toHaveValue('Sovy');
    await expect(page.locator('[data-value]')).toHaveText('2');

    await field.fill('Vlci');
    await expect(page.getByRole('option', { name: 'Nový tým „Vlci“' })).toBeVisible();
    await page.keyboard.press('Enter');
    await expect(page.locator('[data-value]')).toHaveText('"Vlci"');

    await field.fill('Draci');
    await page.keyboard.press('Escape');
    await expect(field).toHaveValue('Vlci');
    // Leaving the field with a team's name typed takes that team.
    await field.fill('draci');
    await field.blur();
    await expect(page.locator('[data-value]')).toHaveText('1');
});

test('the arrows walk the open list of the team select, which passes axe', async ({ page }) => {
    await openStory(page, story('vyber-tymu'));
    const field = page.getByRole('combobox', { name: 'Tým' });
    await field.press('ArrowDown');
    await expect(field).toHaveAttribute('aria-expanded', 'true');
    await expectNoAxeViolations(page, 'open list');
    await field.press('ArrowDown');
    const marked = await field.getAttribute('aria-activedescendant');
    await expect(page.locator(`[id="${marked}"]`)).toHaveAttribute('aria-selected', 'true');
    await field.press('ArrowUp');
    expect(await field.getAttribute('aria-activedescendant')).not.toBe(marked);
    await field.press('Enter');
    await expect(field).toHaveAttribute('aria-expanded', 'false');
});
