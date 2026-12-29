import { expect, test } from '@playwright/test';
import { ask, openMatch, QUESTIONS } from './support/online-tug-match.mjs';
import { startStand } from './support/online-stand/stand.mjs';
import { answer, answers, asked, pair, question } from './support/online-tug-players.mjs';

const watchAnswer = (page) => page.evaluate(() => {
    const text = document.querySelector('[data-question-text]').textContent;
    const bar = document.querySelector('[data-wait]');
    const width = () => (bar.checkVisibility() ? bar.firstElementChild.getBoundingClientRect().right - bar.getBoundingClientRect().left : -1);
    const buttons = [...document.querySelectorAll('[data-answer]')];
    const seen = { rightAt: 0, nextAt: 0, bar: [], same: true };

    window.watched = new Promise((resolve) => {
        const look = () => {
            const now = performance.now();
            const right = document.querySelector('[data-answer][data-mark="right"]');

            if (right?.checkVisibility() && ! seen.rightAt) {
                seen.rightAt = now;
            }

            if (seen.rightAt) {
                seen.bar.push([now, width()]);
            }

            if (seen.rightAt && document.querySelector('[data-question-text]').textContent !== text) {
                seen.nextAt = now;
                seen.same = buttons.every((button, index) => button === document.querySelectorAll('[data-answer]')[index]);
                resolve(seen);

                return;
            }

            requestAnimationFrame(look);
        };

        look();
    });
});

test.describe('two players', () => {
    let stand;

    test.describe.configure({ timeout: 90_000 });
    test.beforeAll(async () => {
        test.setTimeout(150_000);
        stand = await startStand();
    });
    test.beforeEach(() => stand.restartRoomServer());
    test.afterAll(() => stand?.stop());

    test('G-03, U-24: the right answer stands 900 ms and longer, and the bar ends with the next question', async ({ browser }) => {
        await pair(browser, stand, async ({ host, guest }) => {
            await asked(host);
            await watchAnswer(host);
            const before = await answer(host, false);
            const scores = await host.locator('[data-score]').allTextContents();
            const seen = await host.evaluate(() => window.watched);
            const shown = seen.nextAt - seen.rightAt;
            const widths = seen.bar.map(([, width]) => width).filter((width) => width >= 0);
            const last = seen.bar.filter(([at, width]) => width > 0 && at < seen.nextAt).at(-1);

            expect(shown).toBeGreaterThanOrEqual(900);
            expect(shown).toBeLessThan(1800);
            expect(widths[0]).toBeGreaterThan(200);
            expect(Math.max(...widths.slice(1).map((width, index) => width - widths[index]))).toBeLessThanOrEqual(1);
            expect(last[1]).toBeLessThan(widths[0] * 0.2);
            expect(seen.nextAt - last[0]).toBeLessThan(300);
            expect(seen.same).toBe(true);
            expect(scores).toEqual(['0', '0']);
            await expect(question(host)).not.toHaveText(before);
            await expect(guest.locator('[data-score]')).toHaveText(['0', '0']);
        });
    });

    test('U-24: a right answer adds one, moves the rope on both screens and goes on', async ({ browser }) => {
        await pair(browser, stand, async ({ host, guest }) => {
            const before = await answer(host, true);

            await expect(host.locator('[data-side="host"] [data-plus]')).toBeVisible();
            await Promise.all([host, guest].map(async (page) => {
                await expect(page.locator('[data-score]')).toHaveText(['1', '0']);
                await expect(page.locator('[data-view="match"] .og-arena')).toHaveAttribute('aria-label', "Ko'k jamoa 1 qadam oldinda");
            }));
            await expect(guest.locator('[data-side="host"] [data-plus]')).toBeHidden();
            await expect(host.locator('[data-side="host"] [data-plus]')).toBeHidden();
            await expect(question(host)).not.toHaveText(before);
        });
    });

    test('S-04: a double press sends one answer', async ({ browser }) => {
        await pair(browser, stand, async ({ host }) => {
            const sent = [];

            host.on('websocket', (socket) => socket.on('framesent', ({ payload }) => sent.push(String(payload))));
            await host.reload();
            const { right } = await asked(host);
            await host.waitForTimeout(300);
            await answers(host).nth(right).dblclick();
            await expect(host.locator('[data-score]')).toHaveText(['1', '0']);
            await host.waitForTimeout(500);
            expect(sent.filter((packet) => packet.includes('"game:answer"'))).toHaveLength(1);
        });
    });
});

test('a finger still on the last question chooses nothing in the next', async ({ page }) => {
    await openMatch(page);
    await ask(page, QUESTIONS.plain);
    const chosen = () => page.evaluate(() => window.game.pressed.filter(([name]) => name === 'answer').map(([, index]) => index));
    const second = page.locator('[data-answer="1"]');

    await second.click();
    expect(await chosen()).toEqual([]);
    await page.waitForTimeout(260);
    await second.click();
    expect(await chosen()).toEqual([1]);

    await second.hover();
    await page.mouse.down();
    await page.evaluate((next) => window.stage.ask(next), QUESTIONS.sum);
    await page.waitForTimeout(300);
    await page.mouse.up();
    expect(await chosen()).toEqual([1]);
    await second.click();
    expect(await chosen()).toEqual([1, 1]);
});

test('S-08: the same question after a pause is a fresh one: guard, marks, scroll and the spoken line', async ({ page }) => {
    await page.setViewportSize({ width: 320, height: 568 });
    await openMatch(page);
    const chosen = () => page.evaluate(() => window.game.pressed.filter(([name]) => name === 'answer').length);
    const spoken = () => page.evaluate(() => window.game.said.filter((line) => line.includes(window.game.state().question?.text ?? '-')).length);
    const scrolled = () => page.evaluate(() => Math.max(...[...document.querySelectorAll('[data-body], [data-side-box], [data-question-text], [data-answers]')].map((node) => node.scrollTop)));
    const scrollDown = async () => {
        await page.evaluate(() => document.querySelectorAll('[data-body], [data-side-box], [data-question-text], [data-answers]').forEach((node) => {
            node.scrollTop = 500;
        }));
        expect(await scrolled()).toBeGreaterThan(0);
    };

    await ask(page, QUESTIONS.longPicture);
    expect(await spoken()).toBe(1);
    await scrollDown();
    await ask(page, QUESTIONS.longPicture);
    expect(await scrolled()).toBe(0);
    expect(await spoken()).toBe(2);
    await page.evaluate(() => window.stage.choose(1));
    await scrollDown();
    await expect(page.locator('[data-answer][data-mark="chosen"]')).toHaveCount(1);

    const early = await page.evaluate((question) => {
        window.stage.pause();
        window.stage.countdown('resume', 0);
        window.stage.play();
        window.stage.ask(question);
        document.querySelector('[data-answer="1"]').click();

        return window.game.pressed.filter(([name]) => name === 'answer').length;
    }, QUESTIONS.longPicture);

    expect(early).toBe(0);
    await expect(page.locator('[data-answer]:not([data-mark=""])')).toHaveCount(0);
    expect(await scrolled()).toBe(0);
    expect(await spoken()).toBe(3);
    await expect.poll(async () => {
        await page.locator('[data-answer="1"]').evaluate((node) => node.click());

        return chosen();
    }).toBeGreaterThan(0);
});

test('U-25: signs of comparison stand in their order', async ({ page }) => {
    await openMatch(page);
    await ask(page, QUESTIONS.compare);
    await expect(answers(page)).toHaveCount(3);
    await expect(answers(page).locator('[data-answer-text]')).toHaveText(['<', '=', '>']);
    const lefts = await answers(page).evaluateAll((nodes) => nodes.map((node) => node.getBoundingClientRect().left));

    expect(lefts).toEqual([...lefts].sort((a, b) => a - b));
});

test('U-24: the bar runs as long as the wait the server gives, two seconds or five', async ({ page }) => {
    await openMatch(page);

    for (const wait of [2000, 5000]) {
        await ask(page, QUESTIONS.plain);
        const course = await page.evaluate(async (ms) => {
            const bar = document.querySelector('[data-wait]');
            const share = () => (bar.firstElementChild.getBoundingClientRect().right - bar.getBoundingClientRect().left) / bar.getBoundingClientRect().width;
            const seen = [];
            const from = performance.now();

            window.stage.choose(0);
            window.stage.answer(0, 1, ms);

            while (performance.now() - from < ms - 100) {
                await new Promise((resolve) => requestAnimationFrame(resolve));
                seen.push(Math.abs(share() - (1 - (performance.now() - from) / ms)));
            }

            return { shown: bar.checkVisibility(), off: Math.max(...seen), looks: seen.length };
        }, wait);

        expect(course.shown).toBe(true);
        expect(course.looks).toBeGreaterThan(10);
        expect(course.off, `${wait} ms`).toBeLessThan(0.1);
    }
});

test('no answer can be pressed while waiting, in a pause, at a countdown and at the end', async ({ page }) => {
    await openMatch(page);
    const states = {
        waiting: () => window.stage.answer(0, 1),
        pause: () => window.stage.pause(),
        countdown: () => window.stage.countdown('resume'),
        offline: () => window.stage.connection('reconnecting'),
        finished: () => window.stage.finished(),
        end: () => window.stage.end({ winner: 'host' }),
    };

    for (const [name, change] of Object.entries(states)) {
        await openMatch(page);
        await ask(page, QUESTIONS.plain);
        await page.waitForTimeout(300);
        await page.evaluate(change);
        const open = await page.locator('[data-answer]').evaluateAll((nodes) => nodes.filter((node) => node.checkVisibility() && node.getAttribute('aria-disabled') !== 'true' && ! node.closest('[inert]')).length);

        expect(open, name).toBe(0);
    }
});
