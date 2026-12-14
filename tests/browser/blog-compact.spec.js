import { expect, test } from '@playwright/test';

const BASE_URL = process.env.BASE_URL ?? 'http://127.0.0.1:8000';

async function assertNoHorizontalOverflow(page) {
    const overflow = await page.evaluate(() => ({
        clientWidth: document.documentElement.clientWidth,
        scrollWidth: document.documentElement.scrollWidth,
    }));

    expect(overflow.scrollWidth).toBeLessThanOrEqual(overflow.clientWidth + 1);
}

test.describe('compact blog cards', () => {
    test('keeps the blog index cards compact on desktop and mobile', async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await page.goto(`${BASE_URL}/uz/blog`);

        const cards = page.locator('.dashboard-subcard').filter({ has: page.locator('a[href*="/uz/blog/"]') });
        await expect(cards.first()).toBeVisible();

        const desktopBox = await cards.first().boundingBox();
        expect(desktopBox.width).toBeLessThanOrEqual(380);
        await expect(cards.first().locator('.line-clamp-2').first()).toBeVisible();
        await assertNoHorizontalOverflow(page);

        await page.setViewportSize({ width: 390, height: 844 });
        await page.reload();

        const mobileBox = await cards.first().boundingBox();
        expect(mobileBox.width).toBeLessThanOrEqual(360);
        await assertNoHorizontalOverflow(page);
    });

    test('uses compact related links, a header back tile and one category link', async ({ page }) => {
        await page.setViewportSize({ width: 1366, height: 900 });
        await page.goto(`${BASE_URL}/uz/blog`);

        await page.locator('.dashboard-subcard a[href*="/uz/blog/"]').first().click();
        await page.waitForLoadState('networkidle');

        await expect(page.getByText('Blogga qaytish')).toHaveCount(0);
        await expect(page.locator('article h1')).toBeVisible();
        // The category is back as one link in the metadata line (never the
        // detached chip this case was written against), so it is expected once.
        await expect(page.locator('article a').filter({ hasText: "Ta'lim va AI yangiliklari" })).toHaveCount(1);

        const relatedItems = page.locator('.blog-related-item');
        await expect(relatedItems.first()).toBeVisible();
        await expect(relatedItems.first().locator('img')).toHaveCount(0);

        const relatedBox = await relatedItems.first().boundingBox();
        expect(relatedBox.height).toBeLessThanOrEqual(180);
        await assertNoHorizontalOverflow(page);

        await page.setViewportSize({ width: 390, height: 844 });
        await page.evaluate(() => localStorage.setItem('edugames:theme', 'dark'));
        await page.reload();

        await expect(page.locator('.blog-related-item').first()).toBeVisible();
        await assertNoHorizontalOverflow(page);
    });
});
