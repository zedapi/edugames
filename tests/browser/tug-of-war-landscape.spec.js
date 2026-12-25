import { expect, test } from '@playwright/test';
import { QUIZ, insideTheScreen, openPage, openRound } from './support/tug-round.mjs';

/**
 * A running round on a phone held sideways: every answer of both teams is on the screen,
 * can be pressed, and shows whole words. The cookie notice is the shipped one, open and
 * closed, because a first round is usually played with it open.
 */
const SIZES = [[568, 320], [640, 360], [667, 375], [740, 360], [812, 375], [844, 390], [915, 412], [932, 430]];

const measure = (page, selector) => page.evaluate((css) => {
    const nodes = [...document.querySelectorAll(`#gameBoard ${css}`)].filter((node) => node.offsetParent !== null);

    return nodes.map((node) => {
        const box = node.getBoundingClientRect();
        const hit = document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2);
        const label = node.querySelector('.quiz-btn-text');
        const text = label?.textContent.trim() ?? '';
        const range = document.createRange();
        const broken = [];
        const walker = label ? document.createTreeWalker(label, NodeFilter.SHOW_TEXT) : null;

        while (walker?.nextNode()) {
            for (const word of walker.currentNode.data.matchAll(/[^\s-]+/g)) {
                range.setStart(walker.currentNode, word.index);
                range.setEnd(walker.currentNode, word.index + word[0].length);

                if (new Set([...range.getClientRects()].map((rect) => Math.round(rect.top))).size > 1) {
                    broken.push(word[0]);
                }
            }
        }

        const inner = label?.getBoundingClientRect();

        return {
            text: text || node.textContent.trim(),
            reached: Boolean(hit) && node.contains(hit),
            height: Math.round(box.height * 10) / 10,
            width: Math.round(box.width * 10) / 10,
            font: label ? parseFloat(getComputedStyle(label).fontSize) : null,
            broken,
            cut: Boolean(label) && (inner.top < box.top - 0.5 || inner.bottom > box.bottom + 0.5 || label.scrollWidth > label.clientWidth + 1),
        };
    });
}, selector);

for (const [width, height] of SIZES) {
    test.describe(`${width}x${height}`, () => {
        test.use({ viewport: { width, height }, hasTouch: true, isMobile: true });

        for (const notice of [false, true]) {
            for (const locale of ['uz', 'ru', 'de']) {
                test(`every answer can be pressed and read in ${locale}, notice ${notice ? 'open' : 'closed'}`, async ({ page }) => {
                    await openRound(page, { locale, notice });
                    const answers = await measure(page, '.quiz-btn');

                    expect(answers).toHaveLength(8);
                    expect(answers.filter((answer) => ! answer.reached).map((answer) => answer.text)).toEqual([]);
                    expect(Math.min(...answers.map((answer) => answer.height))).toBeGreaterThanOrEqual(40);
                    expect(answers.flatMap((answer) => answer.broken)).toEqual([]);
                    expect(answers.filter((answer) => answer.cut).map((answer) => answer.text)).toEqual([]);
                    expect(Math.min(...answers.map((answer) => answer.font))).toBeGreaterThanOrEqual(12);
                    expect(new Set(answers.map((answer) => answer.font)).size).toBe(1);
                });
            }
        }
    });
}

const PICTURE = '/images/games/47988719-cbb8-56b1-83c8-d2563fad860d.webp';
const KINDS = [
    ['number keys', { mode: 'math', operation: '+' }, '.key-btn', 24],
    ['compare keys', { mode: 'math', operation: 'compare' }, '.compare-btn', 6],
    ['two answers', { question: ['Kuz faslida barglar to\'kiladimi?', ['Ha, albatta', 'Yo\'q, hech qachon']] }, '.quiz-btn', 4],
    ['three answers', { question: ['Kuz faslida barglar nima bo\'ladi?', ['Sarg\'ayadi', 'Ko\'karadi', 'O\'zgarmaydi']] }, '.quiz-btn', 6],
    ['a question with a picture', { image: PICTURE }, '.quiz-btn', 8],
];

for (const [width, height] of [[568, 320], [667, 375], [844, 390]]) {
    test.describe(`${width}x${height}`, () => {
        test.use({ viewport: { width, height }, hasTouch: true, isMobile: true });

        for (const notice of [false, true]) {
            for (const [name, options, selector, count] of KINDS) {
                test(`${name} can be pressed, notice ${notice ? 'open' : 'closed'}`, async ({ page }) => {
                    await openRound(page, { notice, ...options });
                    const targets = await measure(page, selector);

                    expect(targets).toHaveLength(count);
                    expect(targets.filter((target) => ! target.reached).map((target) => target.text)).toEqual([]);
                    expect(Math.min(...targets.map((target) => Math.min(target.width, target.height)))).toBeGreaterThanOrEqual(40);
                    expect(targets.filter((target) => target.cut).map((target) => target.text)).toEqual([]);

                    // One named limit: with a picture, the notice and 320px of height, a word of
                    // eighteen letters has no column wide enough at 12px.
                    const smallest = options.image && notice && height === 320;
                    expect([...new Set(targets.flatMap((target) => target.broken))]).toEqual(smallest ? ['Industrializatsiya'] : []);
                });
            }
        }

        test('the setup window keeps its buttons in view and clear of the round buttons', async ({ page }) => {
            await openPage(page, { mode: 'math', notice: true });

            for (let step = 0; step < 6; step += 1) {
                const buttons = await insideTheScreen(page, '#startScreen .setup-nav button, #homeBtn, #viewSettingsBtn, #langToggle');
                expect(buttons).toHaveLength(5);
                expect(buttons.filter((button) => ! button.whole || ! button.reached)).toEqual([]);

                if (! await page.locator('#setupNextBtn').isVisible()) {
                    break;
                }

                await page.locator('#setupNextBtn').tap();
                await page.waitForTimeout(120);
            }

            await expect(page.locator('#startGameBtn')).toBeVisible();
        });
    });
}

for (const [width, height] of [[568, 320], [844, 390]]) {
    test.describe(`the end of a round at ${width}x${height}`, () => {
        test.use({ viewport: { width, height }, hasTouch: true, isMobile: true });

        for (const notice of [false, true]) {
            test(`shows the winner and every action, notice ${notice ? 'open' : 'closed'}`, async ({ page }) => {
                await openRound(page, { notice });
                const right = page.locator('#leftQuizKeypad .quiz-btn', { hasText: QUIZ.uz[1][0] });
                const winner = page.locator('#winnerDisplay');

                await expect(async () => {
                    if (! await winner.isVisible()) {
                        await right.tap({ timeout: 500 });
                    }

                    await expect(winner).toBeVisible({ timeout: 300 });
                }).toPass({ timeout: 20_000 });
                await page.waitForTimeout(500);

                const parts = await insideTheScreen(page, '#winnerDisplay .winner-action-btn, #homeBtn, #viewSettingsBtn, #langToggle');
                expect(parts.length).toBeGreaterThanOrEqual(7);
                expect(parts.filter((part) => ! part.whole || ! part.reached)).toEqual([]);
                const texts = await insideTheScreen(page, '#winnerName, #winnerScoreLeft, #winnerScoreRight');
                expect(texts.filter((text) => ! text.whole)).toEqual([]);
            });
        }
    });
}

test.describe('turning the phone', () => {
    test.use({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });

    test('keeps the question, the answers, the score and the time', async ({ page }) => {
        await openRound(page);
        const read = () => page.evaluate(() => ({
            question: document.querySelector('#leftProblemText').textContent.trim(),
            answers: [...document.querySelectorAll('#leftQuizKeypad .quiz-btn-text')].map((node) => node.textContent.trim()),
            scores: ['leftScore', 'rightScore'].map((id) => document.getElementById(id).textContent.trim()),
            seconds: document.querySelector('.timer-display').textContent.match(/(\d+):(\d+)/).slice(1).reduce((sum, part) => sum * 60 + Number(part), 0),
        }));

        await page.locator('#leftQuizKeypad .quiz-btn', { hasText: QUIZ.uz[1][0] }).tap();
        await expect(page.locator('#leftScore')).not.toHaveText('0');
        await page.waitForTimeout(1_200);
        // A round opens full screen, and a full-screen window takes no new size in the test browser.
        await page.evaluate(() => document.fullscreenElement && document.exitFullscreen());
        const upright = await read();
        const uprightAnswers = await measure(page, '.quiz-btn');

        for (const [width, height] of [[844, 390], [390, 844], [844, 390]]) {
            await page.setViewportSize({ width, height });
            await page.waitForTimeout(500);
            const turned = await read();
            const answers = await measure(page, '.quiz-btn');

            expect({ ...turned, seconds: 0 }).toEqual({ ...upright, seconds: 0 });
            expect(turned.seconds).toBeLessThanOrEqual(upright.seconds);
            expect(turned.seconds).toBeGreaterThan(upright.seconds - 8);

            if (width < height) {
                expect(answers).toEqual(uprightAnswers);
            } else {
                expect(answers.filter((answer) => ! answer.reached || answer.cut || answer.broken.length > 0)).toEqual([]);
            }
        }
    });
});
