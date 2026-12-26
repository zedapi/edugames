import { expect, test } from '@playwright/test';
import { insideTheScreen, openPage } from './support/tug-round.mjs';

/**
 * A visitor who has answered the cookie notice sees the setup buttons on every step without
 * scrolling, and a phone with the height for a whole step shows it whole.
 */
const PHONES = [[320, 568], [360, 640], [390, 664], [390, 844], [412, 839]];
const SIZES = [...PHONES, [568, 320], [844, 390], [800, 1280], [1024, 600], [1280, 800]];
const CONTROLS = '#startScreen .setup-nav button, #homeBtn, #viewSettingsBtn, #langToggle';

const setupWindow = (page) => page.locator('#startScreen .start-modal');

async function eachStep(page, check) {
    for (let step = 0; step < 6; step += 1) {
        await check(step);

        if (! await page.locator('#setupNextBtn').isVisible()) {
            break;
        }

        const next = await page.locator('#setupNextBtn').boundingBox();
        await page.touchscreen.tap(next.x + next.width / 2, next.y + next.height / 2);
        await expect(page.locator('.stepper-item.active')).toHaveAttribute('data-step', String(step + 1));
        await page.waitForTimeout(150);
    }

    await expect(page.locator('#startGameBtn')).toBeVisible();
}

for (const [width, height] of SIZES) {
    test.describe(`${width}x${height}`, () => {
        test.use({ viewport: { width, height }, hasTouch: true, isMobile: width < 1000 });

        for (const locale of ['uz', 'de']) {
            test(`every step keeps its buttons in view in ${locale}`, async ({ page }) => {
                await openPage(page, { mode: 'math', locale });
                await page.waitForTimeout(500);

                await eachStep(page, async (step) => {
                    const controls = await insideTheScreen(page, CONTROLS);
                    expect(controls).toHaveLength(5);
                    expect(controls.filter((control) => ! control.whole || ! control.reached), `step ${step + 1}`).toEqual([]);
                });
            });
        }
    });
}

for (const [width, height] of PHONES) {
    test.describe(`${width}x${height}`, () => {
        test.use({ viewport: { width, height }, hasTouch: true, isMobile: true });

        test('every choice of a step can be brought above the buttons', async ({ page }) => {
            await openPage(page, { mode: 'math' });
            await page.waitForTimeout(500);

            await eachStep(page, async (step) => {
                const choices = await page.locator('.setup-step.active button:visible, .setup-step.active input:visible').all();
                expect(choices.length).toBeGreaterThan(1);

                for (const choice of choices) {
                    await choice.evaluate((node) => node.scrollIntoView({ block: 'nearest' }));
                    const free = await choice.evaluate((node) => {
                        const box = node.getBoundingClientRect();
                        const hits = [box.top + 2, box.bottom - 2].map((y) => document.elementFromPoint(box.left + box.width / 2, y));

                        return hits.every((hit) => hit && node.contains(hit));
                    });
                    expect(free, `step ${step + 1}: ${await choice.getAttribute('id') ?? await choice.textContent()}`).toBe(true);
                }

                await setupWindow(page).evaluate((node) => node.scrollTo(0, 0));
            });
        });
    });
}

test.describe('412x839', () => {
    test.use({ viewport: { width: 412, height: 839 }, hasTouch: true, isMobile: true });

    test('a phone with the height for the operations shows them without a scroll', async ({ page }) => {
        await openPage(page, { mode: 'math' });
        await page.locator('#setupNextBtn').tap();
        await page.waitForTimeout(500);
        await expect(page.locator('.operation-btn').last()).toBeVisible();
        expect(await setupWindow(page).evaluate((node) => node.scrollHeight - node.clientHeight)).toBe(0);
    });
});
