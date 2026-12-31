import { expect, test } from '@playwright/test';
import { gamePages, openGame } from './support/game-pages.mjs';
import { card, openBoard, press, start, stubCheck, top, variant } from './support/grouping-page.mjs';

const PICTURE = '/images/games/grouping/sorted.webp';
const RULES = { check: 'now', time: 0, hearts: 0, teams: 1 };

const described = (name, captions) => variant(name, (payload) => {
    payload.elements = captions.map(([text, alt], index) => ({ ...card(index, text, PICTURE), ...(alt ? { alt } : {}) }));
    payload.second_order = payload.elements.map(({ id }) => id).reverse();
});

test('a picture card is named by its description, then its caption, then its number', async ({ page }) => {
    await openBoard(page, described('uz_described', [['', 'mushuk'], ['', ''], ['Sher', 'yolli hayvon'], ['', 'kuchuk']]), { rules: RULES });
    await stubCheck(page);
    await start(page);

    await expect(top(page).getByRole('img', { name: 'mushuk', exact: true })).toBeVisible();
    await press(page, 2);
    await expect(page.locator('[data-live]')).toContainText('mushuk: ');
    await expect(top(page).getByRole('img', { name: 'Karta 2', exact: true })).toBeVisible();
    await press(page, 2);
    await expect(page.locator('[data-live]')).toContainText('Karta 2: ');
    await expect(top(page).getByRole('img', { name: 'Sher', exact: true })).toBeVisible();
    await press(page, 2);
    await expect(page.locator('[data-live]')).toContainText('Sher: ');
    await expect(page.locator('[data-live]')).not.toContainText('yolli');
});

test('the description is spoken and never printed on the card', async ({ page }) => {
    await openBoard(page, described('uz_unprinted', [['', 'mushuk'], ['', 'kuchuk']]), { rules: RULES });
    await start(page);

    await expect(top(page)).toHaveText('');
});

test('the groups list names a placed card and its way back by the description', async ({ page }) => {
    await openBoard(page, described('uz_listed', [['', 'mushuk'], ['', 'kuchuk']]), { rules: { ...RULES, check: 'end' } });
    await stubCheck(page);
    await start(page);
    await press(page, 2);
    await page.locator('[data-view-settings]').click();
    await page.locator('[data-groups]').click();

    const list = page.locator('[data-gg-list]');

    await expect(list.getByRole('button', { name: /: mushuk$/ })).toBeVisible();
    await expect(list.getByRole('img', { name: 'mushuk', exact: true })).toBeVisible();
});

test('the set page names each picture without naming its group', async ({ page }) => {
    test.setTimeout(150_000);
    gamePages();
    await openGame(page, { game: 'set-grouping' });

    await expect(page.getByRole('button', { name: /: mushuk$/ })).toBeVisible();
    await expect(page.getByRole('button', { name: /: Karta 2$/ })).toBeVisible();
    await page.getByRole('button', { name: /: mushuk$/ }).click();
    await expect(page.getByRole('dialog').getByRole('img', { name: 'mushuk', exact: true })).toBeAttached();
});
