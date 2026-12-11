import { expect, test } from '@playwright/test';

const WIDTHS = [
    { name: 'phone', width: 390, height: 844 },
    { name: 'tablet', width: 768, height: 1024 },
    { name: 'desktop', width: 1440, height: 900 },
];

const EMAIL = process.env.SPEED_READING_EMAIL || '';
const PASSWORD = process.env.SPEED_READING_PASSWORD || '';

async function signIn(page) {
    await page.goto('/uz/login');
    await page.fill('input[name="email"]', EMAIL);
    await page.fill('input[name="password"]', PASSWORD);
    await Promise.all([
        page.waitForLoadState('networkidle'),
        page.click('button[type="submit"]'),
    ]);
}

// A page that scrolls sideways on a phone is the defect this work was about, so
// every screen is measured rather than eyeballed.
async function expectNoHorizontalScroll(page) {
    const overflow = await page.evaluate(() => ({
        scroll: document.documentElement.scrollWidth,
        client: document.documentElement.clientWidth,
    }));

    expect(overflow.scroll, `horizontal overflow: ${overflow.scroll} > ${overflow.client}`)
        .toBeLessThanOrEqual(overflow.client + 1);
}

for (const viewport of WIDTHS) {
    test.describe(`${viewport.name} (${viewport.width}px)`, () => {
        test.use({ viewport: { width: viewport.width, height: viewport.height } });

        test('the passage list fits its viewport', async ({ page }) => {
            await page.goto('/uz/games/speed-reading');
            await expect(page.locator('h1')).toBeVisible();
            await expectNoHorizontalScroll(page);
        });

        test('the authoring form fits its viewport and counts what is typed', async ({ page }) => {
            test.skip(EMAIL === '' || PASSWORD === '', 'no staging credentials given');

            await signIn(page);
            await page.goto('/uz/games/speed-reading/create');

            await expect(page.locator('#passage-title')).toBeVisible();
            await expect(page.locator('#generate-topic')).toBeVisible();

            await page.fill('#passage-title', 'Kuzgi bog');
            await expect(page.getByText('9/120')).toBeVisible();

            await page.fill('#passage-body', 'bir ikki uch tort besh');
            await expect(page.getByText('5', { exact: false }).first()).toBeVisible();

            await expectNoHorizontalScroll(page);
        });

        test('the reading history fits its viewport', async ({ page }) => {
            test.skip(EMAIL === '' || PASSWORD === '', 'no staging credentials given');

            await signIn(page);
            await page.goto('/uz/games/speed-reading/history');
            await expect(page.locator('h1')).toBeVisible();
            await expectNoHorizontalScroll(page);
        });
    });
}
