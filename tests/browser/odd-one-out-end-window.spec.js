import { expect, test } from '@playwright/test';
import { gamePages, openGame } from './support/game-pages.mjs';

const WINDOW = '#resultLayer';
const DETAIL = `${WINDOW} [data-result-detail]`;
const FORM = `${WINDOW} [data-rank-form]`;
const STATUS = `${WINDOW} [data-rank-status]`;
const ADVANCE_MS = 1300;
const QUESTIONS = 4;
const SIZES = [[320, 568], [375, 667], [390, 844], [740, 360], [1366, 641], [1366, 768]];
const RANKINGS = Array.from({ length: 10 }, (_, index) => ({ rank: index + 1, username: index === 3 ? 'Aziza' : `Player ${index + 1}`, score: 10 - index, time: 30 + index }));
const SAVED = { data: { ranked: true, updated: true, duration: 80, rankings: RANKINGS, personal_best: { username: 'Aziza', score: 7, time: 33 } } };

async function open(page, { ranked = true, wrong = () => false, refused = false, result = SAVED, ...options } = {}) {
    const round = { questions: [], asked: 0 };

    await page.addInitScript(({ advance, count }) => {
        const wait = window.setTimeout;
        const move = Element.prototype.animate;
        let boot = null;

        window.moved = [];
        Object.defineProperty(window, '__ODD_ONE_OUT__', {
            get: () => boot,
            set: (value) => { boot = { ...value, questions: value.questions.slice(0, count) }; },
        });
        window.setTimeout = (run, delay, ...rest) => wait(run, delay === advance ? 0 : delay, ...rest);
        Element.prototype.animate = function animate(...rest) {
            window.moved.push(this.className);

            return move.apply(this, rest);
        };
    }, { advance: ADVANCE_MS, count: QUESTIONS });

    const opened = await openGame(page, {
        game: ranked ? 'odd-one-out-ranked' : 'odd-one-out',
        answer: {
            '/plays': { ok: true },
            '/result': result,
            '/check': (request) => {
                const { question_id: questionId, option_id: optionId } = JSON.parse(request.postData());
                const missed = wrong(round.asked);
                const { options: choices } = round.questions.find(({ id }) => id === questionId);

                round.asked += 1;

                if (refused) {
                    return { status: 409, body: {} };
                }

                return { data: { correct: !missed, correct_option_id: missed ? choices.find(({ id }) => id !== optionId).id : optionId, duration: 75 } };
            },
        },
        ...options,
    });

    round.questions = await page.evaluate(() => window.__ODD_ONE_OUT__.questions);

    return { ...opened, round, checks: () => opened.requests.filter(({ path }) => path.endsWith('/check')).length };
}

async function finish(page, { questions }) {
    for (let number = 1; number <= questions.length; number += 1) {
        await expect(page.locator('#currentRound')).toHaveText(String(number));
        await page.locator('.oo-item').first().click();
    }

    await expect(page.locator(WINDOW)).toBeVisible();
    await page.waitForTimeout(300);
}

const free = (locator) => locator.evaluate((element) => {
    const { left, right, top, bottom } = element.getBoundingClientRect();

    return left >= 0 && top >= 0 && right <= window.innerWidth && bottom <= window.innerHeight
        && [[left + 6, top + 6], [(left + right) / 2, (top + bottom) / 2], [left + 6, bottom - 6], [right - 6, bottom - 6]]
            .every(([x, y]) => element.contains(document.elementFromPoint(x, y)));
});

test.beforeAll(() => {
    test.setTimeout(150_000);
    gamePages();
});

test.describe('odd one out: the end of a round', () => {
    test('shows the numbers and the missed answer of the round, with the clock stopped', async ({ page }) => {
        const { errors, checks, round } = await open(page, { wrong: (asked) => asked === 1 || asked === 2 });
        const total = round.questions.length;

        await page.locator('#viewSettingsBtn').click();
        await finish(page, round);

        await expect(page.locator(WINDOW)).toHaveAttribute('data-tone', 'won');
        await expect(page.locator(`${WINDOW}Title`)).toHaveText('Bosqich yakunlandi');
        await expect(page.locator(`${WINDOW} [data-result-score]`)).toHaveText(`${total - 2}/${total}`);
        await expect(page.locator(`${WINDOW} [data-result-fact="time"]`)).toHaveText('01:15');
        await expect(page.locator('.game-result__confetti span')).toHaveCount(36);
        await expect(page.locator('#replayBtn')).toBeFocused();
        await expect(page.locator('#hubLink')).toHaveAttribute('href', '/uz/games/odd-one-out');
        await expect(page.locator('#viewSettingsBtn')).toHaveAttribute('aria-expanded', 'false');
        await expect(page.locator(`${DETAIL} [data-review-list] li`)).toHaveCount(2);
        await expect(page.locator(`${DETAIL} [data-review-list]`)).toContainText(round.questions[1].prompt);
        await expect(page.locator(`${DETAIL} [data-review-title]`)).toBeVisible();
        expect(await page.locator(`${DETAIL} [data-review-empty]`).isHidden()).toBe(true);
        expect(await page.evaluate(() => window.moved.filter((name) => /\boo-item\b/.test(name)).length)).toBe(total);

        await page.locator('.oo-item').first().evaluate((answer) => answer.click());
        await page.waitForTimeout(1100);
        await expect(page.locator('#timerValue')).toHaveText('01:15');
        expect(await page.locator('#checkStatus').isHidden()).toBe(true);
        expect(checks()).toBe(total);
        expect(errors).toEqual([]);
    });

    test('says that nothing was missed, and play again gives a clean round', async ({ page }) => {
        const { round } = await open(page);
        await finish(page, round);

        await expect(page.locator(`${DETAIL} [data-review-empty]`)).toBeVisible();
        expect(await page.locator(`${DETAIL} [data-review-title]`).isHidden()).toBe(true);
        expect(await page.locator(`${DETAIL} [data-review-list]`).isHidden()).toBe(true);

        await Promise.all([page.waitForEvent('load'), page.locator('#replayBtn').click()]);
        expect(await page.locator(WINDOW).isHidden()).toBe(true);
        await expect(page.locator('#currentRound')).toHaveText('1');
        await expect(page.locator('#scoreValueMini')).toHaveText('0');
        await expect(page.locator('#timerValue')).toHaveText(/^00:0\d$/);
        await expect(page.locator('.oo-item').first()).toBeEnabled();
    });

    test('does not call a round faultless whose answers the server did not count', async ({ page }) => {
        const { round } = await open(page, { refused: true });
        await finish(page, round);

        await expect(page.locator(WINDOW)).toHaveAttribute('data-tone', 'finished');
        expect(await page.locator(`${WINDOW} [data-result-message]`).isHidden()).toBe(true);
        expect(await page.locator(`${WINDOW} [data-result-score]`).isHidden()).toBe(true);
        expect(await page.locator(`${DETAIL} [data-review-empty]`).isHidden()).toBe(true);
        expect(await page.locator(`${DETAIL} [data-review-title]`).isHidden()).toBe(true);
    });

    test('keeps every action whole and free after a lost round on every screen', async ({ page }) => {
        const { round } = await open(page, { ranked: false, wrong: () => true, locale: 'ru' });
        await finish(page, round);

        await expect(page.locator(WINDOW)).toHaveAttribute('data-tone', 'lost');
        await expect(page.locator(`${WINDOW}Message`)).toHaveText('К сожалению, не дано ни одного правильного ответа');
        await expect(page.locator('.game-result__confetti')).toHaveCount(0);
        await expect(page.locator(`${DETAIL} [data-unranked] a`)).toHaveAttribute('href', '/ru/games/odd-one-out');
        await expect(page.locator(FORM)).toHaveCount(0);

        for (const [width, height] of SIZES) {
            await page.setViewportSize({ width, height });
            await page.waitForTimeout(100);

            for (const control of ['#replayBtn', '#hubLink', '[data-result-copy]', '#homeBtn', '#viewSettingsBtn']) {
                expect(await free(page.locator(control)), `${control} at ${width}x${height}`).toBe(true);
            }

            const room = await page.locator(DETAIL).evaluate((box) => [box.clientHeight, box.scrollWidth - box.clientWidth]);
            expect(room[0]).toBeGreaterThanOrEqual(100);
            expect(room[1]).toBeLessThanOrEqual(0);
        }
    });
});

test.describe('odd one out: the name for the leaderboard', () => {
    test('is in sight without scrolling', async ({ page }) => {
        const { round } = await open(page, { wrong: () => true, size: [1366, 641] });
        await finish(page, round);

        for (const [width, height] of [[1366, 641], [1366, 768], [390, 844]]) {
            await page.setViewportSize({ width, height });
            await expect.poll(() => free(page.locator(`${FORM} [data-rank-submit]`)), `${width}x${height}`).toBe(true);
        }
    });

    test('says what is wrong, saves, and shows the table inside the scrolling part', async ({ page }) => {
        const { round, requests } = await open(page, { size: [320, 568] });
        await finish(page, round);

        await page.locator(`${FORM} [data-rank-submit]`).click();
        await expect(page.locator(STATUS)).toHaveText('Natijani saqlash uchun ismingizni kiriting.');
        expect(await free(page.locator(STATUS))).toBe(true);

        await page.locator(`${FORM} input`).fill('Aziza');
        await page.keyboard.press('Enter');
        await expect(page.locator(STATUS)).toHaveText('Natijangiz saqlandi.');
        await expect(page.locator(STATUS)).toBeFocused();
        expect(await page.locator(FORM).isHidden()).toBe(true);
        await expect(page.locator(`${WINDOW} [data-result-fact="time"]`)).toHaveText('01:20');
        expect(await free(page.locator(STATUS))).toBe(true);
        expect(JSON.parse(requests.find(({ path }) => path.endsWith('/result')).body)).toEqual({ username: 'Aziza' });

        await expect(page.locator(`${WINDOW} [data-rank-best]`)).toContainText('7');
        await page.locator(`${WINDOW} [data-rank-best]`).evaluate((line) => line.scrollIntoView({ block: 'end' }));
        expect(await free(page.locator(`${WINDOW} [data-rank-best]`))).toBe(true);
        expect(await free(page.locator(`${WINDOW} [data-rank-board] tr`).last())).toBe(true);
        expect(await page.locator(WINDOW).evaluate((root) => [root.scrollTop, root.scrollHeight - root.clientHeight])).toEqual([0, 0]);
        await expect(page.locator(`${WINDOW} [data-rank-board] .is-own`)).toContainText('Aziza');
    });

    test('keeps the field and save above the keyboard, whichever way the phone makes room for it', async ({ page }) => {
        const { round } = await open(page, { wrong: (asked) => asked < 3 });
        await finish(page, round);
        const input = page.locator(`${FORM} input`);
        const save = page.locator(`${FORM} [data-rank-submit]`);
        const bottoms = async () => Promise.all([input, save].map((control) => control.evaluate((node) => node.getBoundingClientRect().bottom)));

        await input.click();
        await page.evaluate(() => {
            Object.defineProperty(window.visualViewport, 'height', { configurable: true, get: () => 420 });
            window.visualViewport.dispatchEvent(new Event('resize'));
        });
        await page.keyboard.type('Aziza');
        expect(await free(input)).toBe(true);
        expect(await free(save)).toBe(true);
        expect(Math.max(...await bottoms())).toBeLessThanOrEqual(420);

        await page.evaluate(() => {
            delete window.visualViewport.height;
            window.visualViewport.dispatchEvent(new Event('resize'));
        });
        expect(await page.locator(WINDOW).evaluate((root) => root.clientHeight)).toBe(844);

        await page.setViewportSize({ width: 390, height: 420 });
        await page.waitForTimeout(100);
        await page.keyboard.type(' K');
        await expect(input).toHaveValue('Aziza K');
        expect(await free(input)).toBe(true);
        expect(await free(save)).toBe(true);
    });
});

test.describe('odd one out: the settings card', () => {
    test('works row by row, and the board never lies under the buttons', async ({ page }) => {
        await open(page, { size: [1366, 768], consent: 'none' });
        const below = () => page.evaluate(() => document.querySelector('#stageWrapper').getBoundingClientRect().bottom
            - document.querySelector('#homeBtn').getBoundingClientRect().top);

        expect(await below()).toBeLessThanOrEqual(0);
        await page.locator('#viewSettingsBtn').click();
        await expect(page.locator('#viewCluster')).toHaveClass(/is-open/);

        const sound = page.locator('#soundBtn');
        await expect(sound).toHaveRole('switch');
        await expect(sound).toHaveAccessibleName('Ovoz');
        await expect(sound).toHaveAttribute('aria-checked', 'true');
        await sound.click();
        await expect(sound).toHaveAttribute('aria-checked', 'false');
        expect(await page.evaluate(() => localStorage.getItem('edugames:odd-one-out:sound'))).toBe('off');

        await page.locator('#zoomInBtn').click();
        await expect(page.locator('#zoomLabel')).toHaveText('110%');
        expect(await below()).toBeLessThanOrEqual(0);
        await page.locator('#zoomOutBtn').click();
        await expect(page.locator('#zoomLabel')).toHaveText('100%');

        const screen = page.locator('#fullscreenBtn');
        await screen.click();
        await expect(screen).toHaveAttribute('aria-checked', 'true');
        await screen.click();
        await expect(screen).toHaveAttribute('aria-checked', 'false');

        await page.keyboard.press('Escape');
        await expect(page.locator('#viewControls')).toBeHidden();
        await expect(page.locator('#viewSettingsBtn')).toBeFocused();
    });
});
