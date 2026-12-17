import { expect, test } from '@playwright/test';
import { BASE, SHOTS, colorOf, dismissConsent, playSequence, signedIn, startQuick, MATE_IN_TWELVE } from './support.js';

const SIZES = [[568, 320], [667, 375], [740, 300], [844, 390], [932, 430]];

async function fitsWithoutScroll(page, selectors) {
    const size = page.viewportSize();
    const overflow = await page.evaluate(() => ({ x: document.documentElement.scrollWidth - window.innerWidth, y: document.documentElement.scrollHeight - window.innerHeight }));
    expect(overflow.x).toBeLessThanOrEqual(1);
    expect(overflow.y).toBeLessThanOrEqual(1);
    for (const selector of selectors) {
        const nodes = page.locator(selector);
        const count = await nodes.count();
        expect(count, selector).toBeGreaterThan(0);
        for (let index = 0; index < count; index += 1) {
            const box = await nodes.nth(index).boundingBox();
            expect(box, selector).not.toBeNull();
            expect(box.x, selector).toBeGreaterThanOrEqual(-1);
            expect(box.y, selector).toBeGreaterThanOrEqual(-1);
            expect(box.x + box.width, selector).toBeLessThanOrEqual(size.width + 1);
            expect(box.y + box.height, selector).toBeLessThanOrEqual(size.height + 1);
        }
    }
}

test('live game stays whole sideways and keeps selection and clock through rotation', async ({ browser }) => {
    const touch = { hasTouch: true, isMobile: true };
    const a = await signedIn(browser, 'temur_a', { width: 568, height: 320 }, touch);
    const b = await signedIn(browser, 'bekzod2013', { width: 1280, height: 800 });
    await startQuick(a.page, b.page, '10+0');
    const mine = await colorOf(a.page);
    const sequence = [['white', 'e2', 'e4'], ['black', 'e7', 'e5']];
    await playSequence([a.page, b.page], sequence);

    for (const [width, height] of SIZES) {
        await a.page.setViewportSize({ width, height });
        await a.page.waitForTimeout(300);
        await fitsWithoutScroll(a.page, ['svg.cm-chessboard', '.chess-clock--you', '.chess-play__actions > .chess-btn']);
        const clocks = await a.page.locator('.chess-clock').count();
        expect(clocks).toBe(2);
        await a.page.screenshot({ path: `${SHOTS}/landscape-game-${width}x${height}.png` });
    }

    await a.page.setViewportSize({ width: 844, height: 390 });
    await a.page.waitForTimeout(300);
    const turnColor = (await a.page.locator('.chess-play').getAttribute('data-ply')) === '2' ? 'white' : 'black';
    if (turnColor === mine) {
        const piece = mine === 'white' ? 'g1' : 'g8';
        const box = await a.page.locator(`svg.cm-chessboard rect.square[data-square="${piece}"]`).boundingBox();
        await a.page.touchscreen.tap(box.x + box.width / 2, box.y + box.height / 2);
        await expect(a.page.locator('svg.cm-chessboard .marker-selected')).toHaveCount(1);
        await a.page.setViewportSize({ width: 390, height: 844 });
        await a.page.waitForTimeout(400);
        await expect(a.page.locator('svg.cm-chessboard .marker-selected')).toHaveCount(1);
        await a.page.screenshot({ path: `${SHOTS}/rotation-portrait-selected.png` });
        await a.page.setViewportSize({ width: 844, height: 390 });
        await expect(a.page.locator('svg.cm-chessboard .marker-selected')).toHaveCount(1);
    }
    expect(await a.page.locator('.chess-clock--you .chess-clock__text').textContent()).toMatch(/^\d+:\d\d$/);
    await a.page.locator('.chess-phrase-toggle:visible').click();
    await expect(a.page.locator('.chess-phrases.is-open')).toBeVisible();
    await a.page.screenshot({ path: `${SHOTS}/landscape-phrases-844x390.png` });
    await a.context.close();
    await b.context.close();
});

test('bot game and a lesson are whole sideways', async ({ browser }) => {
    const touch = { hasTouch: true, isMobile: true };
    const a = await signedIn(browser, 'malika_sh', { width: 568, height: 320 }, touch);
    for (const [width, height] of SIZES) {
        await a.page.setViewportSize({ width, height });
        await a.page.goto(`${BASE}/uz/games/chess/bot?level=1&color=white&hint=1&warn=1&take=1`);
        await dismissConsent(a.page);
        await a.page.waitForSelector('.chess-play');
        await a.page.waitForTimeout(500);
        await fitsWithoutScroll(a.page, ['svg.cm-chessboard', '.chess-play__actions > .chess-btn']);
        await a.page.screenshot({ path: `${SHOTS}/landscape-bot-${width}x${height}.png` });
        await a.page.goto(`${BASE}/uz/games/chess/learn/rook`);
        await a.page.waitForSelector('svg.cm-chessboard');
        await a.page.waitForTimeout(500);
        await fitsWithoutScroll(a.page, ['svg.cm-chessboard']);
        await a.page.screenshot({ path: `${SHOTS}/landscape-lesson-${width}x${height}.png` });
    }
    await a.context.close();
});
