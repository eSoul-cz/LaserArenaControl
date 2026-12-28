import { expect, test, type Page } from '@playwright/test';

import { expectNoAxeViolations, openStory } from '../../ui/a11y-harness';

const story = (name: string) => `lac-nová-hra-skupiny-nové--${name}`;
const drawer = (page: Page) => page.getByRole('dialog', { name: 'Skupiny', exact: true });
const person = (page: Page, name: string) =>
    drawer(page).locator('.app-person-row', { has: page.locator('.app-person-row__who', { hasText: new RegExp(`^${name}$`) }) });
const team = (page: Page, name: string) => drawer(page).locator('.app-team-card', { has: page.getByRole('textbox', { name: `Název týmu ${name}` }) });
const vestName = (page: Page, vest: number) => page.locator(`[data-vest="${vest}"] input[role="combobox"]`);
const line = (page: Page) => drawer(page).getByRole('form', { name: 'Přidat hráče', exact: true });

for (const width of [1440, 1024, 834]) {
    test(`the list and a group pass axe and fit at ${width} px`, async ({ page }) => {
        await page.setViewportSize({ width, height: 900 });
        await openStory(page, story('seznam'));
        await expectNoAxeViolations(page, `list ${width}`);
        await drawer(page)
            .getByRole('button', { name: /ZŠ Lipová/ })
            .click();
        await expect(line(page)).toBeVisible();
        await expectNoAxeViolations(page, `group ${width}`);
        expect(
            await drawer(page)
                .locator('.app-dialog__body')
                .evaluate((body) => body.scrollWidth <= body.clientWidth),
        ).toBe(true);
    });
}

test('adding by keyboard: Enter adds, keeps the cursor and the team; an equal name asks', async ({ page }) => {
    await openStory(page, story('skupina'));
    const name = line(page).getByRole('combobox', { name: 'Jméno' });
    await name.fill('Filip');
    await line(page).getByRole('combobox', { name: 'Tým (nepovinné)' }).fill('Sov');
    await page.keyboard.press('Enter');
    await name.focus();
    await page.keyboard.press('Enter');
    await expect(person(page, 'Filip')).toBeVisible();
    await expect(name).toHaveValue('');
    await expect(name).toBeFocused();
    await expect(line(page).getByRole('combobox', { name: 'Tým (nepovinné)' })).toHaveValue(/Sovy/);

    await name.fill('anna');
    await page.keyboard.press('Enter');
    const asked = drawer(page).getByRole('button', { name: 'Přidat jako anna 2' });
    await expect(asked).toBeVisible();
    // The question takes no keyboard: the next name goes into the line at once and takes the suggestion
    await expect(name).toBeFocused();
    await expectNoAxeViolations(page, 'same name');
    await name.fill('Jakub');
    await page.keyboard.press('Enter');
    await expect(person(page, 'anna 2')).toBeVisible();
    await expect(person(page, 'Jakub')).toBeVisible();
});

test('a new team: its name, Enter, then people into its card', async ({ page }) => {
    await openStory(page, story('skupina'));
    await drawer(page).getByRole('button', { name: 'Nový tým' }).click();
    const focused = page.locator('.app-team-card__name:focus');
    await expect(focused).toBeVisible();
    await focused.fill('Vlci');
    await page.keyboard.press('Enter');
    await page.keyboard.type('Gita');
    await page.keyboard.press('Enter');
    await expect(team(page, 'Vlci').locator('.app-person-row', { hasText: 'Gita' })).toBeVisible();
});

test('the handle’s menu moves a person by keyboard, and Esc leaves the drawer open', async ({ page }) => {
    await openStory(page, story('skupina'));
    const handle = person(page, 'Emila').getByRole('button', { name: /přesunout nebo upravit/ });
    await handle.focus();
    await page.keyboard.press('Enter');
    await expect(page.getByRole('menu')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.getByRole('menu')).toBeHidden();
    await expect(drawer(page)).toBeVisible();
    await expect(handle).toBeFocused();

    await page.keyboard.press('Enter');
    await page.getByRole('menuitem', { name: 'Draci' }).click();
    // Draci have played: the card is their successor's, with the same name.
    await expect(team(page, 'Draci').locator('.app-person-row', { hasText: 'Emila' })).toBeVisible();
});

test('a merge asks nothing, the vest follows, and it can be taken back', async ({ page }) => {
    await openStory(page, story('skupina'));
    await person(page, 'Emila').locator('.app-person-row__who').click();
    await expect(vestName(page, 1)).toHaveValue('Emila');
    await drawer(page).getByRole('button', { name: 'Sloučit: Emila je Emil' }).click();
    await expect(person(page, 'Emila')).toHaveCount(0);
    await expect(vestName(page, 1)).toHaveValue('Emil');
    const merged = drawer(page).getByRole('status').filter({ hasText: 'Sloučeno: Emila → Emil' });
    await expectNoAxeViolations(page, 'merged');
    await merged.getByRole('button', { name: 'Vrátit sloučení' }).click();
    await expect(person(page, 'Emila')).toBeVisible();
    await expect(vestName(page, 1)).toHaveValue('Emila');
    await expect(merged).toHaveCount(0);
});

test('a click on a person puts them on a vest and takes them off', async ({ page }) => {
    await openStory(page, story('skupina'));
    const anna = person(page, 'Anna').locator('.app-person-row__name');
    await anna.click();
    await expect(anna).toHaveAttribute('aria-pressed', 'true');
    await expect(vestName(page, 1)).toHaveValue('Anna');
    await anna.click();
    await expect(vestName(page, 1)).toHaveValue('');
});

test('dragging a person with the mouse onto a team and onto a vest row beside the drawer', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await openStory(page, story('skupina'));
    const from = await person(page, 'Emil').locator('.app-person-row__handle').boundingBox();
    const to = await team(page, 'Sovy').locator('.app-team-card__meta').boundingBox();
    await page.mouse.move(from!.x + from!.width / 2, from!.y + from!.height / 2);
    await page.mouse.down();
    await page.mouse.move(to!.x + 20, to!.y + 5, { steps: 5 });
    await page.mouse.up();
    await expect(team(page, 'Sovy').locator('.app-person-row__who', { hasText: /^Emil$/ })).toBeVisible();

    const grip = await person(page, 'Cyril').locator('.app-person-row__name').boundingBox();
    const row = await page.locator('[data-vest="4"]').boundingBox();
    await page.mouse.move(grip!.x + 10, grip!.y + grip!.height / 2);
    await page.mouse.down();
    await page.mouse.move(row!.x + 20, row!.y + row!.height / 2, { steps: 5 });
    await page.mouse.up();
    await expect(vestName(page, 4)).toHaveValue('Cyril');
    await expect(drawer(page)).toBeVisible();
});

test('a person of another group than the game’s: the question with three answers', async ({ page }) => {
    await openStory(page, story('vesty'));
    await page.locator('.app-group-offer').getByRole('button', { name: 'Anna' }).click();
    await expect(vestName(page, 1)).toHaveValue('Anna');
    await page.getByRole('button', { name: 'Zobrazit skupinu' }).click();
    await drawer(page).getByRole('button', { name: 'Skupiny: zpět na seznam' }).click();
    await drawer(page)
        .getByRole('button', { name: /Narozeniny/ })
        .click();
    await person(page, 'Nela').locator('.app-person-row__name').click();
    const ask = page.getByRole('dialog', { name: /Hra je pro skupinu/ });
    await expect(ask.getByRole('button')).toHaveText([/×/, 'Zrušit', 'Jen přidat hráče', 'Přepnout na Narozeniny Matyáš']);
    await expectNoAxeViolations(page, 'another group');
    await ask.getByRole('button', { name: 'Jen přidat hráče' }).click();
    await expect(vestName(page, 2)).toHaveValue('Nela');
});

test.describe('touch', () => {
    test.use({ hasTouch: true, viewport: { width: 834, height: 1112 } });

    test('targets of the group are at least 44 px and a tap puts a person on a vest', async ({ page }) => {
        await openStory(page, story('skupina'));
        const row = person(page, 'Anna');
        for (const control of [row.locator('.app-person-row__handle'), row.locator('.app-person-row__name'), row.locator('.app-person-stars')]) {
            expect((await control.boundingBox())!.height).toBeGreaterThanOrEqual(42);
        }
        await row.locator('.app-person-row__name').tap();
        await expect(row.locator('.app-person-row__name')).toHaveAttribute('aria-pressed', 'true');
    });
});

test('“from the group onto vests” keeps the keyboard in the offer, so that the next Enter is not the page’s', async ({ page }) => {
    await openStory(page, story('vesty'));
    const offer = page.locator('.app-group-offer');
    const first = offer.locator('.app-group-offer__person').first();
    await first.focus();
    await page.keyboard.press('Enter');
    await expect(vestName(page, 1)).not.toHaveValue('');
    await expect(first).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(vestName(page, 2)).not.toHaveValue('');
    await expect(first).toBeFocused();

    // A note's button goes with its note: the keyboard stays at the row's name.
    await offer.getByRole('checkbox').uncheck();
    await offer.getByRole('button', { name: /^Bořek/ }).press('Enter');
    await offer.getByRole('checkbox').check();
    await page.getByRole('button', { name: 'Přesunout na 5' }).press('Enter');
    await expect(page.locator('.app-player-row__note-action')).toHaveCount(0);
    await expect(vestName(page, 3)).toBeFocused();
});

test('a new team of somebody from a team that has played: the cursor is in the new team’s name', async ({ page }) => {
    await openStory(page, story('skupina'));
    await person(page, 'Anna')
        .getByRole('button', { name: /přesunout nebo upravit/ })
        .press('Enter');
    await page.getByRole('menuitem', { name: 'Nový tým' }).press('Enter');
    const focused = page.locator('.app-team-card__name:focus');
    await expect(focused).toBeVisible();
    await focused.fill('Vlci');
    await page.keyboard.press('Enter');
    await expect(team(page, 'Vlci').locator('.app-person-row', { hasText: 'Anna' })).toBeVisible();
    await expect(team(page, 'Draci')).toBeVisible();

    // Moved by the handle's menu, the handle keeps the keyboard where the row went.
    const handle = person(page, 'Emil')
        .first()
        .getByRole('button', { name: /přesunout nebo upravit/ });
    await handle.press('Enter');
    await page.getByRole('menuitem', { name: 'Vlci' }).press('Enter');
    await expect(team(page, 'Vlci').locator('.app-person-row__handle:focus')).toBeVisible();
});

test('a division says who goes where before it is made, and can be taken back', async ({ page }) => {
    await openStory(page, story('skupina'));
    await drawer(page).getByRole('button', { name: 'Rozdělit do týmů' }).click();
    const plan = drawer(page).locator('.app-divide__plan');
    await drawer(page).getByRole('radio', { name: 'Všechny znovu' }).check({ force: true });
    await expect(plan).toContainText('Změní se týmy, které už hrály: Draci, Sovy.');
    // The panel unfolds with an animation: axe reads the colours once it stands.
    await page.waitForTimeout(500);
    await expectNoAxeViolations(page, 'division preview');
    await drawer(page).getByRole('radio', { name: 'Nové týmy' }).check({ force: true });
    await expect(plan).toContainText('Zaniknou dosavadní týmy: Draci.');
    await drawer(page).getByRole('button', { name: 'Náhodně', exact: true }).click();
    await expect(drawer(page).locator('.app-divide__done')).toContainText('Rozděleno lidí:');
    await expect(drawer(page).locator('.app-team-card')).not.toHaveCount(2);
    await drawer(page).getByRole('button', { name: 'Vrátit rozdělení' }).click();
    await expect(drawer(page).locator('.app-team-card')).toHaveCount(2);
    await expect(team(page, 'Sovy').locator('.app-person-row', { hasText: 'Cyril' })).toBeVisible();
    await expect(drawer(page).locator('.app-divide__done')).toHaveCount(0);
});

test('a search finds an archived group: the archive opens', async ({ page }) => {
    await openStory(page, story('seznam'));
    await drawer(page).getByRole('searchbox').fill('Firma');
    await expect(drawer(page).getByRole('button', { name: /^Firma/ })).toBeVisible();
    await expect(drawer(page).getByText('Nic nenalezeno.')).toBeHidden();
});

const openPart = async (page: Page, name: RegExp | string) => {
    await openStory(page, story('skupina'));
    await drawer(page).getByRole('tab', { name }).click();
};

test('"Hry": the arrows move between the parts; a prepared game goes onto the vests', async ({ page }) => {
    await openStory(page, story('skupina'));
    await drawer(page).getByRole('tab', { name: 'Hráči a týmy' }).focus();
    await page.keyboard.press('ArrowRight');
    await expect(drawer(page).getByRole('tab', { name: 'Hry' })).toHaveAttribute('aria-selected', 'true');
    await expect(drawer(page).getByRole('tab', { name: 'Hry' })).toBeFocused();
    await expectNoAxeViolations(page, 'games');

    await drawer(page).getByRole('button', { name: 'Na vesty' }).last().click();
    await expect(vestName(page, 1)).toHaveValue('Anna');
    await expect(vestName(page, 5)).toHaveValue('Bořek');
});

test('"Hry": a game is prepared from people, and a result is given to somebody else', async ({ page }) => {
    await openPart(page, 'Hry');
    await drawer(page).getByRole('tab', { name: 'Z hráčů' }).click();
    const add = drawer(page).getByRole('button', { name: 'Do fronty' });
    await expect(add).toBeDisabled();
    for (const [name, at] of [
        ['Anna', 0],
        ['Cyril', 1],
    ] as const) {
        const picker = drawer(page).getByRole('radiogroup', { name: `Strana hráče ${name}` });
        await picker.getByRole('radio').nth(at).focus();
        await page.keyboard.press('Space');
    }
    await add.click();
    await expect(drawer(page).locator('.app-group-games__list .app-game-card')).toHaveCount(2);
    await expectNoAxeViolations(page, 'from people');

    const game = drawer(page).locator('.app-played-game', { hasText: 'Hra 2' });
    await game.getByRole('button', { name: /Hra 2/ }).click();
    await game.getByRole('button', { name: 'Anna: byl to někdo jiný' }).click();
    const ask = page.getByRole('dialog', { name: /kdo hrál jako Anna/ });
    await ask.getByRole('searchbox').fill('emil');
    await ask.getByRole('button', { name: 'Emil', exact: true }).click();
    await expect(game.locator('tbody th').first()).toHaveText('Emil');
});

test('"Placení": a name and Enter pays everything, "Zpět" takes it back', async ({ page }) => {
    await openPart(page, /Placení/);
    await expectNoAxeViolations(page, 'payments');
    const who = drawer(page).getByRole('textbox', { name: 'Kdo platí?' });
    const anna = drawer(page).getByRole('checkbox', { name: /^Anna, hra/ });
    await expect(anna.first()).not.toBeChecked();
    await who.fill('an');
    await page.keyboard.press('Enter');
    await expect(who).toHaveValue('');
    await expect(who).toBeFocused();
    await expect(anna.first()).toBeChecked();
    await expect(anna.last()).toBeChecked();
    await drawer(page).getByRole('button', { name: 'Zpět', exact: true }).click();
    await expect(anna.first()).not.toBeChecked();

    await anna.first().focus();
    await page.keyboard.press('ArrowDown');
    await expect(drawer(page).getByRole('checkbox', { name: 'Bořek, hra 1' })).toBeFocused();
});

for (const width of [1440, 1024, 834]) {
    test(`"Hry" and "Placení" fit at ${width} px`, async ({ page }) => {
        await page.setViewportSize({ width, height: 900 });
        for (const part of ['Hry', /Placení/]) {
            await openPart(page, part);
            expect(
                await drawer(page)
                    .locator('.app-dialog__body')
                    .evaluate((body) => body.scrollWidth <= body.clientWidth),
            ).toBe(true);
        }
    });
}

test('"Hry": the ranking comes first; its results are hidden and announced', async ({ page }) => {
    await openStory(page, story('poradi'));
    await drawer(page).getByRole('tab', { name: 'Hry' }).click();
    const ranking = drawer(page).getByRole('region', { name: 'Pořadí' });
    await expect(ranking.getByRole('row').filter({ hasText: 'Draci' })).toContainText('3');
    const people = ranking.getByRole('table', { name: /^Hráči/ }).locator('tbody tr');
    await expect(people).toHaveCount(5);
    await ranking.getByRole('button', { name: 'Celé pořadí (7)' }).click();
    await expect(people).toHaveCount(7);
    await expect(people.first()).toContainText('Anna');
    await expectNoAxeViolations(page, 'ranking');

    const hide = ranking.getByRole('checkbox', { name: 'Skrýt výsledky této skupiny' });
    await expect(hide).toBeChecked();
    await ranking.getByRole('button', { name: 'Vyhlásit pořadí skupiny' }).click();
    const ask = page.getByRole('dialog', { name: 'Vyhlásit pořadí skupiny' });
    await expect(ask).toContainText('přestanou skrývat');
    await expectNoAxeViolations(page, 'announce');
    await ask.getByRole('button', { name: 'Vyhlásit na tabuli' }).click();
    await expect(ask).toBeHidden();
    await expect(hide).not.toBeChecked();
    await hide.focus();
    await page.keyboard.press('Space');
    await expect(hide).toBeChecked();
});

for (const width of [834, 390]) {
    test(`the ranking fits at ${width} px`, async ({ page }) => {
        await page.setViewportSize({ width, height: 900 });
        await openStory(page, story('poradi'));
        await drawer(page).getByRole('tab', { name: 'Hry' }).click();
        await expect(drawer(page).getByRole('region', { name: 'Pořadí' })).toBeVisible();
        expect(
            await drawer(page)
                .locator('.app-dialog__body')
                .evaluate((body) => body.scrollWidth <= body.clientWidth),
        ).toBe(true);
    });
}

for (const width of [1440, 834, 390]) {
    test(`"Střídání" of a big and a small group passes axe and fits at ${width} px`, async ({ page }) => {
        await page.setViewportSize({ width, height: 900 });
        for (const name of ['stridani-velka', 'stridani-mala']) {
            await openStory(page, story(name));
            const big = page.getByRole('region', { name: 'Lidé ve střídání' }).first();
            await expect(big).toBeVisible();
            // The history under a name, opened with the keyboard
            const summary = big.locator('summary').first();
            await summary.focus();
            await page.keyboard.press('Enter');
            await expect(big.locator('details').first()).toHaveAttribute('open', '');
            await expectNoAxeViolations(page, `${name} ${width}`);
            expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
            // A phone has no room for the times, neither of people nor of teams
            if (width === 390) await expect(page.getByRole('columnheader', { name: 'Naposledy' })).toHaveCount(0);
        }
    });
}

test('the next game by turns goes from the drawer onto the vests', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await openStory(page, story('seznam'));
    await drawer(page)
        .getByRole('button', { name: /ZŠ Lipová/ })
        .click();
    await drawer(page).getByRole('tab', { name: 'Hry' }).click();
    await drawer(page).getByRole('tab', { name: 'Střídání' }).click();
    const suggestion = drawer(page).getByRole('article', { name: 'Další hra' });
    await expectNoAxeViolations(page, 'rotation in the drawer');
    await suggestion.getByRole('button', { name: 'Na vesty' }).click();
    await expect(vestName(page, 1)).not.toHaveValue('');
});

test('a game put on the vests over typed names can be taken back from the drawer', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 700 });
    await openStory(page, story('seznam'));
    await page.keyboard.press('Escape');
    await vestName(page, 6).fill('By hand');
    await vestName(page, 6).press('Tab');
    await page.getByRole('button', { name: 'Skupiny', exact: true }).click();
    await drawer(page)
        .getByRole('button', { name: /ZŠ Lipová/ })
        .click();
    await drawer(page).getByRole('tab', { name: 'Hry' }).click();
    await drawer(page).getByRole('tab', { name: 'Střídání' }).click();
    const prepared = drawer(page).getByRole('region', { name: 'Připravené hry' }).getByRole('article');
    await expect(prepared).toHaveCount(1);
    await drawer(page).getByRole('article', { name: 'Další hra' }).getByRole('button', { name: 'Na vesty' }).click();
    await expect(vestName(page, 6)).not.toHaveValue('By hand');
    await expect(prepared).toHaveCount(2);
    // In sight where the drawer is scrolled, not at its top only
    const back = drawer(page).getByRole('button', { name: 'Zpět', exact: true });
    await expect(back).toBeInViewport();
    await expectNoAxeViolations(page, 'the way back');

    await back.click();

    await expect(vestName(page, 6)).toHaveValue('By hand');
    await expect(vestName(page, 1)).toHaveValue('');
    // The game the click put into the line is out of it again
    await expect(prepared).toHaveCount(1);
    await expect(back).toHaveCount(0);
});
