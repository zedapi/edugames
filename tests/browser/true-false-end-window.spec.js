import { expect, test } from '@playwright/test';
import { gamePages, openGame } from './support/game-pages.mjs';

const WINDOW = '#resultWindow';
const PANEL = '#viewControls';
const ANSWERS = (correct) => ({ '/check': { data: { correct } }, '/restart': { data: { restarted: true } }, '/plays': { ok: true } });
const SIZES = [
    [320, 454], [320, 568], [360, 470], [360, 640], [375, 667], [390, 844], [480, 320], [568, 320], [667, 375], [740, 300], [740, 360],
    [812, 375], [844, 340], [844, 390], [932, 430], [1366, 641],
];

const STATEMENTS = 3;
const shortRound = (html) => html.replace(/^(\s*questions: )(\[.*\])(,?)$/m, (line, before, list, after) => before + JSON.stringify(JSON.parse(list).slice(0, STATEMENTS)) + after);

const open = (page, { correct = true, ...options } = {}) => openGame(page, { game: 'true-false', answer: ANSWERS(correct), edit: shortRound, ...options });

async function finish(page) {
    await expect(async () => {
        const yes = page.locator('#yesBtn');

        if (await page.locator(WINDOW).isHidden() && await yes.isEnabled()) {
            await yes.click({ timeout: 500 });
        }

        await expect(page.locator(WINDOW)).toBeVisible({ timeout: 100 });
    }).toPass({ timeout: 30_000 });
    await page.waitForTimeout(350);
}

const free = (locator) => locator.evaluate((element) => {
    const { left, right, top, bottom } = element.getBoundingClientRect();

    return left >= 0 && top >= 0 && right <= window.innerWidth && bottom <= window.innerHeight
        && [top + 2, (top + bottom) / 2, bottom - 2].every((y) => element.contains(document.elementFromPoint((left + right) / 2, y)));
});

test.beforeAll(() => {
    test.setTimeout(150_000);
    gamePages();
});

test.describe('true or false: the end of a round', () => {
    test('shows the score, the facts and three actions for a round with a right answer', async ({ page }) => {
        const { errors } = await open(page);
        await finish(page);

        await expect(page.locator(WINDOW)).toHaveAttribute('data-tone', 'won');
        await expect(page.locator('#resultWindowTitle')).toHaveText('Bosqich yakunlandi');
        await expect(page.locator(`${WINDOW} [data-result-score]`)).not.toHaveText('0');
        await expect(page.locator(`${WINDOW} [data-result-fact="correct"]`)).toHaveText(`${STATEMENTS}/${STATEMENTS}`);
        await expect(page.locator(`${WINDOW} [data-result-fact="time"]`)).toHaveText(/^\d\d:\d\d$/);
        await expect(page.locator(`${WINDOW} .game-result__trophy`)).toBeVisible();
        await expect(page.locator('.game-result__confetti span')).toHaveCount(36);
        await expect(page.locator(`${WINDOW} .game-result__action:visible`)).toHaveCount(3);
        await expect(page.locator('#replayBtn')).toBeFocused();
        await expect(page.locator('#homeBtn')).toBeVisible();
        expect(await free(page.locator('#homeBtn'))).toBe(true);
        expect(await free(page.locator('#viewSettingsBtn'))).toBe(true);
        expect(errors).toEqual([]);
    });

    test('says so, without a trophy or confetti, when nothing was right', async ({ page }) => {
        await open(page, { correct: false });
        await finish(page);

        await expect(page.locator(WINDOW)).toHaveAttribute('data-tone', 'lost');
        await expect(page.locator('#resultWindowMessage')).toHaveText('Afsuski, hech qanday to\'g\'ri javob berilmadi');
        await expect(page.locator(`${WINDOW} [data-result-score]`)).toHaveText('0');
        await expect(page.locator(`${WINDOW} .game-result__trophy`)).toBeHidden();
        await expect(page.locator('.game-result__confetti')).toHaveCount(0);
    });

    test('starts a clean round from play again', async ({ page }) => {
        const { requests } = await open(page);
        await finish(page);
        await page.locator('#replayBtn').click();

        await expect(page.locator(WINDOW)).toBeHidden();
        await expect(page.locator('#scoreValueMini')).toHaveText('0');
        await expect(page.locator('#currentRound')).toHaveText('1');
        await expect(page.locator('#timerValue')).toHaveText(/^00:0[0-2]$/);
        await expect(page.locator('#yesBtn')).toBeEnabled();
        await expect(page.locator('.game-result__confetti')).toHaveCount(0);
        expect(requests.filter(({ path }) => path.endsWith('/restart'))).toHaveLength(1);
        await finish(page);
    });

    test('takes no answer in the half second between the last statement and the window', async ({ page }) => {
        const { requests } = await open(page);

        while (await page.locator(WINDOW).isHidden()) {
            await page.keyboard.press('ArrowRight');
            await page.waitForTimeout(60);
        }

        expect(await page.locator('#checkStatus').isHidden()).toBe(true);
        expect(requests.filter(({ path }) => path.endsWith('/check'))).toHaveLength(STATEMENTS);
        await expect(page.locator(`${WINDOW} [data-result-fact="correct"]`)).toHaveText(`${STATEMENTS}/${STATEMENTS}`);
    });

    test('takes no answer from a key while the restart is on its way, nor from a key that is held', async ({ page }) => {
        let restart;
        const restarted = new Promise((resolve) => { restart = resolve; });
        const { requests } = await open(page, {
            answer: { ...ANSWERS(true), '/restart': async () => { await restarted; return { data: { restarted: true } }; } },
        });
        const checks = () => requests.filter(({ path }) => path.endsWith('/check')).length;
        await finish(page);
        await page.locator('#replayBtn').click();
        await expect(page.locator(WINDOW)).toBeHidden();
        await page.keyboard.press('ArrowRight');
        await page.waitForTimeout(200);
        expect(checks()).toBe(STATEMENTS);

        restart();
        await expect(page.locator('#currentRound')).toHaveText('1');
        await expect(page.locator('#yesBtn')).toBeEnabled();
        await page.keyboard.down('ArrowRight');
        await expect(page.locator('#currentRound')).toHaveText('2');
        await expect(page.locator('#yesBtn')).toBeEnabled();
        await page.keyboard.down('ArrowRight');
        await page.waitForTimeout(200);
        expect(checks()).toBe(STATEMENTS + 1);
    });

    test('keeps the board out of reach, also after the sign-up gate has gone', async ({ page }) => {
        await open(page);
        const board = page.locator('main[data-guest-gate-seal]');
        await finish(page);
        await expect(board).toHaveAttribute('inert', '');

        await page.evaluate(() => {
            document.body.classList.add('guest-gate-open');
            document.activeElement.blur();
        });
        await board.evaluate((node) => node.removeAttribute('inert'));
        await page.evaluate(() => document.body.classList.remove('guest-gate-open'));
        await expect(board).toHaveAttribute('inert', '');
        await expect(page.locator('#replayBtn')).toBeFocused();

        await page.locator('#replayBtn').click();
        await expect(board).not.toHaveAttribute('inert');
    });

    test('leaves the focus on "Copy link" where the browser has no clipboard of its own', async ({ page }) => {
        await page.addInitScript(() => Object.defineProperty(navigator, 'clipboard', { value: undefined }));
        await open(page);
        await finish(page);
        const copy = page.locator(`${WINDOW} [data-result-copy]`);
        await copy.click();

        await expect(copy).toHaveText('Nusxalandi');
        await expect(copy).toBeFocused();
        await expect(copy).toHaveText('Havolani nusxalash', { timeout: 4000 });
        await expect(copy).toBeFocused();
    });

    test('copies the page address and says so for a moment', async ({ page, context }) => {
        await context.grantPermissions(['clipboard-read', 'clipboard-write'], { origin: 'https://edugames.test' });
        await open(page);
        await finish(page);
        const copy = page.locator(`${WINDOW} [data-result-copy]`);
        await copy.click();

        await expect(copy).toHaveText('Nusxalandi');
        await expect(page.locator(`${WINDOW} [data-result-copy-status]`)).toHaveText('Nusxalandi');
        expect(await page.evaluate(() => navigator.clipboard.readText())).toBe('https://edugames.test/uz/games/true-false');
        await expect(copy).toHaveText('Havolani nusxalash', { timeout: 4000 });
    });

    test('keeps the first row for one action of an odd number and moves the focus off a hidden one', async ({ page }) => {
        await open(page);
        await finish(page);
        const main = page.locator('#replayBtn');
        const other = page.locator('#toGamesBtn');
        const widths = () => page.locator(`${WINDOW} .game-result__action:visible`).evaluateAll((nodes) => {
            const row = nodes[0].parentElement.getBoundingClientRect().width;

            return nodes.map((node) => (node.getBoundingClientRect().width > row - 2 ? node.id || 'copy' : null)).filter(Boolean);
        });

        expect(await widths()).toEqual(['replayBtn']);
        await other.evaluate((node) => { node.hidden = true; });
        await expect.poll(widths).toEqual([]);
        await other.evaluate((node) => { node.hidden = false; });
        await expect.poll(widths).toEqual(['replayBtn']);

        await main.focus();
        await main.evaluate((node) => { node.hidden = true; });
        await expect(other).toBeFocused();
        await expect.poll(widths).toEqual([]);
        await other.evaluate((node) => { node.disabled = true; });
        await main.evaluate((node) => { node.hidden = false; });
        await expect.poll(widths).toEqual(['replayBtn']);
    });

    for (const correct of [true, false]) {
        test(`keeps play again whole and free at every size, ${correct ? 'won' : 'lost'}, with the cookie notice`, async ({ page }) => {
            await open(page, { correct, size: SIZES[0], consent: 'none' });
            await finish(page);

            for (const [width, height] of SIZES) {
                const at = `${width}x${height}`;

                await page.setViewportSize({ width, height });
                await expect.poll(() => free(page.locator('#replayBtn')), at).toBe(true);
                await expect(page.locator('#cookieConsentBanner'), at).toBeHidden();
                expect((await page.locator('#replayBtn').boundingBox()).height, at).toBeGreaterThanOrEqual(44);
                expect(await free(page.locator('#homeBtn')), at).toBe(true);
                expect(await page.locator(WINDOW).evaluate((root) => root.scrollWidth - root.clientWidth), at).toBeLessThanOrEqual(0);
            }
        });
    }
});

test.describe('true or false: a round that ends after the background page', () => {
    for (const [how, close] of [
        ['its close button', (page) => page.locator('#gameBgPage [data-settings-close]').click()],
        ['the gear', (page) => page.locator('#viewSettingsBtn').click()],
        ['a press outside', (page) => page.mouse.click(683, 740)],
    ]) {
        test(`gives the focus to play again when the card was closed by ${how}`, async ({ page }) => {
            await open(page, { size: [1366, 768] });
            await page.locator('#viewSettingsBtn').click();
            await expect(page.locator('#viewCluster')).toHaveClass(/is-open/);
            await page.locator(`${PANEL} [data-settings-page]`).click();
            await expect(page.locator('#gameBgPage')).toBeVisible();
            await expect(page.locator('[data-settings-shield]')).toHaveCount(0);

            await close(page);
            await expect(page.locator(PANEL)).toBeHidden();
            await finish(page);

            await expect(page.locator('#replayBtn')).toBeFocused();
            await expect(page.locator(`${PANEL} [data-settings-page]`)).toHaveAttribute('aria-expanded', 'false');
        });
    }
});

test.describe('true or false: the settings card', () => {
    const card = async (page) => {
        await page.locator('#viewSettingsBtn').click();
        await expect(page.locator('#viewCluster')).toHaveClass(/is-open/);
        await page.waitForTimeout(350);
    };

    test('closes by its button, a press outside and Escape', async ({ page }) => {
        await open(page, { size: [1366, 768] });

        for (const close of [
            () => page.locator(`${PANEL} .game-settings__head [data-settings-close]`).click(),
            () => page.mouse.click(683, 740),
            () => page.keyboard.press('Escape'),
        ]) {
            await card(page);
            await close();
            await expect(page.locator(PANEL)).toBeHidden();
            await expect(page.locator('#viewSettingsBtn')).toHaveAttribute('aria-expanded', 'false');
            expect(await page.locator(PANEL).evaluate((panel) => panel.inert)).toBe(true);
        }
    });

    test('changes the size, the full screen and the background', async ({ page }) => {
        await open(page, { size: [1366, 768] });
        await card(page);

        await page.locator('#zoomInBtn').click();
        await expect(page.locator('#zoomLabel')).toHaveText('110%');
        await page.locator('#zoomOutBtn').click();
        await expect(page.locator('#zoomLabel')).toHaveText('100%');

        const screen = page.locator('#fullscreenBtn');
        await screen.click();
        await expect(screen).toHaveAttribute('aria-checked', 'true');
        await screen.click();
        await expect(screen).toHaveAttribute('aria-checked', 'false');

        await page.locator(`${PANEL} [data-settings-page]`).click();
        await page.locator(`${PANEL} [data-game-bg-value="ocean"]`).click();
        await expect(page.locator('html')).toHaveAttribute('data-game-bg', 'ocean');
    });

    test('takes the dark ground where the page pins it without a dark theme', async ({ page }) => {
        await open(page, { size: [1366, 768] });
        await page.locator('#viewCluster').evaluate((node) => { node.dataset.cardTheme = 'dark'; });
        await card(page);

        await expect(page.locator('html')).not.toHaveClass(/\bdark\b/);
        await expect(page.locator(PANEL)).toHaveCSS('background-color', 'rgb(29, 41, 57)');
    });

    test('closes when the round ends, and lies under the sign-up gate with the whole cluster', async ({ page }) => {
        await open(page);
        await finish(page);
        const layers = await page.evaluate(() => {
            const gate = document.createElement('div');
            gate.className = 'guest-gate';
            document.body.append(gate);
            const read = (node) => Number(getComputedStyle(node).zIndex);

            return [read(document.querySelector('#resultWindow')), read(document.querySelector('#viewCluster')), read(gate)];
        });

        expect(layers[1]).toBeGreaterThan(layers[0]);
        expect(layers[2]).toBeGreaterThan(layers[1]);
    });
});
