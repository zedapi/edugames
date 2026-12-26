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

// The reading screen is the measured surface of this game: the dialog has to ask
// for a length, the start has to be counted in, and only the word the reader is on
// may answer a tap. Public passages need no credentials, so this runs everywhere.
test.describe('the reading screen', () => {
    test.use({ viewport: { width: 1280, height: 860 } });

    test('asks for a length, counts in, and walks the words in order', async ({ page }) => {
        await page.goto('/uz/games/speed-reading');
        await dismissConsent(page);

        const firstCard = page.locator('article a[href*="/games/speed-reading/"]').first();
        test.skip(await firstCard.count() === 0, 'no public passage on this host');

        await firstCard.click();
        await page.waitForURL(/\/games\/speed-reading\/[^/]+$/);
        await dismissConsent(page);

        const dialog = page.getByRole('dialog').filter({ hasText: /./ }).first();
        await expect(dialog).toBeVisible();

        const oneMinute = dialog.locator('.game-setup__options--time .game-setup__option').nth(1);
        await oneMinute.click();
        await expect(oneMinute).toHaveAttribute('aria-pressed', 'true');

        await dialog.locator('button.game-setup__start').click();

        await expect(page.locator('.sread-countdown')).toBeVisible();
        await expect(page.locator('.sread-word--current')).toBeVisible({ timeout: 10000 });

        const words = page.locator('.sread-word');
        await expect(words.first()).toBeEnabled();
        await expect(words.nth(2)).toBeDisabled();

        await words.first().click();
        await expect(words.first()).toHaveClass(/sread-word--correct/);
        await expect(words.nth(1)).toHaveClass(/sread-word--current/);

        await expectNoHorizontalScroll(page);

        // finishing hands the numbers to a dialog, not to a panel under the text; a guest
        // gets the same dialog with the line that says the reading was not kept.
        // The bar holds a hidden Start beside the visible Finish, both brand buttons.
        await page.locator('.sread-controls .sread-button--brand:visible').click();

        await expect(page.locator('#speedReadingResult [data-result-score]')).toBeVisible({ timeout: 10000 });
        await expect(page.locator('#speedReadingResult .game-result__fact').first()).toBeVisible();

        const notSaved = page.locator('[data-sread-line="unsaved"]');
        await expect(notSaved).toBeVisible({ visible: EMAIL === '' || PASSWORD === '' });
    });

    test('resizes the text from the bar and keeps the choice', async ({ page }) => {
        await page.goto('/uz/games/speed-reading');
        await dismissConsent(page);

        const firstCard = page.locator('article a[href*="/games/speed-reading/"]').first();
        test.skip(await firstCard.count() === 0, 'no public passage on this host');

        await firstCard.click();
        await page.waitForURL(/\/games\/speed-reading\/[^/]+$/);

        // the start dialog opens over the page, and its backdrop swallows bar clicks
        await page.keyboard.press('Escape');
        await expect(page.getByRole('dialog')).toBeHidden();

        const measure = () => page.locator('.sread-text').evaluate(
            (node) => Number.parseFloat(window.getComputedStyle(node).fontSize),
        );

        const before = await measure();
        await page.locator('.game-play-topbar__end button').nth(1).click();
        expect(await measure()).toBeGreaterThan(before);

        await page.reload();
        expect(await measure()).toBeGreaterThan(before);
    });
});

// AC-15 / retro-12: the board's cold-cache weight, counted as raw bytes against the one
// number the application states it in (`speech.page_byte_budget`, 1.5 MB), through a real
// origin that honours `Range`. A served harness cannot answer this: it rewrites every
// response, so the figure it produces is the harness's, not the page's.
//
// Measured on lara.edugames.uz 2026-12-22: 958,930 bytes over 23 requests, 61 % of the
// budget, and the media origin answered 206. That host was serving the release before the
// read-aloud board, so the figure is the tap board's; re-run it after the board ships,
// because the speech bundle is what the remaining 39 % has to hold.
test.describe('the reading board stays inside its byte budget', () => {
    test.use({ viewport: { width: 390, height: 844 } });

    const BUDGET = Number(process.env.SPEECH_PAGE_BYTE_BUDGET || 1572864);

    test('loads under the budget on a cold cache, counting every request', async ({ page, context }) => {
        const seen = new Map();

        page.on('response', async (response) => {
            const url = response.url();

            if (seen.has(url)) {
                return;
            }

            const length = Number(response.headers()['content-length'] || 0);
            const body = length > 0 ? length : await response.body().then((buffer) => buffer.length, () => 0);

            seen.set(url, body);
        });

        // Cold means cold: a warm cache answers from disk and counts nothing.
        await context.clearCookies();
        await page.goto('/uz/games/speed-reading');
        await dismissConsent(page);

        const firstCard = page.locator('article a[href*="/games/speed-reading/"]').first();
        test.skip(await firstCard.count() === 0, 'no public passage on this host');

        seen.clear();
        await firstCard.click();
        await page.waitForURL(/\/games\/speed-reading\/[^/]+$/);
        await page.waitForLoadState('networkidle');

        const total = [...seen.values()].reduce((sum, bytes) => sum + bytes, 0);
        const heaviest = [...seen.entries()]
            .sort((left, right) => right[1] - left[1])
            .slice(0, 6)
            .map(([url, bytes]) => `${Math.round(bytes / 1024)}KB ${new URL(url).pathname}`);

        // Reported whether it passes or fails: the next change to this page needs the
        // breakdown, not only the verdict.
        console.log(`requests=${seen.size} bytes=${total} budget=${BUDGET}\n  ${heaviest.join('\n  ')}`);

        expect(total, `cold-cache bytes over budget; heaviest: ${heaviest.join(', ')}`).toBeLessThanOrEqual(BUDGET);
    });

    test('serves its media through an origin that honours Range', async ({ page, request }) => {
        await page.goto('/uz/games/speed-reading');
        await dismissConsent(page);

        const firstCard = page.locator('article a[href*="/games/speed-reading/"]').first();
        test.skip(await firstCard.count() === 0, 'no public passage on this host');

        await firstCard.click();
        await page.waitForURL(/\/games\/speed-reading\/[^/]+$/);

        const asset = await page.evaluate(() => performance.getEntriesByType('resource')
            .map((entry) => entry.name)
            .find((name) => /\.(mp3|webp|png|woff2)$/.test(name)));

        test.skip(!asset, 'the board loaded no ranged media on this host');

        // The budget is only meaningful on an origin that can serve a partial body: a
        // 200 to a Range request means the whole file travels whatever the player asks.
        const partial = await request.get(asset, { headers: { Range: 'bytes=0-15' } });

        expect(partial.status(), `${asset} answered a Range request with ${partial.status()}`).toBe(206);
        expect((await partial.body()).length).toBeLessThanOrEqual(16);
    });
});
