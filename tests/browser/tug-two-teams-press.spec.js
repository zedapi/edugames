import { expect, test } from '@playwright/test';
import { openRound } from './support/tug-round.mjs';

/**
 * Two teams play on one screen: every press counts whatever the other team's fingers do,
 * and no pair of fingers on the answers zooms, scrolls or selects.
 */
const KEYS = { math: '.key-btn', quiz: '.quiz-btn' };

const noFullScreen = (page) => page.addInitScript(() => {
    Element.prototype.requestFullscreen = () => Promise.reject(new TypeError('refused'));
});

const fingers = async (page) => {
    const client = await page.context().newCDPSession(page);

    return async (type, ...points) => {
        await client.send('Input.dispatchTouchEvent', { type, touchPoints: points });
        await page.waitForTimeout(30);
    };
};

const finger = (page, id, selector) => page.locator(selector).evaluate((node, touch) => {
    const box = node.getBoundingClientRect();

    return { id: touch, x: box.x + box.width / 2, y: box.y + box.height / 2 };
}, id);

const key = (side, value) => `#${side}MathKeypad [data-value="${value}"]`;
const typed = (page) => page.locator('.math-answer-display').allTextContents();
const answered = (page) => page.locator('.problem-display').evaluateAll((boxes) => boxes.map((box) => box.matches('.correct, .wrong')));
const still = (page) => page.evaluate(() => ({
    zoom: visualViewport.scale,
    scroll: [scrollX, scrollY, visualViewport.offsetLeft, visualViewport.offsetTop],
    selected: String(getSelection()),
}));
const UNTOUCHED = { zoom: 1, scroll: [0, 0, 0, 0], selected: '' };

for (const [width, height] of [[390, 844], [844, 390], [1280, 800]]) {
    test.describe(`${width}x${height}`, () => {
        test.use({ viewport: { width, height }, hasTouch: true, isMobile: true });

        test('two keys down together count for both teams in both orders of release', async ({ page }) => {
            await openRound(page, { mode: 'math', operation: '+' });
            const touch = await fingers(page);
            const left = await finger(page, 1, key('left', 3));
            const right = await finger(page, 2, key('right', 7));

            await touch('touchStart', left, right);
            await touch('touchEnd', left);
            await touch('touchEnd', right);
            expect(await typed(page)).toEqual(['3', '7']);

            await touch('touchStart', left, right);
            await touch('touchEnd', right);
            await touch('touchEnd', left);
            expect(await typed(page)).toEqual(['33', '77']);
            expect(await still(page)).toEqual(UNTOUCHED);
        });

        test('a finger that stays down on one side stops no press of the other', async ({ page }) => {
            await openRound(page, { mode: 'math', operation: '+' });
            const touch = await fingers(page);
            const held = await finger(page, 1, key('left', 5));

            await touch('touchStart', held);
            await page.waitForTimeout(900);

            for (const value of [1, 2, 4]) {
                const other = await finger(page, 2, key('right', value));
                await touch('touchStart', held, other);
                await touch('touchEnd', other);
            }

            await touch('touchEnd', held);
            expect(await typed(page)).toEqual(['5', '124']);
            expect(await still(page)).toEqual(UNTOUCHED);
        });

        test('two answers down together are both taken', async ({ page }) => {
            await openRound(page);
            const touch = await fingers(page);
            const left = await finger(page, 1, '#leftQuizKeypad .quiz-btn:nth-child(2)');
            const right = await finger(page, 2, '#rightQuizKeypad .quiz-btn:nth-child(3)');

            await touch('touchStart', left, right);
            await touch('touchEnd', right);
            await touch('touchEnd', left);
            expect(await answered(page)).toEqual([true, true]);
            expect(await still(page)).toEqual(UNTOUCHED);
        });
    });
}

test.describe('on a phone', () => {
    test.use({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });

    test('two fingers lifted in one touch event count for both teams', async ({ page }) => {
        await openRound(page, { mode: 'math', operation: '+' });
        // The browser lists every lifted finger in the event of each key; CDP lifts them one by one.
        await page.evaluate((selectors) => {
            const nodes = selectors.map((selector) => document.querySelector(selector));
            const touches = nodes.map((target, identifier) => {
                const box = target.getBoundingClientRect();

                return new Touch({ identifier, target, clientX: box.x + box.width / 2, clientY: box.y + box.height / 2 });
            });

            for (const [type, down] of [['touchstart', touches], ['touchend', []]]) {
                nodes.forEach((node) => node.dispatchEvent(new TouchEvent(type, { bubbles: true, cancelable: true, touches: down, changedTouches: touches })));
            }
        }, [key('left', 3), key('right', 7)]);

        expect(await typed(page)).toEqual(['3', '7']);
    });

    const answer = (side, mode) => `#${side}Problem ~ div:not([hidden]) ${KEYS[mode]}:nth-child(2)`;

    for (const [where, mode, ...held] of [
        ['the math answers', 'math', answer('left', 'math'), answer('right', 'math')],
        ['the quiz answers', 'quiz', answer('left', 'quiz'), answer('right', 'quiz')],
        ['the question cards', 'quiz', '#leftProblem', '#rightProblem'],
        ['a question card and an answer', 'quiz', '#leftProblem', answer('right', 'quiz')],
    ]) {
        test(`fingers that slide apart on ${where} do not zoom a page that has no full screen`, async ({ page }) => {
            await noFullScreen(page);
            await openRound(page, { mode, operation: mode === 'math' ? '+' : '' });
            const touch = await fingers(page);
            const left = await finger(page, 1, held[0]);
            const right = await finger(page, 2, held[1]);
            const apart = (by) => [{ ...left, x: left.x - by }, { ...right, x: right.x + by }];

            await touch('touchStart', left, right);

            for (const by of [10, 20, 30, 40, 50]) {
                await touch('touchMove', ...apart(by));
            }

            for (const point of apart(50)) {
                await touch('touchEnd', point);
            }

            await page.waitForTimeout(200);
            expect(await still(page)).toEqual(UNTOUCHED);
        });
    }
});
