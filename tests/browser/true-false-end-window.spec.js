import { expect, test } from '@playwright/test';
import { gamePages, openGame } from './support/game-pages.mjs';

const WINDOW = '#resultWindow';
const PANEL = '#viewControls';
const ANSWERS = (correct) => ({ '/check': { data: { correct } }, '/restart': { data: { restarted: true } }, '/plays': { ok: true } });
const SIZES = [
    [320, 454], [320, 568], [360, 470], [390, 844], [480, 320], [568, 320], [667, 375], [740, 300], [740, 360],
    [812, 375], [844, 340], [844, 390], [932, 430], [1366, 641],
];

const open = (page, { correct = true, ...options } = {}) => openGame(page, { game: 'true-false', answer: ANSWERS(correct), ...options });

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
        const total = await page.locator('#totalRounds').textContent();
        await finish(page);

        await expect(page.locator(WINDOW)).toHaveAttribute('data-tone', 'won');
        await expect(page.locator('#resultWindowTitle')).toHaveText('O\'yin yakunlandi');
        await expect(page.locator(`${WINDOW} [data-result-score]`)).not.toHaveText('0');
        await expect(page.locator(`${WINDOW} [data-result-fact="correct"]`)).toHaveText(`${total}/${total}`);
        await expect(page.locator(`${WINDOW} [data-result-fact="time"]`)).toHaveText(/^\d\d:\d\d$/);
        await expect(page.locator(`${WINDOW} .game-result__trophy`)).toBeVisible();
        await expect(page.locator('.game-result__confetti span')).toHaveCount(36);
        await expect(page.locator(`${WINDOW} .game-result__action:visible`)).toHaveCount(3);
        await expect(page.locator('#replayBtn')).toBeFocused();
        await expect(page.locator('#homeBtn')).toBeVisible();
        await expect(page.locator('#checkStatus')).toBeHidden();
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
        for (const [width, height] of SIZES) {
            test(`keeps play again whole and free, ${correct ? 'won' : 'lost'}, at ${width}x${height} with the cookie notice`, async ({ page }) => {
                await open(page, { correct, size: [width, height], consent: 'none' });
                await finish(page);

                await expect(page.locator('#cookieConsentBanner')).toBeHidden();
                expect(await free(page.locator('#replayBtn'))).toBe(true);
                expect((await page.locator('#replayBtn').boundingBox()).height).toBeGreaterThanOrEqual(44);
                expect(await free(page.locator('#homeBtn'))).toBe(true);
                expect(await page.locator(WINDOW).evaluate((root) => root.scrollWidth - root.clientWidth)).toBeLessThanOrEqual(0);
            });
        }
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
            () => page.locator(`${PANEL} [data-settings-close]`).click(),
            () => page.mouse.click(1300, 400),
            () => page.keyboard.press('Escape'),
        ]) {
            await card(page);
            await close();
            await expect(page.locator(PANEL)).toBeHidden();
            await expect(page.locator('#viewSettingsBtn')).toHaveAttribute('aria-expanded', 'false');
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

        await page.locator(`${PANEL} [data-game-bg-value="sky"]`).click();
        await expect(page.locator('html')).toHaveAttribute('data-game-bg', 'sky');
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
