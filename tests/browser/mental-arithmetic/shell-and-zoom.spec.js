import { expect, test } from '@playwright/test';

const LOCALE = 'uz';
const PATH = `/${LOCALE}/games/mental-arithmetic`;
const SETTINGS_KEY = 'edugames:free-games:mental-arithmetic:settings';
const PLAYER_NAME_KEY = 'edugames:free-games:player-name';

const SETTINGS = {
    method: 'group',
    operation: 'addsub',
    law: 'simple',
    digits: 1,
    numbers: 2,
    examples: 5,
    pause_ms: 4000,
    soundEnabled: false,
    volumePercent: 0,
    zoomPercent: 100,
};

async function openPage(page, { theme = 'light', dismissConsent = true, settings = SETTINGS } = {}) {
    await page.addInitScript(({ settingsKey, settings: seed, nameKey, theme: mode }) => {
        window.localStorage.setItem(settingsKey, JSON.stringify(seed));
        window.localStorage.setItem(nameKey, 'QA Browser');
        window.localStorage.setItem('edugames:theme', mode);
    }, { settingsKey: SETTINGS_KEY, settings, nameKey: PLAYER_NAME_KEY, theme });

    await page.goto(PATH, { waitUntil: 'domcontentloaded' });
    await page.locator('.free-game-app').waitFor();

    if (!dismissConsent) return;

    const banner = page.locator('#cookieConsentBanner');
    if (await banner.count() && await banner.isVisible()) {
        const accept = banner.locator('button', { hasText: /.+/ }).first();
        if (await accept.count()) await accept.click({ force: true }).catch(() => {});
    }
}

test.describe('mental arithmetic standalone shell', () => {
    test('renders outside the dashboard shell with a centred wordmark', async ({ page }) => {
        await openPage(page);

        await expect(page.locator('.game-play-topbar')).toBeVisible();
        await expect(page.locator('#ma-shell')).toBeVisible();
        await expect(page.locator('.app-sidebar')).toHaveCount(0);
        await expect(page.locator('.mobile-bottom-nav')).toHaveCount(0);
        await expect(page.locator('h1.sr-only')).toHaveCount(1);

        const centres = await page.evaluate(() => {
            const bar = document.querySelector('.game-play-topbar').getBoundingClientRect();
            const brand = document.querySelector('.game-play-topbar__brand').getBoundingClientRect();

            return { bar: bar.left + bar.width / 2, brand: brand.left + brand.width / 2, barHeight: bar.height };
        });

        expect(Math.abs(centres.brand - centres.bar)).toBeLessThanOrEqual(2);
        expect(centres.barHeight).toBeGreaterThan(40);
    });

    test('keeps the start button reachable under an open consent banner', async ({ page }) => {
        // The consent banner lifts itself by --app-bottom-nav-height even on a
        // layout with no bottom nav. Without the matching reserve the last
        // element of the settings form is unreachable at maximum scroll — this is
        // exactly how the start button became untappable for first-time visitors.
        await openPage(page, { dismissConsent: false });

        const banner = page.locator('#cookieConsentBanner');
        await expect(banner).toBeVisible();

        const start = page.locator('#ma-start-btn');
        await start.scrollIntoViewIfNeeded();

        const clear = await page.evaluate(() => {
            const button = document.querySelector('#ma-start-btn').getBoundingClientRect();
            const consent = document.querySelector('#cookieConsentBanner').getBoundingClientRect();

            return { gap: consent.top - button.bottom, buttonBottom: button.bottom };
        });

        expect(clear.gap, 'the start button sits under the consent banner').toBeGreaterThanOrEqual(0);
        await expect(start).toBeEnabled();
    });

    test('tells the player when the leaderboard refused the result', async ({ page }) => {
        // A refused submission used to disappear silently, so a throttled or
        // expired round looked exactly like a saved one.
        // The term is cleared between flashes, so an empty-to-filled transition
        // is one term; polling for the value alone would collapse a repeat.
        await page.addInitScript(() => {
            window.__flashed = [];
            let previous = '';
            window.setInterval(() => {
                const text = document.getElementById('ma-term')?.textContent ?? '';
                if (text !== '' && previous === '') window.__flashed.push(text);
                previous = text;
            }, 40);
        });

        await page.route('**/api/free-games/mental-arithmetic/rankings', (route) => (
            route.request().method() === 'POST'
                ? route.fulfill({ status: 429, contentType: 'application/json', body: JSON.stringify({ ok: false, error: 'Too many requests' }) })
                : route.continue()
        ));

        await openPage(page, { settings: { ...SETTINGS, method: 'individual', examples: 5, pause_ms: 500 } });
        await page.locator('#ma-start-btn').click();

        const answer = page.locator('#ma-answer');
        for (let example = 0; example < 5; example += 1) {
            await expect(answer).toBeVisible({ timeout: 30_000 });

            const sum = await page.evaluate(() => {
                const terms = window.__flashed.splice(0);

                return terms.reduce((total, term) => total + Number(term.replace('−', '-').replace('+', '')), 0);
            });

            await page.locator('#ma-answer-input').fill(String(sum));
            await page.locator('#ma-keypad .ma-key[data-key="ok"]').click();
            await expect(answer).toBeHidden({ timeout: 30_000 });
        }

        const error = page.locator('#ma-submit-error');
        await expect(error).toBeVisible({ timeout: 30_000 });
        await expect(error).not.toBeEmpty();
    });

    test('paints the dark wordmark in dark mode', async ({ page }) => {
        await openPage(page, { theme: 'dark' });

        await expect(page.locator('html')).toHaveClass(/dark/);
        await expect(page.locator('.game-play-topbar__logo--dark')).toBeVisible();
        await expect(page.locator('.game-play-topbar__logo--light')).toBeHidden();
    });
});
