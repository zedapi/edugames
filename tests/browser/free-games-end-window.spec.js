import { expect, test } from '@playwright/test';
import { gamePages } from './support/game-pages.mjs';
import {
    awaitMatchResult, awaitResult, loseRound, openFreeGame, startMatch, startRound, tapColor,
} from './support/free-game-round.mjs';

const WINDOW = '#resultWindow';
const MATCH = '#mpResultWindow';
const SIZES = [[320, 568], [390, 844], [740, 360], [1366, 768]];
const REFUSED = { '/rankings': { status: 503, body: {} } };

const presses = (page) => page.evaluate(() => window.__presses);

const fact = (page, name) => page.locator(`${WINDOW} [data-result-fact="${name}"]`);

const lose = async (page, options) => {
    const opened = await openFreeGame(page, options);
    await startRound(page);
    await loseRound[options.game](page);

    return opened;
};

const covered = (page, root) => page.locator(root).evaluate((node) => {
    const reaches = (element) => {
        const { left, right, top, bottom } = element.getBoundingClientRect();

        return left >= 0 && top >= 0 && right <= window.innerWidth && bottom <= window.innerHeight
            && [[left + 10, top + 3], [right - 10, top + 3], [left + 10, bottom - 3], [right - 10, bottom - 3]]
                .every(([x, y]) => element.contains(document.elementFromPoint(x, y)));
    };
    const shown = (element) => element.getClientRects().length > 0;
    const notice = node.querySelector('.game-result__notice');
    const problems = [...node.querySelectorAll('.game-result__action')].filter(shown)
        .filter((element) => ! reaches(element) || element.scrollWidth > element.clientWidth + 1 || parseFloat(getComputedStyle(element).fontSize) < 13)
        .map((element) => element.textContent.trim());

    if (node.scrollHeight > node.clientHeight + 1) {
        problems.push('scrolls');
    }

    if (notice && shown(notice) && notice.getBoundingClientRect().bottom > node.querySelector('.game-result__window').getBoundingClientRect().top) {
        problems.push('notice over the title');
    }

    return problems;
});

const expectWholeAtEverySize = async (page, root) => {
    for (const [width, height] of SIZES) {
        await page.setViewportSize({ width, height });
        await expect.poll(() => covered(page, root), { message: `${width}x${height}` }).toEqual([]);
    }
};

test.beforeAll(() => {
    test.setTimeout(150_000);
    gamePages();
});

test.beforeEach(({ page }) => page.addInitScript(() => {
    const { animate } = Element.prototype;
    window.__presses = 0;
    Element.prototype.animate = function (...frames) {
        window.__presses += this.matches('.color-tile, .card') ? 1 : 0;

        return animate.apply(this, frames);
    };
}));

test.describe('free games: the end of a round', () => {
    test('colors ends with the numbers of the round, ignores late presses and starts clean', async ({ page }) => {
        const { errors, requests } = await lose(page, { game: 'colors', locale: 'ru' });
        const score = page.locator('#score-val');

        expect(await presses(page)).toBe(3);
        await tapColor(page, true);
        expect(await page.locator(WINDOW).isHidden()).toBe(true);
        expect(await presses(page)).toBe(3);
        await awaitResult(page);

        await expect(page.locator(WINDOW)).toHaveAttribute('data-tone', 'lost');
        await expect(page.locator(`${WINDOW} [data-result-score]`)).toHaveText('20');
        await expect(fact(page, 'level')).toHaveText('3');
        await expect(fact(page, 'time')).toHaveText(/^\d+ /);
        await expect(page.locator(`${WINDOW} [data-result-badge]`)).toBeVisible();
        await expect(page.locator('#score-save-notice')).toBeHidden();
        await expect(page.locator('#result-restart-btn')).toBeFocused();
        await expect(page.locator('#result-games-link')).toHaveAttribute('href', /\/ru\/games$/);
        expect(requests.filter(({ method, path }) => method === 'POST' && path.endsWith('/rankings'))).toHaveLength(1);
        await expectWholeAtEverySize(page, WINDOW);

        await page.locator('#result-restart-btn').click();
        await expect(page.locator(WINDOW)).toBeHidden();
        await expect(score).toHaveText('0');
        await expect(page.locator('#level-val')).toHaveText('1');
        await expect(page.locator('#color-board .color-tile')).toHaveCount(4);
        await tapColor(page, true);
        await expect(score).toHaveText('10');
        expect(errors).toEqual([]);
    });

    test('memory ends with the numbers of the round and starts clean', async ({ page }) => {
        const { errors } = await openFreeGame(page, { game: 'memory', locale: 'es' });
        await startRound(page);
        await page.locator('#grid .card').first().dispatchEvent('click');
        expect(await presses(page), 'while the numbers are shown').toBe(0);
        await loseRound.memory(page);
        expect(await presses(page)).toBe(5);
        await page.locator('#grid .card[data-val="1"]').dispatchEvent('click');
        await expect(page.locator('#score-val')).toHaveText('20');
        expect(await page.locator(WINDOW).isHidden()).toBe(true);
        expect(await presses(page)).toBe(5);
        await awaitResult(page);

        await expect(page.locator(WINDOW)).toHaveAttribute('data-tone', 'lost');
        await expect(page.locator(`${WINDOW} [data-result-score]`)).toHaveText('20');
        await expect(fact(page, 'level')).toHaveText('2');
        await expect(page.locator(`${WINDOW} [data-result-badge]`)).toBeVisible();
        await expect(fact(page, 'record')).toHaveText('20');
        await expect(page.locator('#result-restart-btn')).toBeFocused();
        await expectWholeAtEverySize(page, WINDOW);

        await page.locator('#result-restart-btn').click();
        await expect(page.locator(WINDOW)).toBeHidden();
        await expect(page.locator('#score-val')).toHaveText('0');
        await expect(page.locator('#level-val')).toHaveText('1');
        expect(errors).toEqual([]);
    });

    test('colors shows a victory after the last level', async ({ page }) => {
        await openFreeGame(page, { game: 'colors' });
        await startRound(page);

        for (let level = 1; level <= 30; level += 1) {
            await tapColor(page, true);
        }

        await awaitResult(page);
        await expect(page.locator(WINDOW)).toHaveAttribute('data-tone', 'won');
        await expect(page.locator(`${WINDOW} [data-result-score]`)).toHaveText('300');
        await expect(fact(page, 'level')).toHaveText('30');
    });

    for (const [game, locale] of [['colors', 'ru'], ['memory', 'es']]) {
        test(`${game} says that a refused result was not saved, clear of the title`, async ({ page }) => {
            await lose(page, { game, locale, answer: REFUSED });
            await awaitResult(page);
            await page.clock.runFor(4000);

            await expect(page.locator('#score-save-notice')).toBeVisible();
            await expect(page.locator('#score-save-notice')).toHaveAttribute('role', 'alert');
            await expect(page.locator(`${WINDOW} [data-result-badge]`)).toBeHidden();
            await expectWholeAtEverySize(page, WINDOW);
        });
    }

    test('the leaderboard opens above the result, holds Tab and gives the focus back', async ({ page }) => {
        await lose(page, { game: 'colors' });
        await awaitResult(page);
        await page.locator('#result-leaderboard-btn').click();

        const board = page.locator('#leaderboard-modal');
        await expect(board).toHaveClass(/is-open/);
        expect(await board.evaluate((node) => node.contains(document.elementFromPoint(innerWidth / 2, innerHeight / 2)))).toBe(true);

        for (const key of ['Tab', 'Tab', 'Tab', 'Shift+Tab', 'Shift+Tab']) {
            await page.keyboard.press(key);
            expect(await board.evaluate((node) => node.contains(document.activeElement)), key).toBe(true);
        }

        await page.keyboard.press('Escape');
        await expect(board).not.toHaveClass(/is-open/);
        await expect(page.locator(WINDOW)).toBeVisible();
        await expect(page.locator('#result-leaderboard-btn')).toBeFocused();

        await page.locator('#colors-view-settings').click();
        await page.locator('#colors-leaderboard-btn').click();
        await expect(board).toHaveClass(/is-open/);
        await page.keyboard.press('Escape');
        await expect(page.locator('#result-restart-btn')).toBeFocused();
    });

    for (const game of ['colors', 'memory']) {
        test(`${game} names the places of several players and leads to a new round or a new setup`, async ({ page }) => {
            await openFreeGame(page, { game, locale: 'de', size: [1366, 768] });
            await page.locator('.mp-chip:has(input[name="mp-count"][value="2"])').click();
            await page.locator('#mp-name-1').fill('Ada');
            await page.locator('#mp-name-2').fill('Bek');
            await startMatch(page);
            await awaitMatchResult(page);

            await expect(page.locator(MATCH)).toHaveAttribute('data-tone', 'finished');
            await expect(page.locator('#mp-ranking > li')).toHaveCount(2);
            await expect(page.locator('#mp-ranking')).toContainText('Ada');
            await expect(page.locator('#mp-ranking')).toContainText('Bek');
            await expect(page.locator('#mp-result-again')).toBeFocused();
            await expect(page.locator(WINDOW)).toBeHidden();
            await expectWholeAtEverySize(page, MATCH);

            await page.setViewportSize({ width: 1366, height: 768 });
            await page.locator('#mp-result-again').click();
            await expect(page.locator(MATCH)).toBeHidden();
            await expect(page.locator('.mp-panel')).toHaveCount(2);
            await awaitMatchResult(page);
            await page.locator('#mp-result-setup').click();
            await expect(page.locator(MATCH)).toBeHidden();
            await expect(page.locator('#ready-btn')).toBeVisible();
        });
    }

    for (const game of ['colors', 'memory']) {
        test(`${game}: every row of the settings card does its work`, async ({ page }) => {
            await openFreeGame(page, { game, size: [1366, 768] });
            await startRound(page);
            const gear = page.locator(`#${game}-view-settings`);
            const full = page.locator(`#${game}-fullscreen`);
            const ground = page.locator(`#${game}-view-panel [data-game-bg-value]`);

            await gear.click();
            await expect(gear).toHaveAttribute('aria-expanded', 'true');
            await expect(full).toHaveAttribute('aria-checked', 'false');
            await full.click();
            await expect(full).toHaveAttribute('aria-checked', 'true');
            expect(await page.evaluate(() => Boolean(document.fullscreenElement))).toBe(true);
            await full.click();
            await expect(full).toHaveAttribute('aria-checked', 'false');

            await ground.nth(2).click();
            await expect(ground.nth(2)).toHaveAttribute('aria-pressed', 'true');
            await expect(ground.first()).toHaveAttribute('aria-pressed', 'false');

            await page.locator(`#${game}-leaderboard-btn`).click();
            await expect(page.locator('#leaderboard-modal')).toHaveClass(/is-open/);
            await expect(gear).toHaveAttribute('aria-expanded', 'false');
        });
    }
});
