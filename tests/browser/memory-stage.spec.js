import { expect, test } from '@playwright/test';
import { gamePages } from './support/game-pages.mjs';
import { awaitResult, memoryLevel, openFreeGame, startRound } from './support/free-game-round.mjs';
import { boardSide, contrast, expectWholeBoard, freezeClock, STAGE_SIZES } from './support/board-stage.mjs';

const card = (page, value) => page.locator(`#grid .card[data-val="${value}"]`).first();
const ready = (page) => page.locator('#prep-skip-btn');
const status = (page) => page.locator('#status-text');
const banner = (page) => page.locator('#cookieConsentBanner');
const phase = (page) => page.locator('#grid').getAttribute('data-phase');

const play = async (page, options = {}) => {
    const opened = await openFreeGame(page, { game: 'memory', ...options });
    await startRound(page);

    return opened;
};

const paint = (page, value) => card(page, value).evaluate((node) => {
    const { color, backgroundColor, fontSize } = getComputedStyle(node);

    return { color, backgroundColor, part: parseFloat(fontSize) / node.getBoundingClientRect().width, text: node.textContent };
});

test.beforeAll(() => {
    test.setTimeout(150_000);
    gamePages();
});

test.describe('memory played alone', () => {
    for (const locale of ['uz', 'ru', 'de']) {
        for (const consent of ['accepted', 'none']) {
            test(`the board and "ready" are whole at every size, ${locale}, notice ${consent}`, async ({ page }) => {
                const { errors } = await play(page, { locale, consent });
                await freezeClock(page);
                await expect(ready(page)).toBeVisible();
                await expectWholeBoard(page, 'remember');

                await ready(page).click();
                await expect(ready(page)).toBeHidden();
                await expectWholeBoard(page, 'repeat');

                await card(page, 1).click();
                await card(page, 0).click();
                await expect(page.locator('#restart-inline-btn')).toBeVisible();
                await expect(page.locator('#timer-display')).toBeHidden();
                await expectWholeBoard(page, 'before the result');
                expect(errors).toEqual([]);
            });
        }
    }

    test('"ready" keeps its place, 52 px high, and never moves the board', async ({ page }) => {
        await play(page);
        await freezeClock(page);
        const place = () => page.locator('#grid').evaluate((node) => {
            const { left, top, width } = node.getBoundingClientRect();

            return [left, top, width].map(Math.round);
        });
        const before = [];

        for (const [width, height] of STAGE_SIZES) {
            await page.setViewportSize({ width, height });
            expect((await ready(page).boundingBox()).height).toBeGreaterThanOrEqual(52);
            before.push(await place());
        }

        await ready(page).click();

        for (const [index, [width, height]] of STAGE_SIZES.entries()) {
            await page.setViewportSize({ width, height });
            expect(await place(), `${width}x${height}`).toEqual(before[index]);
        }
    });

    for (const theme of ['light', 'dark']) {
        test(`numbers are large and readable, found cards stay, a wrong press shows the right card, ${theme}`, async ({ page }) => {
            await play(page, { theme });
            await freezeClock(page);

            for (const [width, height] of STAGE_SIZES) {
                await page.setViewportSize({ width, height });
                const { part } = await paint(page, 1);
                expect(part, `${width}x${height}`).toBeGreaterThan(0.41);
                expect(part, `${width}x${height}`).toBeLessThan(0.46);
            }

            const shown = await paint(page, 1);
            expect(contrast(shown.color, shown.backgroundColor)).toBeGreaterThanOrEqual(4.5);
            await ready(page).click();
            expect(await page.locator('#grid').textContent(), 'no number is left in the text').toBe('');

            await card(page, 1).click();
            await page.clock.runFor(700);
            const found = await paint(page, 1);
            expect(found.text).toBe('1');
            expect(found.backgroundColor).not.toBe(shown.backgroundColor);
            expect(contrast(found.color, found.backgroundColor)).toBeGreaterThanOrEqual(4.5);
            expect((await card(page, 1).boundingBox()).width).toBeGreaterThan(60);
            await expect(card(page, 1)).toHaveCSS('opacity', '1');

            await card(page, 3).click();
            await expect(page.locator('#resultWindow')).toBeHidden();
            const wrong = await paint(page, 3);
            expect(contrast(wrong.color, wrong.backgroundColor)).toBeGreaterThanOrEqual(4.5);
            expect((await paint(page, 1)).text).toBe('1');
            expect((await paint(page, 1)).backgroundColor).toBe(found.backgroundColor);
            expect((await paint(page, 2)).text).toBe('2');
            expect(await page.locator('#grid .card').evaluateAll((cards) => cards.filter((node) => getComputedStyle(node).outlineStyle !== 'none').map((node) => node.dataset.val))).toEqual(['2']);
        });
    }

    test('the line names both phases, says the change and fills the bar again', async ({ page }) => {
        await play(page);
        await freezeClock(page);
        const time = page.locator('#timer-display');
        const line = page.locator('#memory-line');
        const bar = () => page.locator('#timer-bar').evaluate((node) => parseFloat(node.style.width));

        await expect(status(page)).toHaveRole('status');
        await expect(status(page)).toHaveText('Raqamlarni eslab qoling');
        const before = Number(await time.textContent());
        await page.clock.runFor((before - 3) * 1000);
        await expect(time).toHaveText('3');
        await expect(line).toHaveAttribute('data-tone', 'danger');
        expect(await bar()).toBeCloseTo(30, 1);

        await page.clock.runFor(3000);
        await expect(status(page)).toHaveText('Tartib bilan bosing');
        await expect(time).toHaveText('30');
        await expect(line).toHaveAttribute('data-tone', 'calm');
        expect(await bar()).toBe(100);
        await expect(ready(page)).toBeHidden();
        await page.clock.runFor(26_000);
        await expect(line).toHaveAttribute('data-tone', 'calm');
        await page.clock.runFor(1000);
        await expect(time).toHaveText('3');
        await expect(line).toHaveAttribute('data-tone', 'danger');
        await page.clock.runFor(3000);
        await expect(page.locator('#restart-inline-btn')).toBeVisible();
        await expect(time).toBeHidden();
    });

    for (const key of ['Enter', 'Space']) {
        test(`${key} presses "ready" wherever the focus is on the stage`, async ({ page }) => {
            await play(page);
            await page.evaluate(() => document.activeElement?.blur());
            await page.keyboard.press(key);
            expect(await phase(page)).toBe('play');
            await expect(page.locator('#timer-display')).toHaveText('30');

            await page.keyboard.press(key);
            await expect(page.locator('#timer-display')).toHaveText(/^(30|29)$/);
        });

        test(`${key} on "ready" itself presses it once`, async ({ page }) => {
            await play(page);
            await ready(page).focus();
            await page.keyboard.press(key);
            expect(await phase(page)).toBe('play');
        });
    }

    test('a held key, a key with Ctrl, Alt or Meta, and a key on another control do not press "ready"', async ({ page }) => {
        await openFreeGame(page, { game: 'memory' });
        await page.locator('#ready-btn').focus();
        await page.keyboard.down('Enter');
        await page.locator('.free-game-app[data-screen="play"]').waitFor();
        await page.keyboard.down('Enter');
        await page.keyboard.up('Enter');
        expect(await phase(page), 'held from the start button').toBe('preview');

        await ready(page).focus();
        await page.evaluate(() => document.activeElement.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', repeat: true, bubbles: true, cancelable: true })));
        expect(await phase(page), 'held on the button').toBe('preview');
        await page.evaluate(() => document.activeElement.blur());

        for (const key of ['Control+Enter', 'Alt+Enter', 'Meta+Enter']) {
            await page.keyboard.press(key);
            expect(await phase(page), key).toBe('preview');
        }

        await page.locator('#memory-view-settings').focus();
        await page.keyboard.press('Enter');
        await expect(page.locator('#memory-view-settings')).toHaveAttribute('aria-expanded', 'true');
        expect(await phase(page), 'on the gear').toBe('preview');
    });

    test('no key presses "ready" while the settings card, a window or the sign-up gate is open', async ({ page }) => {
        await play(page);
        const refused = async (state) => {
            for (const key of ['Enter', ' ']) {
                await page.evaluate((name) => document.body.dispatchEvent(new KeyboardEvent('keydown', { key: name, bubbles: true, cancelable: true })), key);
                expect(await phase(page), state).toBe('preview');
            }
        };

        await page.locator('#memory-view-settings').click();
        await expect(page.locator('#memory-view-settings')).toHaveAttribute('aria-expanded', 'true');
        await refused('settings card');

        await page.locator('#memory-leaderboard-btn').click();
        await expect(page.locator('#leaderboard-modal')).toHaveClass(/is-open/);
        await refused('leaderboard');
        await page.keyboard.press('Escape');
        await expect(page.locator('#leaderboard-modal')).not.toHaveClass(/is-open/);

        await page.evaluate(() => document.body.insertAdjacentHTML('beforeend', '<div data-guest-gate id="gate"></div>'));
        await refused('sign-up gate');
        await page.evaluate(() => {
            document.getElementById('gate').hidden = true;
            document.activeElement.blur();
        });
        await page.keyboard.press('Enter');
        expect(await phase(page)).toBe('play');
    });

    test('the cookie notice steps aside for the round and is released, unanswered, by the end window', async ({ page }) => {
        await openFreeGame(page, { game: 'memory', consent: 'none' });
        await expect(banner(page)).toBeVisible();
        await startRound(page);
        await expect(banner(page)).toBeHidden();
        await ready(page).click();
        await card(page, 0).click();
        await expect(banner(page)).toBeHidden();
        await expect(banner(page)).toHaveAttribute('data-place', 'away');
        await awaitResult(page);
        await expect(banner(page)).not.toHaveAttribute('data-place');
        expect(await page.evaluate(() => localStorage.getItem('edugames:cookie-consent'))).toBeNull();
        await page.locator('#result-restart-btn').click();
        await expect(banner(page)).toBeHidden();
    });

    test('a turned or resized screen goes on with the same round', async ({ page }) => {
        const { requests } = await play(page, { size: [390, 844] });
        await memoryLevel(page);
        await page.clock.runFor(700);
        await ready(page).click();
        await card(page, 1).click();
        await freezeClock(page);
        const state = () => page.evaluate(() => [
            ...[...document.querySelectorAll('#grid .card')].map((node) => `${node.dataset.val}${node.className}`),
            ...['score-val', 'level-val', 'timer-display', 'status-text'].map((id) => document.getElementById(id).textContent),
        ].join());
        const before = await state();

        await expectWholeBoard(page, 'turned', [[844, 390], [390, 844], [1920, 953], [568, 320]]);
        expect(await boardSide(page)).toBeGreaterThanOrEqual(248);
        expect(await state()).toBe(before);
        await card(page, 2).click();
        await expect(page.locator('#score-val')).toHaveText('30');
        expect(requests.filter(({ path }) => path.endsWith('/rounds'))).toHaveLength(1);
    });
});
