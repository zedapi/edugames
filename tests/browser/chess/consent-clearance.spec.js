import { expect, test } from '@playwright/test';
import { BASE, QA } from './support.js';

const SIZES = [[1280, 800], [568, 320], [667, 375], [740, 300], [844, 390], [932, 430]];
const PROBES = ['a1', 'c1', 'e1', 'h1', 'd4', 'e4', 'a8', 'e8', 'h8'];
const USER = process.env.CHESS_CLEARANCE_USER || 'temur_a';

test('the consent notice never covers a board square on a play page', async ({ browser }) => {
    for (const [width, height] of SIZES) {
        const context = await browser.newContext({ storageState: `${QA}/state-${USER}.json`, viewport: { width, height } });
        const page = await context.newPage();
        await page.goto(`${BASE}/uz/games/chess/bot?level=1`);
        await page.evaluate(() => window.edugamesCookieConsent?.reset?.());
        await page.reload();
        await page.waitForSelector('rect[data-square="e1"]');
        await expect(page.locator('#cookieConsentBanner')).toBeVisible();
        const covered = await page.evaluate((squares) => squares.filter((square) => {
            const box = document.querySelector(`rect[data-square="${square}"]`)?.getBoundingClientRect();
            if (!box) return true;
            const top = document.elementFromPoint(box.x + box.width / 2, box.y + box.height / 2);
            return !top || !!top.closest('#cookieConsentBanner');
        }), PROBES);
        expect(covered, `${width}x${height}`).toEqual([]);
        const board = await page.locator('rect[data-square="e1"]').evaluate((node) => {
            const box = node.closest('svg').getBoundingClientRect();
            return { top: box.top, bottom: box.bottom };
        });
        expect(board.top, `${width}x${height} top`).toBeGreaterThanOrEqual(-1);
        expect(board.bottom, `${width}x${height} bottom`).toBeLessThanOrEqual(height + 1);
        await context.close();
    }
});
