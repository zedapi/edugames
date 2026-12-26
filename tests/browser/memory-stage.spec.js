import { expect, test } from '@playwright/test';
import { gamePages } from './support/game-pages.mjs';
import { awaitResult, memoryLevel, memoryMistake, openFreeGame, startRound } from './support/free-game-round.mjs';
import { boardSide, contrast, crosses, expectWholeBoard, focusedId, focusRing, freezeClock, progressOf, refuseAgain, sentAfterStart, STAGE_BACK, STAGE_SIZES } from './support/board-stage.mjs';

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

    for (const [pressed, kind, least] of [[3, 'a number', 0.2], [0, 'an empty card', 0.38]]) {
        test(`a wrong press on ${kind} is named in the line and crossed on that card`, async ({ page }) => {
            await play(page);
            await ready(page).click();
            expect(await crosses(page)).toEqual([]);
            await card(page, pressed).click();
            await expect(status(page)).toHaveRole('status');
            await expect(status(page)).toHaveText('Xato');
            const marks = await crosses(page);
            expect(marks).toHaveLength(1);
            expect(marks[0]).toMatchObject({ value: String(pressed), right: false, colour: 'rgb(255, 255, 255)' });
            expect(marks[0].part).toBeGreaterThanOrEqual(least);
            expect((await paint(page, pressed)).text).toBe(pressed ? String(pressed) : '');

            await page.locator('#restart-inline-btn').click();
            await expect(status(page)).toHaveText('Raqamlarni eslab qoling');
            expect(await crosses(page)).toEqual([]);
        });
    }

    test('the board is a named group, a card is a button whose name keeps the order to itself', async ({ page }) => {
        await play(page);
        await freezeClock(page);
        await expect(page.getByRole('group', { name: 'Xotira mashqi', exact: true })).toHaveAttribute('id', 'grid');
        const names = () => page.locator('#grid .card').evaluateAll((cards) => cards.map((node) => node.getAttribute('aria-label')));
        const values = await page.locator('#grid .card').evaluateAll((cards) => cards.map((node) => Number(node.dataset.val)));
        const withDigits = values.map((value, index) => (value ? `${index + 1}-karta: ${value}` : `${index + 1}-karta`));
        const plain = values.map((_, index) => `${index + 1}-karta`);
        const buttons = page.locator('#grid').getByRole('button');

        await expect(buttons).toHaveCount(16);
        expect(await names()).toEqual(withDigits);
        await expect(card(page, 1)).toBeDisabled();
        await ready(page).click();
        expect(await names()).toEqual(plain);
        await expect(card(page, 1)).toBeEnabled();
        await card(page, 1).click();
        expect(await names()).toEqual(plain.map((name, index) => (values[index] === 1 ? `${name}: 1` : name)));
        await card(page, 3).click();
        expect(await names()).toEqual(withDigits);
        await expect(card(page, 2)).toBeDisabled();
    });

    test('a round is played by the keyboard, and the focus never leaves the stage', async ({ page }) => {
        await openFreeGame(page, { game: 'memory' });
        await page.locator('#ready-btn').focus();
        await page.keyboard.press('Enter');
        await page.locator('.free-game-app[data-screen="play"]').waitFor();
        await expect.poll(() => focusedId(page)).toBe('memory-shell');

        await ready(page).focus();
        await page.keyboard.press('Enter');
        expect(await focusedId(page)).toBe('memory-shell');
        const count = await page.locator('#grid .card:not([data-val="0"])').count();

        for (let value = 1; value <= count; value += 1) {
            await card(page, value).focus();
            await page.keyboard.press(value % 2 ? 'Enter' : 'Space');
        }

        await expect(page.locator('#score-val')).toHaveText(String(count * 5));
        expect(await focusedId(page)).toBe('memory-shell');
        await page.clock.runFor(700);
        await expect(page.locator('#level-val')).toHaveText('2');
        await page.keyboard.press('Enter');
        expect(await phase(page)).toBe('play');

        await card(page, 0).focus();
        await page.keyboard.press('Enter');
        await expect(status(page)).toHaveText('Xato');
        expect(await focusedId(page)).toBe('memory-shell');
        await page.locator('#restart-inline-btn').focus();
        await page.keyboard.press('Enter');
        await expect(page.locator('#restart-inline-btn')).toBeHidden();
        await expect.poll(() => focusedId(page)).toBe('memory-shell');
    });

    for (const theme of ['light', 'dark']) {
        test(`the ring of every focused button is seen, ${theme}`, async ({ page }) => {
            await play(page, { theme });
            await focusRing(page, '#prep-skip-btn', STAGE_BACK[theme]);
            await ready(page).click();
            await focusRing(page, '#grid .card[data-val="1"]', STAGE_BACK[theme]);
            await card(page, 0).click();
            await focusRing(page, '#restart-inline-btn', STAGE_BACK[theme]);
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
        await expect(status(page)).toHaveText('Vaqt tugadi');
    });

    test('a second press on a found card is no mistake, and every level has its own thirty seconds', async ({ page }) => {
        await play(page);
        await freezeClock(page);
        const time = page.locator('#timer-display');
        await ready(page).click();
        await page.clock.runFor(5000);
        await expect(time).toHaveText('25');

        const count = await page.locator('#grid .card:not([data-val="0"])').count();
        await card(page, 1).click();
        await card(page, 1).click();
        await expect(page.locator('#score-val')).toHaveText('5');
        await expect(status(page)).toHaveText('Tartib bilan bosing');

        for (let value = 2; value <= count; value += 1) {
            await card(page, value).click();
        }

        await page.clock.runFor(700);
        await expect(page.locator('#level-val')).toHaveText('2');
        await ready(page).click();
        await expect(time).toHaveText('30');
    });

    test('the clock stands after the end', async ({ page }) => {
        await play(page);
        await freezeClock(page);
        await ready(page).click();
        await page.clock.runFor(1000);
        await card(page, 0).click();
        const left = await page.locator('#timer-display').textContent();
        await page.clock.runFor(3000);
        expect(await page.locator('#timer-display').textContent()).toBe(left);
        await expect(page.locator('#resultWindow')).toBeHidden();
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

    test('"play again" that is refused leaves the focus on the start button', async ({ page }) => {
        await refuseAgain(page, { game: 'memory', lose: () => memoryMistake(page) });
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

    test('every right card sends the score so far, a wrong one sends nothing, and the result follows', async ({ page }) => {
        const { requests } = await play(page);
        await ready(page).click();
        const count = await page.locator('#grid .card:not([data-val="0"])').count();

        for (let value = 1; value <= count; value += 1) {
            await page.clock.fastForward(1000);
            await card(page, value).click();
            await expect.poll(() => progressOf(requests)).toHaveLength(value);
        }

        await page.clock.runFor(700);
        await ready(page).click();
        await card(page, 0).click();
        await awaitResult(page);
        const scores = Array.from({ length: count }, (_, index) => (index + 1) * 5);
        await expect.poll(() => sentAfterStart(requests)).toEqual([...scores.map(() => 'progress'), 'rankings']);
        expect(progressOf(requests)).toEqual(scores.map((score) => ({ round_token: 'round', score })));
    });
});
