import { expect, test } from '@playwright/test';

/**
 * The play and result screens are driven on a fake clock so a ten-example
 * session takes milliseconds, and every network write is stubbed: nothing here
 * reaches the leaderboard. O-79: this config never runs in CI, so every result
 * is manual-only.
 */

const PATH = '/uz/games/mental-arithmetic';
const SETTINGS_KEY = 'edugames:free-games:mental-arithmetic:settings';
const PLAYER_NAME_KEY = 'edugames:free-games:player-name';

const INDIVIDUAL = { stage: null, method: 'individual', operation: 'addsub', law: 'simple', fiveFormulas: 'any', tenFormulas: 'any', numbers: 3, digits: 1, examples: 5, pause_ms: 500, soundEnabled: false };
const CLASS = { ...INDIVIDUAL, method: 'group' };
const LONG = { ...INDIVIDUAL, numbers: 20, digits: 3 };

const isTouch = (testInfo) => testInfo.project.use.hasTouch === true;

async function seed(page, settings, theme = 'light') {
    await page.addInitScript(({ settingsKey, nameKey, stored, mode }) => {
        if (window.sessionStorage.getItem('ma-seeded')) return;
        window.sessionStorage.setItem('ma-seeded', '1');
        window.localStorage.setItem(settingsKey, JSON.stringify(stored));
        window.localStorage.setItem(nameKey, 'QA Browser');
        window.localStorage.setItem('edugames:theme', mode);
    }, { settingsKey: SETTINGS_KEY, nameKey: PLAYER_NAME_KEY, stored: settings, mode: theme });
}

async function stubNetwork(page) {
    const writes = [];
    page.on('request', (request) => {
        if (request.method() === 'POST' && !request.url().includes('_boost')) writes.push(new URL(request.url()).pathname);
    });
    const reply = (body) => (route) => route.fulfill({ status: 200, contentType: 'application/json', body });
    await page.route('**/rounds', reply('{"ok":true,"round_token":"qa","level":2}'));
    await page.route('**/play-token', reply('{"ok":true,"token":"qa"}'));
    await page.route('**/progress', reply('{"ok":true}'));
    await page.route('**/analytics', reply('{"ok":true}'));
    await page.route('**/rankings*', reply('{"ok":true,"rankings":[]}'));

    return writes;
}

async function visit(page, { settings, theme } = {}) {
    await seed(page, settings, theme);
    const writes = await stubNetwork(page);
    await page.clock.install();
    await page.goto(PATH, { waitUntil: 'domcontentloaded' });
    await page.locator('#ma-start-btn').waitFor();
    const accept = page.locator('#cookieConsentBanner button').first();
    if (await accept.isVisible().catch(() => false)) await accept.click();
    await page.evaluate(() => {
        window.__flashed = [];
        new MutationObserver(() => {
            const text = document.getElementById('ma-term').textContent.trim();
            if (text) window.__flashed.push(text);
        }).observe(document.getElementById('ma-term'), { childList: true, characterData: true, subtree: true });
    });

    return writes;
}

async function runUntil(page, selector) {
    for (let step = 0; step < 6000; step += 1) {
        if (await page.locator(selector).isVisible()) return;
        await page.clock.runFor(100);
    }
    throw new Error(`${selector} never appeared`);
}

const flashedTotal = (page) => page.evaluate(() => {
    const terms = window.__flashed.splice(0);

    return terms.reduce((sum, text) => sum + parseInt(text.replace('−', '-').replace('+', ''), 10), 0);
});

async function submitAnswer(page, offset = 0, how = 'click') {
    await runUntil(page, '#ma-answer');
    await page.clock.runFor(50);
    await page.locator('#ma-answer-input').fill(String((await flashedTotal(page)) + offset));
    if (how === 'enter') await page.locator('#ma-answer-input').press('Enter');
    else await page.locator('#ma-keypad [data-key="ok"]').click();
}

async function finishIndividual(page, wrongAnswers) {
    for (let index = 0; index < INDIVIDUAL.examples; index += 1) {
        const wrong = index < wrongAnswers;
        await submitAnswer(page, wrong ? 1 : 0);
        if (wrong) {
            await page.clock.runFor(400);
            await page.locator('#ma-feedback-next').click();
        }
    }
    await runUntil(page, '#resultWindow');
}

const screen = (page) => page.evaluate(() => ['ma-answer', 'ma-feedback', 'ma-ask', 'ma-reveal', 'ma-flash', 'ma-countdown'].find((id) => !document.getElementById(id).hidden) ?? 'none');

test.describe('mental arithmetic play screens', () => {
    test('a class session withholds the answer until the player asks for it', async ({ page }) => {
        const writes = await visit(page, { settings: CLASS });
        await page.locator('#ma-start-btn').click();
        await runUntil(page, '#ma-ask');

        const total = await flashedTotal(page);
        await expect(page.locator('#ma-reveal')).toBeHidden();
        await expect(page.locator('#ma-reveal-value')).toHaveText('');
        expect(await page.locator('#ma-board').innerText(), 'the answer is on screen before it was asked for').not.toContain(String(total));

        await page.clock.runFor(300);
        await page.locator('#ma-ask-btn').click();
        await expect(page.locator('#ma-reveal-value')).toHaveText(String(total));
        await expect(page.locator('#ma-reveal-chain')).toContainText(`= ${total}`);
        expect(writes.filter((path) => !path.endsWith('/analytics')), 'a class session wrote a score').toEqual([]);

        await page.clock.runFor(300);
        await page.locator('#ma-reveal-next').click();
        await runUntil(page, '#ma-ask');
        await expect(page.locator('#ma-reveal')).toBeHidden();
        await expect(page.locator('#ma-reveal-value'), 'the first answer survives into the second example').toHaveText('');
        await expect(page.locator('#ma-reveal-chain')).toHaveText('');
        expect(await page.locator('#ma-board').innerText(), 'the answer is on screen before the second ask').not.toContain(String(await flashedTotal(page)));
    });

    test('the example counter lives in the bar and keeps the brand centred', async ({ page }) => {
        await visit(page, { settings: INDIVIDUAL });
        await expect(page.locator('.game-play-topbar #ma-progress')).toBeHidden();
        await page.locator('#ma-start-btn').click();
        await runUntil(page, '#ma-flash');

        const counter = page.locator('.game-play-topbar #ma-progress');
        await expect(counter).toBeVisible();
        await expect(page.locator('#ma-progress-value')).toHaveText(/^1\/5$/);
        await expect(page.locator('.game-play-topbar #score-val')).toBeVisible();
        await expect(page.locator('.game-play-topbar #ma-record')).toBeHidden();

        const brandOffset = await page.evaluate(() => {
            const brand = document.querySelector('.game-play-topbar__brand').getBoundingClientRect();

            return Math.abs(brand.left + brand.width / 2 - innerWidth / 2);
        });
        expect(brandOffset, 'brand within 20px of centre while playing').toBeLessThanOrEqual(20);
    });

    test('a held Enter skips neither the wrong-answer screen nor the class reveal', async ({ page }) => {
        await visit(page, { settings: INDIVIDUAL });
        await page.locator('#ma-start-btn').click();
        await submitAnswer(page, 1, 'enter');
        await page.clock.runFor(100);
        await expect(page.locator('#ma-feedback')).toBeVisible();

        await page.keyboard.down('Enter');
        await page.clock.runFor(400);
        await page.keyboard.down('Enter');
        expect(await screen(page), 'a held Enter left the wrong-answer screen').toBe('ma-feedback');
        await page.keyboard.up('Enter');
        await page.clock.runFor(50);
        await page.keyboard.press('Enter');
        await expect(page.locator('#ma-feedback')).toBeHidden();

        const classPage = await page.context().newPage();
        await visit(classPage, { settings: CLASS });
        await classPage.locator('#ma-start-btn').click();
        await runUntil(classPage, '#ma-ask');
        await classPage.clock.runFor(300);
        await classPage.keyboard.down('Enter');
        await expect(classPage.locator('#ma-reveal')).toBeVisible();
        await classPage.keyboard.down('Enter');
        await classPage.keyboard.down('Enter');
        expect(await screen(classPage), 'a held Enter skipped the reveal').toBe('ma-reveal');
    });

    test('the activation guard ignores a press inside its first 250 ms', async ({ page }) => {
        await visit(page, { settings: INDIVIDUAL });
        await page.locator('#ma-start-btn').click();
        await submitAnswer(page, 1);
        await page.clock.runFor(100);
        await page.locator('#ma-feedback-next').click({ force: true });
        expect(await screen(page), 'a press at 100 ms advanced').toBe('ma-feedback');
        await page.clock.runFor(200);
        await page.locator('#ma-feedback-next').click({ force: true });
        expect(await screen(page), 'a press at 300 ms did not advance').not.toBe('ma-feedback');
    });

    test('the 20-number, 3-digit wrong screen fits the canvas', async ({ page }, testInfo) => {
        test.skip((testInfo.project.use.viewport?.width ?? 0) < 1366, 'the canvas fit is a desktop case');
        await visit(page, { settings: LONG });
        await page.locator('#ma-start-btn').click();
        await submitAnswer(page, 1);
        await page.clock.runFor(600);

        const box = await page.evaluate(() => {
            const button = document.getElementById('ma-feedback-next').getBoundingClientRect();
            const board = document.getElementById('ma-board').getBoundingClientRect();

            return { buttonBottom: button.bottom, boardBottom: board.bottom, viewport: innerHeight };
        });
        expect(box.buttonBottom, 'the continue button is below the fold').toBeLessThanOrEqual(box.viewport);
        expect(box.boardBottom, 'the board is clipped by the viewport').toBeLessThanOrEqual(box.viewport);
    });

    test('the confirm key keeps its accent fill in dark, hovered too', async ({ page }, testInfo) => {
        test.skip(isTouch(testInfo), 'hover is a pointer case');
        await visit(page, { settings: INDIVIDUAL, theme: 'dark' });
        await page.locator('#ma-start-btn').click();
        await runUntil(page, '#ma-answer');

        const key = page.locator('#ma-keypad [data-key="ok"]');
        const fill = () => key.evaluate((node) => getComputedStyle(node).backgroundImage);
        expect(await fill(), 'the dark confirm key lost its gradient').toContain('linear-gradient');
        await key.hover();
        expect(await fill(), 'the hovered dark confirm key lost its gradient').toContain('linear-gradient');
    });

    test('a keypad digit is at least 22px', async ({ page }) => {
        await visit(page, { settings: INDIVIDUAL });
        await page.locator('#ma-start-btn').click();
        await runUntil(page, '#ma-answer');

        const size = await page.locator('#ma-keypad [data-key="5"]').evaluate((node) => parseFloat(getComputedStyle(node).fontSize));
        expect(size).toBeGreaterThanOrEqual(22);
    });

    test('closing the result returns to the start screen', async ({ page }) => {
        await visit(page, { settings: INDIVIDUAL });
        await page.locator('#ma-start-btn').click();
        await finishIndividual(page, 0);

        await expect(page.locator('#ma-again-btn')).toBeFocused();
        await page.keyboard.press('Escape');
        await expect(page.locator('#resultWindow')).toBeHidden();
        await expect(page.locator('.free-game-app')).toHaveAttribute('data-screen', 'settings');
        await expect(page.locator('#ma-start-btn')).toBeFocused();
    });
});

test.describe('mental arithmetic abacus panel', () => {
    const rodButton = (page, rod, bead) => page.locator(`.ma-abacus--interactive [data-rod="${rod}"] [data-bead="${bead}"] .ma-abacus__body`);

    async function open(page) {
        const writes = await visit(page, { settings: INDIVIDUAL });
        await page.locator('.setup-steps__press').first().click();
        await page.locator('.setup-option', { has: page.locator('input[value="abacus"]') }).click();
        await page.locator('#ma-abacus-open').click();
        await expect(page.locator('#ma-abacus-panel')).toBeVisible();

        return writes;
    }

    test('taps build 76, clear returns 0, arrows move a rod, nothing is posted and the stored mode survives a reload', async ({ page }) => {
        const writes = await open(page);
        const rods = await page.locator('.ma-abacus--interactive [data-rod]').count();
        const tens = rods - 2;
        const units = rods - 1;

        await rodButton(page, tens, 'upper').click();
        await rodButton(page, tens, 2).click();
        await rodButton(page, units, 'upper').click();
        await rodButton(page, units, 1).click();
        await expect(page.locator('#ma-abacus-total')).toHaveText('76');

        await page.locator('#ma-abacus-clear').click();
        await expect(page.locator('#ma-abacus-total')).toHaveText('0');

        const rod = page.locator(`.ma-abacus--interactive [data-rod="${units}"]`);
        await rod.focus();
        await page.keyboard.press('ArrowUp');
        await page.keyboard.press('ArrowUp');
        await expect(page.locator('#ma-abacus-total')).toHaveText('2');
        await page.keyboard.press('ArrowDown');
        await expect(page.locator('#ma-abacus-total')).toHaveText('1');

        expect(writes, 'the abacus panel posted something').toEqual([]);

        const stored = await page.evaluate((key) => JSON.parse(window.localStorage.getItem(key)).method, SETTINGS_KEY);
        expect(stored, 'choosing the abacus rewrote the stored method').toBe('individual');
        await page.reload({ waitUntil: 'domcontentloaded' });
        await expect(page.locator('input[name="ma-method"]:checked')).toHaveValue('individual');
    });

    test('a swipe that starts on a bead leaves the number unchanged', async ({ page }, testInfo) => {
        test.skip(!isTouch(testInfo), 'a swipe is a touch case');
        await open(page);
        const rods = await page.locator('.ma-abacus--interactive [data-rod]').count();
        const target = await rodButton(page, rods - 1, 'upper').boundingBox();
        const cdp = await page.context().newCDPSession(page);
        const x = target.x + target.width / 2;
        const y = target.y + target.height / 2;

        await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x, y }] });
        await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x, y: y + 120 }] });
        await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
        await expect(page.locator('#ma-abacus-total')).toHaveText('0');
    });
});
