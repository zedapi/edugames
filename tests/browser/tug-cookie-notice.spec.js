import { expect, test } from '@playwright/test';
import { STATE } from './support/guest-gate-markup.mjs';
import { QUIZ, insideTheScreen, openPage, openRound } from './support/tug-round.mjs';

/**
 * A first visit to tug of war: the cookie notice can be answered while the setup window is
 * open, is away while a round runs, and is asked again when the settings come back.
 */
const SIZES = [[320, 568], [390, 844], [568, 320], [844, 390], [800, 1280], [1280, 800]];
const KEYBOARD_SIZES = [[320, 568, 312], [360, 560, 300], [390, 664, 330], [640, 300, 140], [568, 320, 176]];
const MESSAGES = [[360, 560, 'uz'], [360, 640, 'uz'], [360, 640, 'de'], [390, 664, 'uz'], [390, 664, 'de'], [390, 844, 'uz'], [412, 740, 'uz']];
const CARD = '.edugames-cookie-consent__card';
const ACCEPT = '[data-cookie-consent="accept"]';
const CONTROLS = '#startScreen .setup-nav button, #homeBtn, #viewSettingsBtn, #langToggle';

const notice = (page) => page.locator('#cookieConsentBanner');
const reserve = (page) => page.evaluate(() => document.documentElement.style.getPropertyValue('--app-cookie-consent-reserve'));
const stored = (page) => page.evaluate(() => window.localStorage.getItem('edugames:cookie-consent'));
const windowBox = (page) => page.locator('#startScreen .start-modal').evaluate((node) => ({ top: node.offsetTop, bottom: node.offsetTop + node.offsetHeight }));
const focused = (page) => page.evaluate(() => {
    const node = document.activeElement;

    return node.closest('[data-guest-gate]') ? 'gate' : node.closest('#cookieConsentBanner') ? `notice:${node.tagName}` : node.closest('#startScreen') ? 'window' : node.id || node.tagName;
});

const wholeLines = (page, selector) => page.locator(selector).evaluate((node) => {
    const { top, bottom, left, width } = node.getBoundingClientRect();
    const lines = Array.from({ length: Math.floor(bottom - top) }, (_, line) => document.elementFromPoint(left + width / 2, top + line + 0.5));

    return { seen: lines.filter((hit) => hit && node.contains(hit)).length, of: lines.length };
});

async function expectWhole(page, selector, name) {
    await expect(page.locator(selector), name).toBeVisible();
    const { seen, of } = await wholeLines(page, selector);
    expect(of, name).toBeGreaterThan(30);
    expect(seen, name).toBe(of);
}

async function lastStep(page) {
    for (let step = 0; step < 6 && await page.locator('#setupNextBtn').isVisible(); step += 1) {
        await page.locator('#setupNextBtn').tap();
        await page.waitForTimeout(120);
    }

    await expect(page.locator('#startGameBtn')).toBeVisible();
}

async function expectAway(page) {
    await expect(notice(page)).toBeHidden();
    await expect(page.getByRole('region', { name: /cookie/i })).toHaveCount(0);
    expect(await reserve(page)).toBe('0px');
    expect(await page.locator(ACCEPT).evaluate((button) => {
        const before = document.activeElement;
        button.focus();

        return document.activeElement === before;
    })).toBe(true);
    expect(await stored(page)).toBeNull();
}

async function expectStanding(page) {
    await expect(notice(page)).toBeVisible();
    await expect(page.getByRole('region', { name: /cookie/i })).toHaveCount(1);
    const [card] = await insideTheScreen(page, CARD);
    const [button] = await insideTheScreen(page, ACCEPT);
    expect(card).toMatchObject({ whole: true, reached: true });
    expect(button).toMatchObject({ whole: true, reached: true });
    expect(parseFloat(await reserve(page))).toBeGreaterThan(0);

    const { bottom } = await windowBox(page);
    expect(bottom).toBeLessThanOrEqual((await page.locator(CARD).boundingBox()).y);
}

async function winRound(page) {
    const right = page.locator('#leftQuizKeypad .quiz-btn', { hasText: QUIZ.uz[1][0] });

    await expect(async () => {
        if (! await page.locator('#winnerDisplay').isVisible()) {
            await right.tap({ timeout: 500 });
        }

        await expect(page.locator('#winnerDisplay')).toBeVisible({ timeout: 100 });
    }).toPass({ timeout: 20_000 });
}

for (const [width, height] of SIZES) {
    test.describe(`${width}x${height}`, () => {
        test.use({ viewport: { width, height }, hasTouch: true, isMobile: width < 1000 });

        test('the notice is answered in the setup window, which takes the freed height', async ({ page }) => {
            await openPage(page, { notice: true, mode: 'math' });
            await page.waitForTimeout(500);
            await expectStanding(page);
            const before = await windowBox(page);

            await page.locator(ACCEPT).tap();
            await expect(notice(page)).toBeHidden();
            expect(await reserve(page)).toBe('0px');
            expect(JSON.parse(await stored(page))).toMatchObject({ analytics: true });
            expect(await focused(page)).toBe('window');

            const after = await windowBox(page);
            expect(after.bottom - after.top).toBeGreaterThanOrEqual(before.bottom - before.top);

            if (height === 568 || height === 320) {
                expect(after.bottom - after.top).toBeGreaterThan(before.bottom - before.top + 40);
            }

            await page.reload();
            await page.locator('#startScreen').waitFor();
            await expect(notice(page)).toBeHidden();
        });

        test('the notice is away from Start to the result and asks again in the settings', async ({ page }) => {
            await openPage(page, { notice: true });
            await lastStep(page);
            await page.locator('#startGameBtn').tap();
            await expect(page.locator('#countdown')).toBeVisible();
            await expectAway(page);
            await expect(page.locator('#countdown')).toBeHidden({ timeout: 8_000 });
            await expectAway(page);

            await winRound(page);
            await expectAway(page);

            await page.waitForTimeout(1_000);
            await page.locator('#openSettingsBtn').tap();
            await expect(page.locator('#startScreen')).toBeVisible();
            await page.waitForTimeout(500);
            await expectStanding(page);
            await page.locator(ACCEPT).tap();
            await expect(notice(page)).toBeHidden();
            expect(JSON.parse(await stored(page))).toMatchObject({ analytics: true });
        });
    });
}

for (const [width, height] of [...SIZES, [360, 640]]) {
    test.describe(`${width}x${height}`, () => {
        test.use({ viewport: { width, height }, hasTouch: true, isMobile: width < 1000 });

        for (const locale of ['uz', 'ru', 'de']) {
            test(`every step keeps its buttons in view beside the notice in ${locale}`, async ({ page }) => {
                await openPage(page, { notice: true, mode: 'math', locale });
                await page.waitForTimeout(500);

                for (let step = 0; step < 6; step += 1) {
                    await expectStanding(page);
                    const controls = await insideTheScreen(page, CONTROLS);
                    expect(controls).toHaveLength(5);
                    expect(controls.filter((control) => ! control.whole || ! control.reached)).toEqual([]);

                    if (! await page.locator('#setupNextBtn').isVisible()) {
                        break;
                    }

                    await page.locator('#setupNextBtn').tap();
                    await page.waitForTimeout(150);
                }

                await expect(page.locator('#startGameBtn')).toBeVisible();
            });
        }
    });
}

test.describe('320x568, the round', () => {
    test.use({ viewport: { width: 320, height: 568 }, hasTouch: true, isMobile: true });

    test('the number keys are as tall as for a visitor who has answered', async ({ browser }) => {
        const heights = [];

        for (const unanswered of [true, false]) {
            const context = await browser.newContext({ viewport: { width: 320, height: 568 }, hasTouch: true, isMobile: true });
            const page = await context.newPage();
            await openRound(page, { notice: unanswered, mode: 'math', operation: '+' });
            heights.push(await page.locator('#gameBoard .key-btn:visible').evaluateAll((keys) => keys.map((key) => Math.round(key.getBoundingClientRect().height))));
            await context.close();
        }

        expect(heights[0]).toHaveLength(24);
        expect(heights[0]).toEqual(heights[1]);
        expect(Math.min(...heights[0])).toBeGreaterThanOrEqual(30);
    });

    test('a countdown that is called off brings the notice back', async ({ page }) => {
        let asked = 0;
        await page.route('**/questions', async (route) => {
            asked += 1;

            if (asked > 1) {
                await new Promise((resolve) => setTimeout(resolve, 700));
            }

            await route.fulfill({ status: 500, body: '' });
        });
        await openPage(page, { notice: true });
        await lastStep(page);
        await page.locator('#startGameBtn').tap();
        await expect(page.locator('#countdown')).toBeVisible();
        await expectAway(page);

        await expect(page.locator('#startScreen')).toBeVisible({ timeout: 10_000 });
        await expect(page.locator('#countdown')).toBeHidden();
        await page.waitForTimeout(500);
        await expectStanding(page);
        await page.locator(ACCEPT).tap();
        await expect(notice(page)).toBeHidden();
    });

    test('the notice does not stand above the guest gate', async ({ page }) => {
        await openPage(page, { notice: true, server: { start: () => ({ status: 403, body: { code: 'guest_round_quota', guest_gate: STATE } }) } });
        await lastStep(page);
        await page.locator('#startGameBtn').tap();
        await expect(page.locator('[data-guest-gate-dialog]')).toBeVisible();
        await expect(page.locator('#startScreen')).toBeVisible();
        await expect(notice(page)).toBeHidden();
        await expect.poll(() => focused(page)).toBe('gate');

        for (const key of [...Array(5).fill('Tab'), ...Array(5).fill('Shift+Tab')]) {
            await page.keyboard.press(key);
            expect(await focused(page), key).toBe('gate');
        }

        await page.evaluate(() => window.__guestGate.close(true));
        await expect(notice(page)).toBeVisible();
        await page.keyboard.press('Tab');
        expect(await focused(page)).toBe('window');
    });

    for (const [name, notice] of [['the notice open', true], ['the notice answered', false]]) {
        test(`the team name being typed is whole above an open keyboard, ${name}`, async ({ page }) => {
            await openPage(page, { notice });

            for (const [width, height, above] of KEYBOARD_SIZES) {
                await page.setViewportSize({ width, height });
                await page.reload();
                await lastStep(page);

                for (const field of ['#teamLeftName', '#teamRightName']) {
                    await page.setViewportSize({ width, height });
                    await page.locator(field).tap();
                    await page.setViewportSize({ width, height: above });
                    await page.keyboard.type('a');
                    await page.waitForTimeout(200);
                    await expectWhole(page, field, `${field} at ${width}x${above}`);
                }
            }
        });

        test(`the reason of a called-off countdown is whole above the buttons, ${name}`, async ({ page }) => {
            await page.route('**/questions', (route) => route.fulfill({ status: 500, body: '' }));

            for (const [width, height, locale] of MESSAGES) {
                await page.setViewportSize({ width, height });
                await openPage(page, { notice, locale });
                await lastStep(page);
                await page.locator('#startGameBtn').tap();
                await expect(page.locator('#setupStatusHint')).toBeVisible();
                await page.waitForTimeout(500);
                await expectWhole(page, '#setupStatusHint', `${width}x${height} ${locale}`);
                await expectWhole(page, '#startGameBtn', `${width}x${height} ${locale}`);
                await page.evaluate(() => document.fullscreenElement && document.exitFullscreen());
            }
        });
    }

    test('text at twice its size leaves the choices more room than the buttons take', async ({ page }) => {
        await openPage(page, { notice: true });
        await page.evaluate(() => {
            const sizes = [...document.querySelectorAll('body *')].map((node) => [node, parseFloat(getComputedStyle(node).fontSize)]);
            sizes.forEach(([node, size]) => node.style.setProperty('font-size', `${size * 2}px`, 'important'));
        });
        await expect.poll(async () => (await windowBox(page)).bottom).toBeLessThan(200);
        await page.waitForTimeout(300);
        await page.locator('.time-btn[data-time="180"]').focus();
        await page.waitForTimeout(300);
        await expectWhole(page, '.time-btn[data-time="180"]');
    });

    test('a visitor who asks to change the choice sees the notice, also when it is away', async ({ page }) => {
        await openRound(page, { notice: true });
        await expectAway(page);
        await page.evaluate(() => window.edugamesCookieConsent.reset());
        await expect(notice(page)).toBeVisible();
        expect(parseFloat(await reserve(page))).toBeGreaterThan(0);
    });
});

test.describe('the keyboard', () => {
    test.use({ viewport: { width: 1280, height: 800 }, hasTouch: true });

    test('Tab goes from the window to the notice and back, both ways', async ({ page }) => {
        await openPage(page, { notice: true });
        await expect.poll(() => focused(page)).toBe('window');
        const seen = [];

        for (let step = 0; step < 40 && ! (seen.includes('notice:BUTTON') && seen.at(-1) === 'window'); step += 1) {
            await page.keyboard.press('Tab');
            seen.push(await focused(page));
        }

        expect(seen.slice(-4)).toEqual(['langToggle', 'notice:A', 'notice:BUTTON', 'window']);
        expect(seen.slice(0, -4).every((name) => name === 'window')).toBe(true);

        await page.keyboard.press('Shift+Tab');
        expect(await focused(page)).toBe('notice:BUTTON');
        await page.keyboard.press('Enter');
        await expect(notice(page)).toBeHidden();
        expect(await focused(page)).toBe('window');
        expect(await stored(page)).not.toBeNull();
        await page.keyboard.press('Shift+Tab');
        expect(await focused(page)).toBe('langToggle');
    });

    test('a screen reader finds the notice inside the modal window', async ({ page }) => {
        await openPage(page, { notice: true });
        const session = await page.context().newCDPSession(page);
        const { nodes } = await session.send('Accessibility.getFullAXTree');
        const byId = new Map(nodes.map((node) => [node.nodeId, node]));
        let node = nodes.find(({ role, name }) => role?.value === 'button' && name?.value === 'Tushunarli');
        const roles = [];

        while (node) {
            roles.push(node.role?.value);
            node = byId.get(node.parentId);
        }

        expect(roles).toContain('dialog');

        await page.evaluate(() => window.i18n.selectLanguage('ru'));
        await expect(page.locator('html')).toHaveAttribute('lang', 'ru');
        await expect(notice(page)).toHaveAttribute('lang', 'uz');
    });
});
