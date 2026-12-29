import { expect, test } from '@playwright/test';
import { gamePages } from './support/game-pages.mjs';
import {
    awaitMatchResult, awaitResult, chooseMatch, flagRound, loseRound, openFreeGame, shortFlagRound, startMatch, startRound, tapColor,
} from './support/free-game-round.mjs';

const WINDOW = '#resultWindow';
const MATCH = '#mpResultWindow';
const SIZES = [[320, 568], [375, 667], [390, 844], [740, 360], [1366, 641], [1366, 768]];
const REFUSED = { '/rankings': { status: 503, body: {} } };

const presses = (page) => page.evaluate(() => window.__presses);

const fact = (page, name) => page.locator(`${WINDOW} [data-result-fact="${name}"]`);

const lose = async (page, options) => {
    const opened = await openFreeGame(page, options);
    await startRound(page);
    await loseRound[options.game](page);

    return opened;
};

const openFlags = (page, options = {}) => openFreeGame(page, { game: 'flags', edit: shortFlagRound, ...options });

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

    problems.push(...[...document.querySelectorAll('.view-controls--card .view-group--primary button, .view-controls--card .view-group--primary a')]
        .filter((control) => shown(control) && Math.min(control.offsetWidth, control.offsetHeight) < 44).map((control) => `small ${control.id}`));

    if (notice && shown(notice) && notice.getBoundingClientRect().bottom > node.querySelector('.game-result__window').getBoundingClientRect().top) {
        problems.push('notice over the title');
    }

    return problems;
});

const expectWholeAtEverySize = async (page, root, sizes = SIZES) => {
    for (const [width, height] of sizes) {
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
        window.__presses += this.matches('.color-tile, .card, .flag-option') ? 1 : 0;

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

    test('flags ends with the numbers of the round, ignores late presses and starts clean', async ({ page }) => {
        const best = { score: 3, level: 4, time: 9 };
        const { errors, requests } = await openFlags(page, {
            locale: 'ru',
            answer: { '/rankings': (request) => ({ ok: true, updated: true, rankings: [], personal_best: request.method() === 'POST' ? best : null }) },
        });
        await flagRound(page, [true, true, false, true]);
        expect(await presses(page)).toBe(4);
        await page.locator('.flag-option:not(.is-correct)').first().click({ force: true });
        expect(await page.locator(WINDOW).isHidden()).toBe(true);
        expect(await presses(page)).toBe(4);
        await awaitResult(page);

        await expect(page.locator(WINDOW)).toHaveAttribute('data-tone', 'won');
        await expect(page.locator(`${WINDOW} [data-result-score]`)).toHaveText('3/4');
        await expect(fact(page, 'streak')).toHaveText('2');
        await expect(fact(page, 'record')).toHaveText('3/4');
        await expect(page.locator(`${WINDOW} [data-result-badge]`)).toBeVisible();
        await expect(page.locator('#result-restart-btn')).toBeFocused();
        await expect(page.locator('#result-games-link')).toHaveAttribute('href', /\/ru\/games$/);
        expect(requests.filter(({ method, path }) => method === 'POST' && path.endsWith('/rankings'))).toHaveLength(1);
        await expectWholeAtEverySize(page, WINDOW);
        await page.setViewportSize({ width: 320, height: 568 });
        expect(await page.locator(`${WINDOW} .game-result__fact`).evaluateAll((facts) => new Set(facts.map((item) => item.offsetTop)).size), 'the facts share one row').toBe(1);

        await page.keyboard.down('Enter');
        await expect(page.locator(WINDOW)).toBeHidden();
        await expect(page.locator('#game-screen')).toBeVisible();
        await page.keyboard.down('Enter');
        await page.keyboard.up('Enter');
        expect(requests.filter(({ path }) => path.endsWith('/rounds')), 'a held key starts one round').toHaveLength(2);
        await expect(page.locator('#correct-val')).toHaveText('0');
        await expect(page.locator('#streak-val')).toHaveText('0');
        await expect(page.locator('#q-number')).toHaveText('1 / 4');
        expect(errors).toEqual([]);
    });

    test('flags calls a round without a correct answer lost, with no record and nothing saved', async ({ page }) => {
        const { requests } = await openFlags(page);
        await startRound(page);

        for (let question = 0; question < 4; question += 1) {
            await expect(page.locator('.flag-option:enabled')).toHaveCount(4);
            await page.clock.runFor(8600);
        }

        await awaitResult(page);

        await expect(page.locator(WINDOW)).toHaveAttribute('data-tone', 'lost');
        await expect(page.locator(`${WINDOW} [data-result-score]`)).toHaveText('0/4');
        await expect(page.locator(`${WINDOW} [data-result-fact-item="record"]`)).toBeHidden();
        await expect(page.locator(`${WINDOW} [data-result-badge]`)).toBeHidden();
        expect(requests.filter(({ method, path }) => method === 'POST' && path.endsWith('/rankings'))).toHaveLength(0);
    });

    test('flags says that a refused result was not saved, and the leaderboard opens above it', async ({ page }) => {
        await openFlags(page, { locale: 'de', answer: REFUSED });
        await flagRound(page, [true, false, false, false]);
        await awaitResult(page);
        await page.clock.runFor(4000);

        await expect(page.locator(WINDOW)).toHaveAttribute('data-tone', 'finished');
        await expect(page.locator('#score-save-notice')).toBeVisible();
        await expect(page.locator(`${WINDOW} [data-result-badge]`)).toBeHidden();
        await expectWholeAtEverySize(page, WINDOW);

        const opener = page.locator('#result-leaderboard-btn');
        await opener.click();
        await expect(page.locator('#leaderboard-modal')).toHaveClass(/is-open/);
        await page.keyboard.press('Escape');
        await expect(page.locator('#leaderboard-modal')).not.toHaveClass(/is-open/);
        await expect(page.locator(WINDOW)).toBeVisible();
        await expect(opener).toBeFocused();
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

    test('the board under the result takes no focus, and a second Enter does not press the next action', async ({ page }) => {
        await lose(page, { game: 'colors', answer: { '/rounds': async () => new Promise((resolve) => setTimeout(() => resolve({ ok: true, round_token: 'round' }), 700)) } });
        await awaitResult(page);
        const restart = page.locator('#result-restart-btn');
        await expect(restart).toBeFocused();

        await page.locator('#colors-view-settings').press('Enter');
        const reached = [];
        for (let step = 0; step < 6; step += 1) {
            await page.keyboard.press('Shift+Tab');
            reached.push(await page.evaluate(() => document.activeElement.closest('.free-game-shell, .game-play-topbar')?.className ?? ''));
        }
        expect(reached).toEqual(['', '', '', '', '', '']);
        await page.keyboard.press('Escape');

        await restart.focus();
        await page.keyboard.press('Enter');
        await expect(restart).toHaveAttribute('aria-busy', 'true');
        await page.keyboard.press('Enter');
        await expect(page.locator('.free-game-app')).toHaveAttribute('data-screen', 'play');
        await expect(page.locator(WINDOW)).toBeHidden();
        expect(await page.locator('#leaderboard-modal').getAttribute('aria-hidden')).toBe('true');
        await expect(page.locator('.free-game-shell')).not.toHaveAttribute('inert', '');
    });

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
            await chooseMatch(page);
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
            await expect(page.locator('.match-panel')).toHaveCount(2);
            await awaitMatchResult(page);
            await page.locator('#mp-result-setup').click();
            await expect(page.locator(MATCH)).toBeHidden();
            await expect(page.locator('#ready-btn')).toBeVisible();
        });
    }

    for (const game of ['colors', 'memory', 'flags']) {
        test(`${game}: in full screen a double press on the background row is taken as one`, async ({ page }) => {
            await openFreeGame(page, { game, size: [390, 844] });
            await startRound(page);
            await page.locator(`#${game}-view-settings`).click();
            await page.locator(`#${game}-fullscreen`).click();
            await expect(page.locator(`#${game}-fullscreen`)).toHaveAttribute('aria-checked', 'true');
            const panel = page.locator(`#${game}-view-panel`);
            await expect(panel).toHaveCSS('opacity', '1');
            const box = await panel.locator('[data-settings-page]').boundingBox();
            const spot = [box.x + box.width / 2, box.y + box.height / 2];
            await page.evaluate(() => localStorage.removeItem('edugames:game:background-motion'));

            await page.mouse.click(...spot);
            const shield = await page.evaluate(([x, y]) => {
                const node = document.querySelector('[data-settings-shield]');

                return {
                    inner: document.fullscreenElement !== document.documentElement,
                    inside: node?.parentElement === document.fullscreenElement,
                    hit: document.elementFromPoint(x, y) === node,
                };
            }, spot);
            await page.mouse.click(...spot);

            expect(shield).toEqual({ inner: true, inside: true, hit: true });
            await expect(panel.locator('#gameBgPage')).toBeVisible();
            expect(await page.evaluate(() => localStorage.getItem('edugames:game:background-motion'))).toBeNull();
        });

        test(`${game}: every row of the settings card does its work`, async ({ page }) => {
            await openFreeGame(page, { game, size: [1366, 768] });
            await startRound(page);
            const gear = page.locator(`#${game}-view-settings`);
            const full = page.locator(`#${game}-fullscreen`);
            const ground = page.locator(`#${game}-view-panel [data-game-bg-value]`);

            await gear.click();
            await expect(gear).toHaveAttribute('aria-expanded', 'true');

            if (game === 'flags') {
                const sound = page.locator('#sound-toggle-btn');

                await expect(sound).toHaveAttribute('aria-checked', 'true');
                await sound.click();
                await expect(sound).toHaveAttribute('aria-checked', 'false');
                expect(await page.evaluate(() => localStorage.getItem('edugames:free-games:flags:sound'))).toBe('0');
            }

            await expect(full).toHaveAttribute('aria-checked', 'false');
            await full.click();
            await expect(full).toHaveAttribute('aria-checked', 'true');
            expect(await page.evaluate(() => Boolean(document.fullscreenElement))).toBe(true);
            await full.click();
            await expect(full).toHaveAttribute('aria-checked', 'false');

            await page.locator(`#${game}-view-panel [data-settings-page]`).click();
            await ground.nth(2).click();
            await expect(ground.nth(2)).toHaveAttribute('aria-pressed', 'true');
            await expect(ground.first()).toHaveAttribute('aria-pressed', 'false');
            await page.locator(`#${game}-view-panel [data-settings-back]`).click();

            await page.locator(`#${game}-leaderboard-btn`).click();
            await expect(page.locator('#leaderboard-modal')).toHaveClass(/is-open/);
            await expect(gear).toHaveAttribute('aria-expanded', 'false');
        });
    }
});
