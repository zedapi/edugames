import { expect, test } from '@playwright/test';
import { openPage, openRound } from './support/tug-round.mjs';

/**
 * Nothing on the page moves by itself: not while it arrives, not when a round begins and not
 * when the clock ends it.
 */
const LIMIT = 0.02;

const LONG = ['Quyidagi davlat arboblaridan qaysi biri Markaziy Osiyoda birinchi bo\'lib markazlashgan davlat barpo etgan va poytaxtini Samarqandga ko\'chirgan?', ['Sohibqiron Amir Temur', 'Zahiriddin Muhammad Bobur', 'Shohruh Mirzo', 'Husayn Boyqaro']];

const watchShifts = (page) => page.addInitScript(() => {
    window.__shifts = [];
    new PerformanceObserver((list) => {
        for (const entry of list.getEntries()) {
            window.__shifts.push({ value: entry.value, pressed: entry.hadRecentInput, nodes: entry.sources.map(({ node }) => node?.id || node?.className || node?.nodeName) });
        }
    }).observe({ type: 'layout-shift', buffered: true });
});

const shifts = async (page) => {
    await page.waitForTimeout(300);

    return page.evaluate(() => window.__shifts.splice(0));
};

const expectStill = (found) => expect(found.reduce((sum, { value }) => sum + value, 0), JSON.stringify(found)).toBeLessThan(LIMIT);

// The parser waits for each of these, so the browser paints the page as far as it has arrived.
const arriveInParts = (html) => ['<div class="setup-steps"', '<div class="setup-nav"', '<main class="game-shell"']
    .reduce((whole, mark, index) => whole.replace(mark, `<script src="/pause-${index}.js"></script>${mark}`), html);

const holdParts = async (page) => {
    await page.route('**/pause-*.js', async (route) => {
        await new Promise((resolve) => { setTimeout(resolve, 300); });
        await route.fulfill({ status: 200, contentType: 'text/javascript', body: '' });
    });
};

const holdScripts = (page) => page.route('**/build/assets/*.js', async (route) => {
    await new Promise((resolve) => { setTimeout(resolve, 700); });
    await route.fallback();
});

for (const [width, height] of [[390, 844], [844, 390], [800, 1280]]) {
    test.describe(`${width}x${height}`, () => {
        test.use({ viewport: { width, height }, hasTouch: true, isMobile: true });

        for (const notice of [true, false]) {
            test(`the setup window stands where it first shows while the page arrives, notice ${notice ? 'open' : 'closed'}`, async ({ page }) => {
                await watchShifts(page);
                await holdParts(page);
                await openPage(page, { mode: 'math', notice, shape: arriveInParts });
                await expect(page.locator('#startScreen .start-modal')).toBeVisible();
                expectStill(await shifts(page));
            });

            test(`the game's script moves nothing when it comes late, notice ${notice ? 'open' : 'closed'}`, async ({ page }) => {
                await watchShifts(page);
                await holdScripts(page);
                await openPage(page, { mode: 'math', notice });
                await expect(page.locator('#startGameBtn')).toBeEnabled();
                expectStill(await shifts(page));
            });
        }
    });
}

for (const mode of ['math', 'quiz']) {
    test.describe(`a ${mode} round on a sideways phone`, () => {
        test.use({ viewport: { width: 844, height: 390 }, hasTouch: true, isMobile: true });

        test('begins and runs out of time without a jump', async ({ page }) => {
            await watchShifts(page);
            await openRound(page, { mode, operation: mode === 'math' ? '+' : '', hurry: false, ...(mode === 'quiz' ? { question: LONG } : {}) });
            const begun = (await shifts(page)).filter(({ pressed }) => ! pressed);
            expectStill(begun);

            await page.evaluate(() => {
                const now = Date.now.bind(Date);
                Date.now = () => now() + 61_000;
            });
            await expect(page.locator('#winnerDisplay')).toBeVisible();
            await page.waitForTimeout(400);
            expectStill(await shifts(page));
        });
    });
}

test.use({ hasTouch: true });

test('the clock is written once a second, not at every tick', async ({ page }) => {
    await openRound(page, { mode: 'math', operation: '+' });
    const writes = await page.locator('#gameTimer').evaluate(async (clock) => {
        let count = 0;
        const observer = new MutationObserver((changes) => { count += changes.length; });
        observer.observe(clock, { childList: true, characterData: true, subtree: true });
        await new Promise((resolve) => { setTimeout(resolve, 2_000); });
        observer.disconnect();

        return count;
    });

    expect(writes).toBeGreaterThan(0);
    expect(writes).toBeLessThanOrEqual(3);
});
