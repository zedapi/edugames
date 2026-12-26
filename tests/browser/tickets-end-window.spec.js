import { expect, test } from '@playwright/test';
import { gamePages, openGame } from './support/game-pages.mjs';

const WINDOW = '#tkResultWindow';
const PANEL = '#tkViewPanel';
const SIZES = [[320, 568], [375, 667], [390, 844], [740, 360], [1366, 641], [1366, 768]];

const open = (page, options = {}) => openGame(page, { game: 'tickets', answer: { '/plays': { ok: true } }, ...options });
const cards = (page) => page.locator('.tk-card:visible');
const stored = (page) => page.evaluate(() => Object.keys(localStorage)
    .filter((key) => key.startsWith('edugames:tickets:opened:'))
    .map((key) => JSON.parse(localStorage.getItem(key)).ids.length));

const openTicket = async (page, left) => {
    await cards(page).first().click();
    await expect(page.locator('.tk-reveal-dialog')).toBeVisible();
    await expect(cards(page)).toHaveCount(left);
};

const finish = async (page) => {
    await openTicket(page, 1);
    await page.keyboard.press('Escape');
    await expect(page.locator('.tk-reveal')).toBeHidden();
    await expect(page.locator(WINDOW)).toBeHidden();
    await openTicket(page, 0);
    await expect(page.locator(WINDOW)).toBeHidden();
    await page.keyboard.down('Escape');
    await page.waitForTimeout(300);
    await page.keyboard.down('Escape');
    await page.keyboard.up('Escape');
    await expect(page.locator(WINDOW)).toBeVisible();
};

const free = (locator) => locator.evaluate((element) => {
    const { left, right, top, bottom } = element.getBoundingClientRect();

    return left >= 0 && top >= 0 && right <= window.innerWidth && bottom <= window.innerHeight
        && element.contains(document.elementFromPoint((left + right) / 2, (top + bottom) / 2));
});

test.beforeAll(() => {
    test.setTimeout(150_000);
    gamePages();
});

test('opens once the last ticket is closed, and play again gives a clean round that ends again', async ({ page }) => {
    const { errors } = await open(page);
    await finish(page);

    await expect(page.locator(`${WINDOW}Title`)).toHaveText('Barcha biletlar ochildi');
    await expect(page.locator(`${WINDOW} [data-result-fact="opened"]`)).toHaveText('2');
    await expect(page.locator(`${WINDOW} .game-result__trophy`)).toBeVisible();
    await expect(page.locator('.game-result__confetti span')).toHaveCount(36);
    await expect(page.locator(`${WINDOW} [data-result-total]`)).toHaveCount(0);
    await expect(page.locator('#tkPlayAgainBtn')).toBeFocused();
    await expect(page.locator('#tkToSetLink')).toHaveAttribute('href', await page.locator('.game-play-topbar__start a').first().getAttribute('href'));
    expect(await stored(page)).toEqual([2]);

    await page.locator('#tkPlayAgainBtn').click();
    await expect(page.locator(WINDOW)).toBeHidden();
    await expect(cards(page)).toHaveCount(2);
    await expect(cards(page).first()).toBeFocused();
    expect(await stored(page)).toEqual([0]);

    await page.reload();
    await expect(cards(page)).toHaveCount(2);
    await finish(page);
    expect(errors).toEqual([]);
});

test('closing keeps the board and a reload with every ticket open shows no window', async ({ page }) => {
    await open(page);
    await finish(page);
    await page.locator(`${WINDOW} [data-result-close]`).click();

    const reset = page.locator('.game-play-topbar__end button');
    await expect(page.locator(WINDOW)).toBeHidden();
    await expect(reset).toBeFocused();
    await expect(cards(page)).toHaveCount(0);
    expect(await stored(page)).toEqual([2]);

    await page.reload();
    await expect(reset).toBeVisible();
    await expect(cards(page)).toHaveCount(0);
    await expect(page.locator(WINDOW)).toBeHidden();

    await reset.click();
    await page.locator('[x-on\\:click="confirmReset()"]').click();
    await expect(cards(page)).toHaveCount(2);
    expect(await stored(page)).toEqual([0]);
});

test('keeps presses and Tab off the board, with the settings card open over it too', async ({ page }) => {
    await open(page, { size: [1366, 768] });
    await finish(page);

    const reset = page.locator('.game-play-topbar__end button');
    const walk = async () => {
        const seen = [];

        for (let step = 0; step < 18; step += 1) {
            await page.keyboard.press('Tab');
            seen.push(await page.evaluate(() => Boolean(document.activeElement.closest('.game-play-topbar, .tk-board'))));
        }

        return seen.some(Boolean);
    };

    expect(await free(reset)).toBe(false);
    expect(await walk()).toBe(false);

    await page.locator('#tkViewSettingsBtn').click();
    await expect(page.locator('#tkViewControls')).toHaveClass(/is-open/);
    await expect(page.locator(PANEL)).toHaveCSS('opacity', '1');
    expect(await free(page.locator('#tkFullscreenBtn'))).toBe(true);
    expect(await free(reset)).toBe(false);
    expect(await walk()).toBe(false);

    await page.keyboard.press('Escape');
    await expect(page.locator(PANEL)).toBeHidden();
    await expect(page.locator(WINDOW)).toBeVisible();
});

test('shows every action without scrolling at each size', async ({ page }) => {
    await open(page, { locale: 'es' });
    await finish(page);

    for (const [width, height] of SIZES) {
        await page.setViewportSize({ width, height });

        for (const action of await page.locator(`${WINDOW} :is(.game-result__action, [data-result-close])`).all()) {
            expect(await free(action), `${width}x${height} ${await action.textContent()}`).toBe(true);
        }

        expect(await page.locator(WINDOW).evaluate((node) => node.scrollHeight <= node.clientHeight)).toBe(true);
    }
});
