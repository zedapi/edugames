import { expect, test } from '@playwright/test';

// The `sr-only` heading has no CSS or JS dependency, so only a count assertion
// stops a later edit from deleting it silently.

const LOCALE = process.env.FREE_GAMES_LOCALE || 'uz';
const GAMES = ['colors', 'memory', 'flags', 'mental-arithmetic'];

for (const game of GAMES) {
    test(`${game} names the document with exactly one screen-reader heading`, async ({ page }) => {
        await page.goto(`/${LOCALE}/games/${game}`, { waitUntil: 'domcontentloaded' });
        await page.locator('[data-free-game-page], #ma-shell').first().waitFor();

        await expect(page.locator('h1')).toHaveCount(1);
        await expect(page.locator('h1.sr-only')).toHaveCount(1);
        await expect(page.locator('h1.sr-only')).not.toBeEmpty();
    });

    test(`${game} keeps the page inside the viewport at this width`, async ({ page }) => {
        await page.goto(`/${LOCALE}/games/${game}`, { waitUntil: 'domcontentloaded' });
        await page.locator('[data-free-game-page], #ma-shell').first().waitFor();

        const overflow = await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth);
        expect(overflow).toBe(false);
    });
}
