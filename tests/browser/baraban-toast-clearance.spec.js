import { expect, test } from '@playwright/test';
import { openGame } from './support/game-pages.mjs';

const WIDTHS = [[768, 1024], [1366, 768], [390, 844]];

const showToast = (page) => page.evaluate(() => {
    const stack = document.getElementById('toastContainer');
    const toast = document.createElement('div');
    toast.className = 'baraban-toast baraban-toast--info';
    toast.textContent = 'Savol yangilandi';
    stack.appendChild(toast);

    return toast.className;
});

for (const size of WIDTHS) {
    test(`the wheel notice stands clear of the cookie notice at ${size[0]}px`, async ({ page }) => {
        await openGame(page, { game: 'baraban', size, consent: 'standing' });

        await expect(page.locator('#cookieConsentBanner')).toBeVisible();
        await showToast(page);

        const toast = page.locator('.baraban-toast--info');
        await expect(toast).toBeVisible();

        const covered = await toast.evaluate((node) => {
            const box = node.getBoundingClientRect();
            const points = [
                [box.left + 8, box.top + 8],
                [box.left + box.width / 2, box.top + box.height / 2],
                [box.right - 8, box.bottom - 8],
            ];

            node.style.pointerEvents = 'auto';

            return points.filter(([x, y]) => ! node.contains(document.elementFromPoint(x, y))).length;
        });

        expect(covered).toBe(0);
    });
}

for (const size of [[320, 568], [390, 844], [844, 390]]) {
    for (const theme of ['light', 'dark']) {
        test(`the wheel notice over an open question stands clear of a standing cookie notice at ${size.join('x')} ${theme}`, async ({ page }) => {
            await openGame(page, { game: 'baraban', size, theme, consent: 'standing' });

            const banner = page.locator('#cookieConsentBanner');
            await expect(banner).toBeVisible();
            await page.locator('#questionModal').evaluate((modal) => {
                modal.hidden = false;
                modal.classList.remove('is-hidden');
            });
            await showToast(page);

            const notice = await page.locator('.baraban-toast--info').boundingBox();
            const header = await page.locator('.baraban-question-modal__header').boundingBox();
            const consent = await banner.boundingBox();

            expect(notice.y).toBeGreaterThanOrEqual(0);
            expect(notice.y + notice.height).toBeLessThanOrEqual(header.y + header.height);
            expect(notice.y + notice.height).toBeLessThanOrEqual(consent.y);
        });
    }
}
