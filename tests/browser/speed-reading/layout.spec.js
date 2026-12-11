import { expect, test } from '@playwright/test';

const WIDTHS = [
    { name: 'phone', width: 390, height: 844 },
    { name: 'tablet', width: 768, height: 1024 },
    { name: 'desktop', width: 1440, height: 900 },
];

const EMAIL = process.env.SPEED_READING_EMAIL || '';
const PASSWORD = process.env.SPEED_READING_PASSWORD || '';

// The consent banner sits over the page until it is answered, and the sign-in
// form takes a login identifier rather than an e-mail field.
async function dismissConsent(page) {
    const accept = page.locator('#cookieConsentBanner button').first();

    if (await accept.count()) {
        await accept.click({ timeout: 2000 }).catch(() => {});
    }
}

async function signIn(page) {
    await page.goto('/uz/login');
    await dismissConsent(page);
    await page.fill('#username', EMAIL);
    await page.fill('#password', PASSWORD);
    await page.click('form[action$="/login"] button[type="submit"]');
    await page.waitForURL((url) => !url.pathname.endsWith('/login'), { timeout: 20000 });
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
            await dismissConsent(page);
            await expect(page.locator('h1')).toBeVisible();
            await expectNoHorizontalScroll(page);
        });

        test('the authoring form fits its viewport and counts what is typed', async ({ page }) => {
            test.skip(EMAIL === '' || PASSWORD === '', 'no staging credentials given');

            await signIn(page);
            await page.goto('/uz/games/speed-reading/create');
            await dismissConsent(page);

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
            await dismissConsent(page);
            await expect(page.locator('h1')).toBeVisible();
            await expectNoHorizontalScroll(page);
        });
    });
}
