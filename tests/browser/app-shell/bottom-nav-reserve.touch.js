import { expect, test } from '@playwright/test';

const LOCALE = process.env.APP_SHELL_LOCALE || 'uz';
const CONSENT_KEY = 'edugames:cookie-consent';
const CONSENT_VERSION = '2026-07-18';

// `materials.*` and `checkout.*` load materials.css, which once redefined the shell's
// bottom padding below 380px and hid the last row behind the fixed nav.
const SHELL_PAGES = [
    ['public materials', `/${LOCALE}/materials/public`],
    ['blog', `/${LOCALE}/blog`],
];

async function openShellPage(page, url) {
    await page.addInitScript(({ key, version }) => {
        window.localStorage.setItem(key, JSON.stringify({
            version,
            analytics: true,
            decidedAt: new Date(0).toISOString(),
        }));
    }, { key: CONSENT_KEY, version: CONSENT_VERSION });

    await page.goto(url, { waitUntil: 'domcontentloaded' });
    await page.locator('.app-shell-content').waitFor();
}

async function scrollShellToBottom(page) {
    await page.evaluate(async () => {
        const scroller = document.querySelector('.app-shell-main');
        const target = scroller && scroller.scrollHeight > scroller.clientHeight
            ? scroller
            : document.documentElement;

        for (let i = 0; i < 3; i++) {
            target.scrollTop = target.scrollHeight;
            await new Promise((resolve) => setTimeout(resolve, 200));
        }
    });
}

for (const [label, url] of SHELL_PAGES) {
    test(`${label} reserves the bottom nav height in the shell padding`, async ({ page }) => {
        await openShellPage(page, url);

        const reserve = await page.evaluate(() => {
            const content = document.querySelector('.app-shell-content');
            const px = (value) => Number.parseFloat(value) || 0;

            return {
                paddingBottom: px(getComputedStyle(content).paddingBottom),
                navHeight: px(getComputedStyle(document.documentElement)
                    .getPropertyValue('--app-bottom-nav-height')) * 16,
                navVisible: !!document.querySelector('.mobile-bottom-nav')?.getBoundingClientRect().height,
            };
        });

        expect(reserve.navVisible).toBe(true);
        expect(reserve.navHeight).toBeGreaterThan(0);
        expect(reserve.paddingBottom).toBeGreaterThanOrEqual(reserve.navHeight);
    });
}

test('the public materials paginator stays tappable above the bottom nav', async ({ page }) => {
    await openShellPage(page, `/${LOCALE}/materials/public`);

    const next = page.locator('nav[aria-label] a[rel="next"]').first();
    await expect(next).toBeVisible();
    await next.scrollIntoViewIfNeeded();
    await scrollShellToBottom(page);
    await next.scrollIntoViewIfNeeded();

    const geometry = await page.evaluate(() => {
        const link = document.querySelector('nav[aria-label] a[rel="next"]');
        const nav = document.querySelector('.mobile-bottom-nav');

        return {
            linkBottom: link.getBoundingClientRect().bottom,
            navTop: nav.getBoundingClientRect().top,
        };
    });

    expect(geometry.linkBottom).toBeLessThanOrEqual(geometry.navTop);

    await next.tap();
    await page.waitForURL(/[?&]page=2\b/);
});
