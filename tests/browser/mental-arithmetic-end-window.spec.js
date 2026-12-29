import { expect, test } from '@playwright/test';
import { gamePages } from './support/game-pages.mjs';
import { openFreeGame } from './support/free-game-round.mjs';

const GAME = 'mental-arithmetic';
const STORE = `edugames:free-games:${GAME}`;
const WINDOW = '#resultWindow';
const SIZES = [[320, 568], [390, 844], [740, 360], [1366, 768]];
const SESSION = { stage: null, method: 'individual', operation: 'addsub', law: 'simple', numbers: 2, digits: 1, examples: 5, pause_ms: 500 };
const STAGE = { ...SESSION, stage: 1, numbers: 3, examples: 10, pause_ms: 3000 };
const BEST = { rank: 1, username: 'Harness Player', level: 2, score: 900, time: 40 };
const REFUSED = { '/rankings': { status: 503, body: {} } };

const right = (count) => Array(count).fill(true);
const wrong = (count) => Array(count).fill(false);
const fact = (page, name) => page.locator(`${WINDOW} [data-result-fact="${name}"]`);
const score = (page) => page.locator(`${WINDOW} [data-result-score]`);
const badge = (page) => page.locator(`${WINDOW} [data-result-badge]`);
const presses = (page) => page.evaluate(() => window.__presses);

const until = async (page, selector) => {
    for (let step = 0; step < 15; step += 1) {
        if (await page.locator(selector).isVisible()) {
            return;
        }

        await page.clock.runFor(1000);
    }

    throw new Error(`${selector} never appeared`);
};

const open = async (page, { settings = SESSION, record = null, ...options } = {}) => {
    await page.addInitScript(({ store, stored, best }) => {
        const { animate } = Element.prototype;
        window.__presses = 0;
        window.__flashed = [];
        Element.prototype.animate = function (...frames) {
            window.__presses += this.matches('.ma-key') ? 1 : 0;

            return animate.apply(this, frames);
        };
        localStorage.setItem(`${store}:settings`, JSON.stringify(stored));

        if (best) {
            localStorage.setItem(`${store}:high-score`, best);
        }

        document.addEventListener('DOMContentLoaded', () => {
            const term = document.getElementById('ma-term');
            new MutationObserver(() => term.textContent && window.__flashed.push(term.textContent)).observe(term, { childList: true });
        });
    }, { store: STORE, stored: settings, best: record });

    return openFreeGame(page, { game: GAME, ...options });
};

const start = async (page, button = '#ma-start-btn') => {
    await page.locator(button).click();
    await page.locator('#ma-countdown').waitFor();
};

const answer = async (page, answers) => {
    for (const correct of answers) {
        await until(page, '#ma-answer');
        const sum = await page.evaluate(() => window.__flashed.splice(0)
            .reduce((total, term) => total + Number(term.replace('−', '-')), 0));

        for (const digit of String(correct ? sum : sum + 1)) {
            await page.locator(`.ma-key[data-key="${digit}"]`).click();
        }

        await page.locator('.ma-key[data-key="ok"]').click();
        await page.clock.runFor(300);

        if (! correct) {
            await page.locator('#ma-feedback-next').click();
        }
    }

    await until(page, WINDOW);
    await page.clock.runFor(300);
};

const covered = (page) => page.locator(WINDOW).evaluate((node) => {
    const reaches = (element) => {
        const { left, right: end, top, bottom } = element.getBoundingClientRect();

        return left >= 0 && top >= 0 && end <= window.innerWidth && bottom <= window.innerHeight
            && [[left + 10, top + 3], [end - 10, top + 3], [left + 10, bottom - 3], [end - 10, bottom - 3]]
                .every(([x, y]) => element.contains(document.elementFromPoint(x, y)));
    };
    const shown = (element) => element && element.getClientRects().length > 0;
    const problems = [...node.querySelectorAll('.game-result__action, .game-result__title, .game-result__detail')].filter(shown)
        .filter((element) => ! reaches(element) || element.scrollWidth > element.clientWidth + 1 || parseFloat(getComputedStyle(element).fontSize) < 13)
        .map((element) => element.id || element.className);
    const notice = node.querySelector('.game-result__notice');

    if (node.scrollHeight > node.clientHeight + 1) {
        problems.push('scrolls');
    }

    if (shown(notice) && notice.getBoundingClientRect().bottom > node.querySelector('.game-result__window').getBoundingClientRect().top) {
        problems.push('notice over the title');
    }

    return problems;
});

const expectWholeAtEverySize = async (page) => {
    await page.evaluate(() => document.fullscreenElement && document.exitFullscreen());

    for (const [width, height] of SIZES) {
        await page.setViewportSize({ width, height });
        await expect.poll(() => covered(page), { message: `${width}x${height}` }).toEqual([]);
    }
};

test.beforeAll(() => {
    test.setTimeout(150_000);
    gamePages();
});

test.describe('mental arithmetic: the end of a session', () => {
    test('a passed stage shows the numbers of the round and leads to the next stage', async ({ page }) => {
        const { errors, requests } = await open(page, { settings: STAGE, locale: 'de' });
        await start(page);
        await answer(page, right(10));

        await expect(page.locator(WINDOW)).toHaveAttribute('data-tone', 'won');
        await expect(score(page)).toHaveText('10 / 10');
        await expect(fact(page, 'points')).toHaveText(await page.locator('#score-val').innerText());
        await expect(fact(page, 'time')).toHaveText(/^1:\d\d$/);
        await expect(fact(page, 'record')).toHaveText(await fact(page, 'points').innerText());
        await expect(fact(page, 'level')).toBeHidden();
        await expect(badge(page)).toBeVisible();
        await expect(page.locator('.game-result__confetti')).toHaveCount(1);
        await expect(page.locator('#ma-review-list > .is-correct')).toHaveCount(10);
        await expect(page.locator('#ma-next-stage-btn')).toBeFocused();
        expect(requests.filter(({ method, path }) => method === 'POST' && path.endsWith('/rankings'))).toHaveLength(1);
        await expectWholeAtEverySize(page);

        await start(page, '#ma-next-stage-btn');
        await expect(page.locator(WINDOW)).toBeHidden();
        await expect(page.locator('#score-val')).toHaveText('0');
        expect(await page.evaluate((store) => JSON.parse(localStorage.getItem(`${store}:settings`)).stage, STORE)).toBe(2);
        expect(errors).toEqual([]);
    });

    test('a session of one\'s own names its difficulty, keeps the old record and starts clean', async ({ page }) => {
        const { errors } = await open(page, { record: '900', locale: 'ru' });
        await start(page);
        await answer(page, [...wrong(3), ...right(2)]);

        expect(await presses(page)).toBeGreaterThanOrEqual(10);
        await expect(page.locator(WINDOW)).toHaveAttribute('data-tone', 'finished');
        await expect(score(page)).toHaveText('2 / 5');
        await expect(fact(page, 'record')).toHaveText('900');
        await expect(fact(page, 'level')).toHaveText(/^\d+ \/ 10$/);
        expect(await badge(page).isHidden(), 'a new record beside an old one').toBe(true);
        await expect(page.locator('#ma-next-stage-btn')).toBeHidden();
        await expect(page.locator('#ma-review-list > .is-wrong')).toHaveCount(3);
        await expect(page.locator('#ma-to-settings-btn')).toHaveText('Настройки');
        await expect(page.locator('#ma-again-btn')).toBeFocused();
        await expectWholeAtEverySize(page);

        await start(page, '#ma-again-btn');
        await expect(page.locator(WINDOW)).toBeHidden();
        await expect(page.locator('#score-val')).toHaveText('0');
        await answer(page, right(5));
        await expect(score(page)).toHaveText('5 / 5');
        await expect(page.locator('#ma-review-list > li')).toHaveCount(5);
        expect(errors).toEqual([]);
    });

    test('a refused result says so, without a new record and without confetti below 90 percent', async ({ page }) => {
        await open(page, { answer: REFUSED, locale: 'es' });
        await start(page);
        await answer(page, [...right(4), false]);

        await expect(page.locator(WINDOW)).toHaveAttribute('data-tone', 'won');
        expect(await page.locator('.game-result__confetti').count(), 'confetti at 4 of 5').toBe(0);
        await page.clock.runFor(4000);
        await expect(page.locator('#ma-submit-error')).toBeVisible();
        await expect(badge(page)).toBeHidden();
        await expectWholeAtEverySize(page);
    });

    test('a stage not passed gives its rule and no record that does not exist', async ({ page }) => {
        const { requests } = await open(page, { settings: STAGE, locale: 'es' });
        await start(page);
        await answer(page, wrong(10));

        await expect(page.locator(WINDOW)).toHaveAttribute('data-tone', 'lost');
        await expect(score(page)).toHaveText('0 / 10');
        await expect(page.locator(`${WINDOW} [data-result-message]`)).toContainText('7');
        await expect(fact(page, 'record')).toBeHidden();
        await expect(page.locator('#ma-to-settings-btn')).toHaveText('Etapas');
        await expect(page.locator('#ma-next-stage-btn')).toBeHidden();
        expect(requests.filter(({ method, path }) => method === 'POST' && path.endsWith('/rankings'))).toEqual([]);
        await expectWholeAtEverySize(page);
    });

    test('a class session grades nobody, and Escape leads back to the stages', async ({ page }) => {
        await open(page, {
            settings: { ...SESSION, method: 'group' },
            record: '900',
            size: [1366, 768],
            answer: { '/rankings': { ok: true, rankings: [BEST], personal_best: BEST } },
        });
        await start(page);
        await until(page, '#ma-ask');
        await page.clock.runFor(300);
        await page.locator('#ma-view-settings').click();
        await page.keyboard.press('PageDown');
        await expect(page.locator('#ma-ask'), 'a key answers under the open card').toBeVisible();
        await page.locator('#ma-view-settings').click();

        for (let example = 0; example < 5; example += 1) {
            await until(page, '#ma-ask');
            await page.clock.runFor(300);
            await page.keyboard.press('PageDown');
            await expect(page.locator('#ma-reveal')).toBeVisible();
            await page.clock.runFor(300);
            await page.keyboard.press('PageDown');
        }

        await expect(page.locator(WINDOW)).toHaveAttribute('data-tone', 'finished');
        await page.clock.runFor(300);
        await page.locator('#ma-view-settings').click();
        await page.locator('#ma-leaderboard-btn').click();
        await expect(page.locator('#leaderboard-modal')).toHaveClass(/is-open/);
        await expect(page.locator('#leaderboard-list .leaderboard-item')).toHaveCount(1);
        await page.keyboard.press('Escape');
        await expect(page.locator('#leaderboard-modal')).not.toHaveClass(/is-open/);
        await expect(page.locator('#ma-again-btn')).toBeFocused();

        await expect(page.locator(`${WINDOW} [data-result-message]`)).toContainText('5/5');
        await expect(page.locator(`${WINDOW} [data-result-total]`)).toBeHidden();
        expect(await page.locator(`${WINDOW} [data-result-fact]:visible`).evaluateAll((nodes) => nodes.map((node) => node.dataset.resultFact))).toEqual(['time']);
        await expect(page.locator('#ma-review-list > li')).toHaveCount(5);
        await expectWholeAtEverySize(page);

        await page.keyboard.press('Escape');
        await expect(page.locator(WINDOW)).toBeHidden();
        await expect(page.locator('.free-game-app')).toHaveAttribute('data-screen', 'settings');
        await expect(page.locator('#ma-start-btn')).toBeFocused();
    });

    test('every row of the settings card does its work', async ({ page }) => {
        await open(page, { size: [1366, 768] });
        const gear = page.locator('#ma-view-settings');
        const mute = page.locator('#ma-sound-toggle');
        const full = page.locator('#ma-fullscreen');
        const ground = page.locator('#ma-zoom-group [data-game-bg-value]');

        await gear.click();
        await page.locator('#ma-vol-up').click();
        await expect(page.locator('#ma-vol-label')).toHaveText('50%');
        await page.locator('#ma-vol-down').click();
        await expect(page.locator('#ma-vol-label')).toHaveText('40%');
        await expect(mute).toHaveAttribute('aria-checked', 'true');
        await mute.click();
        await expect(mute).toHaveAttribute('aria-checked', 'false');
        await expect(mute).toHaveAccessibleName('Ovoz');
        await page.locator('#ma-zoom-out').click();
        await expect(page.locator('#ma-zoom-label')).toHaveText('90%');
        await page.locator('#ma-zoom-in').click();
        await expect(page.locator('#ma-zoom-label')).toHaveText('100%');
        await full.click();
        await expect(full).toHaveAttribute('aria-checked', 'true');
        await full.click();
        await expect(full).toHaveAttribute('aria-checked', 'false');
        await page.locator('#ma-zoom-group [data-settings-page]').click();
        await ground.nth(2).click();
        await expect(ground.nth(2)).toHaveAttribute('aria-pressed', 'true');
        await page.locator('#ma-zoom-group [data-settings-back]').click();
        await page.locator('#ma-leaderboard-btn').click();
        await expect(page.locator('#leaderboard-modal')).toHaveClass(/is-open/);
        await expect(gear).toHaveAttribute('aria-expanded', 'false');
        await page.keyboard.press('Escape');

        await page.setViewportSize({ width: 390, height: 844 });
        await gear.click();
        await expect(page.locator('#ma-size-row')).toBeHidden();
        await expect(page.locator('#ma-start-btn')).toBeVisible();
        expect(await page.evaluate(() => {
            const card = document.getElementById('ma-zoom-group').getBoundingClientRect();
            const button = document.getElementById('ma-start-btn').getBoundingClientRect();

            return card.bottom <= button.top || card.right <= button.left;
        }), 'the card covers the start button').toBe(true);
    });
});
