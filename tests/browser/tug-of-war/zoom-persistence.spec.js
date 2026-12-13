import { expect, test } from '@playwright/test';

const DEMO_URL = '/uz/games/tug-of-war/chemistry';
const SETTINGS_KEY = 'edugames:tug-of-war:settings';

async function seedZoom(page, percent) {
    await page.addInitScript(({ key, value }) => {
        window.localStorage.setItem(key, JSON.stringify({ boardZoomPercent: value }));
    }, { key: SETTINGS_KEY, value: percent });
}

async function openDemo(page) {
    await page.goto(DEMO_URL, { waitUntil: 'domcontentloaded' });
    await page.locator('#startScreen').waitFor();
    await page.evaluate(() => {
        document.querySelector('[data-cookie-consent="accept"]')?.click();
    });
    await expect(page.locator('#cookieConsentBanner')).toBeHidden();
    await page.waitForTimeout(400);
}

async function startRound(page) {
    for (let step = 0; step < 6; step++) {
        const next = page.locator('#setupNextBtn');
        if (!(await next.isVisible().catch(() => false))) break;
        await next.click();
        await page.waitForTimeout(150);
    }

    await page.locator('#startGameBtn').click();
    await expect(page.locator('#startScreen')).toBeHidden();
    await page.locator('#leftQuizKeypad .quiz-btn').first().waitFor({ timeout: 60_000 });
    await page.waitForTimeout(600);
}

// The collapsed cluster stays visible and swallows the pointer, so the panel is
// opened by its own class rather than by the zoom button's visibility.
async function openViewControls(page) {
    if (await page.locator('#viewControls.is-collapsed').count() === 0) return;

    await page.locator('#viewSettingsBtn').click();
    await expect(page.locator('#viewControls')).not.toHaveClass(/is-collapsed/);
}

// --game-scale and --modal-scale are read from the inline style the fit writes,
// never through getComputedStyle: an unregistered custom property hands back
// its token stream rather than a number.
const zoomState = (key) => {
    const value = (el, name) => parseFloat(el?.style.getPropertyValue(name) || '');
    const stage = document.getElementById('gameStage');
    const modal = document.querySelector('#startScreen .modal-content');
    let stored;

    try {
        stored = JSON.parse(window.localStorage.getItem(key) || '{}').boardZoomPercent;
    } catch (_) {
        stored = undefined;
    }

    return {
        label: document.getElementById('zoomLabel')?.textContent || '',
        gameScale: value(stage, '--game-scale'),
        modalScale: value(modal, '--modal-scale'),
        boardWidth: document.getElementById('gameBoard').getBoundingClientRect().width,
        stored,
        zoomOutDisabled: document.getElementById('zoomOutBtn').disabled,
    };
};

const percent = (label) => Number(String(label).replace('%', ''));

test.describe('the zoom readout and what is rendered', () => {
    test.use({ viewport: { width: 900, height: 700 } });

    // The render ceiling is the fit (O-374), so a percentage above it is never
    // displayed: the proportion is read from the default, which every ceiling
    // admits, rather than from a stored 140 the fit refuses to paint.
    test('move together while the setup modal binds', async ({ page }) => {
        await seedZoom(page, 100);
        await openDemo(page);
        await openViewControls(page);

        const before = await page.evaluate(zoomState, SETTINGS_KEY);

        expect(before.label).toBe('100%');
        expect(before.gameScale).toBeGreaterThan(0);
        expect(before.modalScale).toBeCloseTo(1, 3);

        await page.locator('#zoomOutBtn').click();
        await page.waitForTimeout(400);

        const after = await page.evaluate(zoomState, SETTINGS_KEY);

        expect(percent(after.label)).toBe(percent(before.label) - 10);
        expect(after.stored).toBe(90);
        expect(after.modalScale).toBeCloseTo(0.9, 3);

        // One press, one proportion: the scale and the board move by exactly
        // the ratio the readout claims. A bound applied to the scale but not
        // to the readout freezes these two while the label walks down.
        expect(after.gameScale / before.gameScale).toBeCloseTo(90 / 100, 3);
        expect(after.boardWidth / before.boardWidth).toBeCloseTo(90 / 100, 2);
    });
});

// Starting a round takes the page fullscreen, and a fullscreen window refuses
// every resize (Browser.setWindowBounds), so the round leaves fullscreen before
// the viewport moves. The window also starts wide and comes back wide: the
// finding only shows once a raised floor drops away again.
test.describe('the derived zoom floor', () => {
    test.use({ viewport: { width: 1280, height: 800 } });

    test('raises the display without reaching the teacher stored choice', async ({ page }) => {
        await seedZoom(page, 60);
        await openDemo(page);
        await startRound(page);
        await page.evaluate(() => document.fullscreenElement && document.exitFullscreen());
        await page.waitForTimeout(600);
        await openViewControls(page);

        expect((await page.evaluate(zoomState, SETTINGS_KEY)).label).toBe('60%');

        await page.setViewportSize({ width: 360, height: 640 });
        await page.waitForTimeout(1200);

        const raised = await page.evaluate(zoomState, SETTINGS_KEY);

        expect(percent(raised.label), 'the target-size floor has to raise the display').toBeGreaterThan(60);
        expect(raised.stored, 'the floor is not a teacher choice').toBe(60);

        // What is rendered follows the readout, not the stored number: the
        // modal scale is the raised percent, so a surface left on the stored
        // value disagrees with the label a teacher reads.
        expect(raised.modalScale, 'the rendered scale follows the readout')
            .toBeCloseTo(percent(raised.label) / 100, 2);

        await page.setViewportSize({ width: 1280, height: 800 });
        await expect.poll(
            async () => (await page.evaluate(zoomState, SETTINGS_KEY)).label,
            { timeout: 15_000 },
        ).toBe('60%');

        const wide = await page.evaluate(zoomState, SETTINGS_KEY);

        expect(wide.stored).toBe(60);
        expect(wide.zoomOutDisabled).toBe(true);

        // Back under a raised floor, a step starts from the number on screen
        // and is what gets written: a base taken from storage would move the
        // readout by less than one step, or not at all.
        await page.setViewportSize({ width: 360, height: 640 });
        await page.waitForTimeout(1200);

        const raisedAgain = await page.evaluate(zoomState, SETTINGS_KEY);
        const underFloor = percent(raisedAgain.label);

        expect(underFloor, 'the floor has to be raised again').toBeGreaterThan(60);

        await page.locator('#zoomInBtn').click();
        await page.waitForTimeout(400);

        const stepped = await page.evaluate(zoomState, SETTINGS_KEY);

        expect(percent(stepped.label)).toBe(underFloor + 10);
        expect(stepped.stored).toBe(underFloor + 10);
        expect(stepped.gameScale / raisedAgain.gameScale, 'the board follows the readout')
            .toBeCloseTo((underFloor + 10) / underFloor, 3);
    });

    test('never becomes the stored value', async ({ page }) => {
        await seedZoom(page, 70);
        await openDemo(page);
        await startRound(page);
        await page.evaluate(() => document.fullscreenElement && document.exitFullscreen());
        await page.waitForTimeout(600);
        await openViewControls(page);

        expect((await page.evaluate(zoomState, SETTINGS_KEY)).label).toBe('70%');

        await page.setViewportSize({ width: 360, height: 640 });
        await page.waitForTimeout(1200);

        const raised = await page.evaluate(zoomState, SETTINGS_KEY);

        expect(raised.label, 'a stored zoom above the floor is displayed as stored').toBe('70%');
        expect(raised.stored).toBe(70);

        // One step down, which the floor absorbs: the readout stops at the
        // floor, and what is stored is the step the teacher asked for - never
        // the floor itself, which is a number the target-size math produced.
        await page.locator('#zoomOutBtn').click();
        await page.waitForTimeout(400);

        const absorbed = await page.evaluate(zoomState, SETTINGS_KEY);

        expect(percent(absorbed.label), 'the readout stops at the floor').toBeLessThan(70);
        expect(percent(absorbed.label), 'the readout stops at the floor').toBeGreaterThan(60);
        expect(absorbed.stored, 'the floor is never what gets stored').toBe(60);

        await page.setViewportSize({ width: 1280, height: 800 });
        await expect.poll(
            async () => (await page.evaluate(zoomState, SETTINGS_KEY)).label,
            { timeout: 15_000 },
        ).toBe('60%');
    });
});
