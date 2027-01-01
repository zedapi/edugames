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
