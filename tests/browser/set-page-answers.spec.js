import { expect, test } from '@playwright/test';
import { gamePages, openGame } from './support/game-pages.mjs';

const LOCALES = ['uz', 'en', 'ru', 'de', 'es'];
const WIDTHS = [320, 360, 390];
const OPTIONS = 'ul[role="list"] ul[role="list"] > li';

const measure = (page) => page.evaluate((selector) => {
    const found = [];
    const box = (node) => node.getBoundingClientRect();

    if (document.documentElement.scrollWidth > document.documentElement.clientWidth) found.push('the page scrolls sideways');

    document.querySelectorAll(selector).forEach((item, index) => {
        const parts = [...item.children].filter((node) => box(node).width > 1);

        if (getComputedStyle(item).fontSize !== `${parseFloat(getComputedStyle(document.documentElement).fontSize) * 0.875}px`) found.push(`${index}: ${getComputedStyle(item).fontSize}`);
        if (item.scrollWidth > item.clientWidth || item.scrollHeight > item.clientHeight) found.push(`${index}: clipped`);
        if (box(item).right > document.documentElement.clientWidth) found.push(`${index}: off screen`);
        parts.slice(1).forEach((part, at) => {
            if (box(part).left < box(parts[at]).right - 0.5 && box(part).top < box(parts[at]).bottom - 0.5) found.push(`${index}: ${part.tagName} overlaps`);
        });
    });

    return found;
}, OPTIONS);

test.beforeAll(() => {
    test.setTimeout(150_000);
    gamePages();
});

for (const game of ['set-tug', 'set-true-false']) {
    test(`${game} shows its answer options at 14px without clipping or overlap`, async ({ page }) => {
        test.setTimeout(150_000);

        for (const locale of LOCALES) {
            await openGame(page, { game, locale });
            await expect(page.locator(OPTIONS).first()).toBeVisible();

            for (const width of WIDTHS) {
                await page.setViewportSize({ width, height: 844 });
                expect(await measure(page), `${locale} ${width}`).toEqual([]);
            }

            await page.evaluate(() => {
                document.documentElement.style.fontSize = '200%';
            });
            expect((await measure(page)).filter((line) => line !== 'the page scrolls sideways'), `${locale} 390 text 200%`).toEqual([]);
        }
    });
}
