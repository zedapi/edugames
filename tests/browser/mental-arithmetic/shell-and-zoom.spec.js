import { expect, test } from '@playwright/test';

/**
 * The zoom control used to scale `#ma-stage` by the raw user percentage inside an
 * `overflow: hidden` box, so zooming in clipped the flash and zooming out dragged
 * the pinned example counter a third of the way into the board. Both are geometry
 * bugs: reasoning about the CSS cannot prove they are gone, only measuring can.
 */

const LOCALE = 'uz';
const PATH = `/${LOCALE}/games/mental-arithmetic`;
const SETTINGS_KEY = 'edugames:free-games:mental-arithmetic:settings';
const PLAYER_NAME_KEY = 'edugames:free-games:player-name';

// Group mode never opens a server round, so the geometry checks stay independent
// of the leaderboard. A slow flash leaves time to measure between terms.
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

/** Below 768px the page runs the fluid flow board instead of the fitted canvas. */
const isFlowViewport = (testInfo) => (testInfo.project.use.viewport?.width ?? 0) < 768;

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

async function startRun(page) {
    await page.locator('#ma-start-btn').click();
    await expect(page.locator('#ma-stage')).toBeVisible();
    // The first example is the first fully painted board state: flashExample()
    // writes the pinned counter and the term in the same synchronous block, so
    // this lands on both, microseconds apart.
    await expect(page.locator('#ma-term')).not.toBeEmpty();
}

async function openZoomPanel(page) {
    const panel = page.locator('#ma-zoom-group');
    if (!(await panel.isVisible())) {
        await page.locator('#ma-view-settings').click();
        await expect(panel).toBeVisible();
    }
}

/** The stage may be scaled, so its painted box is what has to stay inside. */
async function boxes(page) {
    return page.evaluate(() => {
        const rect = (selector) => {
            const element = document.querySelector(selector);
            if (!element) return null;
            const { top, right, bottom, left, width, height } = element.getBoundingClientRect();

            return { top, right, bottom, left, width, height };
        };

        return { shell: rect('#ma-shell'), stage: rect('#ma-stage'), progress: rect('#ma-progress'), topbar: rect('.game-play-topbar') };
    });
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

    test('keeps the stage inside the shell at every zoom step', async ({ page }, testInfo) => {
        test.skip(isFlowViewport(testInfo), 'below 768px the stage is not scaled and the shell scrolls instead');
        await openPage(page);
        await startRun(page);
        await openZoomPanel(page);

        const zoomIn = page.locator('#ma-zoom-in');
        const zoomOut = page.locator('#ma-zoom-out');
        const measured = [];

        // The ceiling is whatever headroom the fit left over, so on a viewport the
        // canvas already fills there is no zoom-in step at all — that is the
        // containment guarantee working, not a missing control.
        for (let step = 0; step < 12; step += 1) {
            const { shell, stage } = await boxes(page);
            measured.push(await page.locator('#ma-zoom-label').innerText());

            expect(stage.left, 'stage escapes the shell on the left').toBeGreaterThanOrEqual(shell.left - 1);
            expect(stage.right, 'stage escapes the shell on the right').toBeLessThanOrEqual(shell.right + 1);
            expect(stage.top, 'stage escapes the shell at the top').toBeGreaterThanOrEqual(shell.top - 1);
            expect(stage.bottom, 'stage escapes the shell at the bottom').toBeLessThanOrEqual(shell.bottom + 1);

            if (await zoomIn.isDisabled()) break;
            await zoomIn.click();
            await page.waitForTimeout(320);
        }

        for (let step = 0; step < 12; step += 1) {
            if (await zoomOut.isDisabled()) break;
            await zoomOut.click();
            await page.waitForTimeout(320);
            measured.push(await page.locator('#ma-zoom-label').innerText());

            const { shell, stage } = await boxes(page);
            expect(stage.left).toBeGreaterThanOrEqual(shell.left - 1);
            expect(stage.right).toBeLessThanOrEqual(shell.right + 1);
            expect(stage.bottom).toBeLessThanOrEqual(shell.bottom + 1);
        }

        expect(new Set(measured).size, 'no zoom step was reachable in either direction').toBeGreaterThan(1);
        expect(measured.at(-1)).toBe('60%');
    });

    test('keeps the example counter pinned to the shell corner while zooming out', async ({ page }, testInfo) => {
        test.skip(isFlowViewport(testInfo), 'below 768px the board is not sized, so the card offers no size row');
        await openPage(page);
        await startRun(page);
        await openZoomPanel(page);

        const atFullSize = await boxes(page);
        // A badge still out of the tree measures as a zero rect, and two zero
        // rects hold every offset below at every zoom.
        expect(atFullSize.progress.width, 'the pinned counter was not painted when the offsets were measured').toBeGreaterThan(0);

        const offsetRight = atFullSize.shell.right - atFullSize.progress.right;
        const offsetTop = atFullSize.progress.top - atFullSize.shell.top;

        const zoomOut = page.locator('#ma-zoom-out');
        for (let step = 0; step < 6; step += 1) {
            if (await zoomOut.isDisabled()) break;
            await zoomOut.click();
            await page.waitForTimeout(320);
        }

        const zoomedOut = await boxes(page);

        // The counter belongs to the shell, so scaling the stage must not move it.
        expect(Math.abs((zoomedOut.shell.right - zoomedOut.progress.right) - offsetRight)).toBeLessThanOrEqual(2);
        expect(Math.abs((zoomedOut.progress.top - zoomedOut.shell.top) - offsetTop)).toBeLessThanOrEqual(2);
    });

    test('never lets the stage paint over the header', async ({ page }, testInfo) => {
        test.skip(isFlowViewport(testInfo), 'below 768px the shell scrolls under a header that paints above it');
        await openPage(page);
        await startRun(page);
        await openZoomPanel(page);

        const zoomIn = page.locator('#ma-zoom-in');
        for (let step = 0; step < 12; step += 1) {
            if (await zoomIn.isDisabled()) break;
            await zoomIn.click();
            await page.waitForTimeout(320);
        }

        const { topbar, stage } = await boxes(page);
        expect(stage.top).toBeGreaterThanOrEqual(topbar.bottom - 1);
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

    test('runs the unscaled flow board on a phone', async ({ page }, testInfo) => {
        test.skip(!isFlowViewport(testInfo), 'the fitted canvas is covered by the zoom tests');
        await openPage(page);
        await startRun(page);

        const scale = await page.evaluate(() => window.getComputedStyle(document.querySelector('#ma-stage')).transform);
        const width = await page.evaluate(() => ({
            stage: document.querySelector('#ma-stage').getBoundingClientRect().width,
            shell: document.querySelector('#ma-shell').clientWidth,
        }));

        expect(['none', 'matrix(1, 0, 0, 1, 0, 0)']).toContain(scale);
        expect(width.stage).toBeLessThanOrEqual(width.shell + 1);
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
