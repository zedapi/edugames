import { expect, test } from '@playwright/test';
import { QUIZ, insideTheScreen, openPage, openRound } from './support/tug-round.mjs';

/**
 * A running round on a phone held sideways: every answer of both teams is on the screen,
 * can be pressed, and shows whole words. The cookie notice is the shipped one, answered and
 * not: a visitor who has not answered plays the round without it on the screen.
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

const rect = (page, selector) => page.locator(selector).evaluate((node) => {
    const { left, top, right, bottom } = node.getBoundingClientRect();

    return { left, top, right, bottom };
});

for (const [width, height, least, most] of [[568, 320, 0.23, 136], [640, 360, 0.27, 0], [740, 360, 0.32, 0], [844, 390, 0.35, 0], [877, 411, 0.35, 0], [932, 430, 0.35, 0]]) {
    test.describe(`the picture at ${width}x${height}`, () => {
        test.use({ viewport: { width, height }, hasTouch: true, isMobile: true });

        test('has its share of the board', async ({ page }) => {
            await openRound(page);
            const arena = await rect(page, '.arena-container');
            const [left, right] = [await rect(page, '#gameBoard .calculator-panel >> nth=0'), await rect(page, '#gameBoard .calculator-panel >> nth=1')];

            expect((arena.right - arena.left) / width).toBeGreaterThanOrEqual(least);
            expect(arena.right - arena.left).toBeLessThanOrEqual(most || width);
            expect(arena.left - left.right).toBeCloseTo(8, 0);
            expect(right.left - arena.right).toBeCloseTo(8, 0);
        });
    });
}

const childrenAndCard = (page) => page.evaluate(async () => {
    const still = new Image();
    still.src = document.getElementById('ropeVideo').poster;
    await still.decode();
    const canvas = Object.assign(document.createElement('canvas'), { width: still.naturalWidth, height: still.naturalHeight });
    const context = canvas.getContext('2d');
    context.drawImage(still, 0, 0);
    const { data } = context.getImageData(0, 0, canvas.width, canvas.height);
    const coloured = new Array(canvas.width).fill(0);

    for (let at = 0; at < data.length; at += 4) {
        const pixel = [data[at], data[at + 1], data[at + 2]];
        coloured[(at / 4) % canvas.width] += Math.max(...pixel) - Math.min(...pixel) > 90 ? 1 : 0;
    }

    const film = document.getElementById('ropeContainer').getBoundingClientRect();
    const card = document.querySelector('.arena').getBoundingClientRect();
    const scale = Math.min(film.width / canvas.width, film.height / canvas.height);
    const start = (film.left + film.right - canvas.width * scale) / 2;

    return {
        left: start + coloured.findIndex((count) => count > 3) * scale - card.left,
        right: card.right - start - (coloured.findLastIndex((count) => count > 3) + 1) * scale,
        moved: (film.left + film.right - card.left - card.right) / 2,
        frame: Math.min(film.left - card.left, card.right - film.right),
    };
});

for (const [width, height] of [[568, 320], [877, 411]]) {
    test.describe(`five to nothing at ${width}x${height}`, () => {
        test.use({ viewport: { width, height }, hasTouch: true, isMobile: true });

        for (const [side, towards] of [['left', -1], ['right', 1]]) {
            test(`keeps the children whole when the ${side} team pulls`, async ({ page }) => {
                await openRound(page);
                const score = page.locator(`#${side}Score`);
                const answer = page.locator(`#${side}QuizKeypad .quiz-btn`, { hasText: QUIZ.uz[1][0] });

                for (let given = 1; given <= 5; given += 1) {
                    await expect(async () => {
                        await answer.tap({ timeout: 300 }).catch(() => {});
                        await expect(score).toHaveText(String(given), { timeout: 100 });
                    }).toPass({ timeout: 10_000 });
                }

                await page.waitForTimeout(500);
                const children = await childrenAndCard(page);
                expect(children.moved * towards).toBeGreaterThan(15);
                expect(Math.min(children.left, children.right)).toBeGreaterThanOrEqual(0);
                expect(children.frame).toBeGreaterThanOrEqual(-0.5);
            });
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
    ['a German question with a picture', { image: PICTURE, locale: 'de' }, '.quiz-btn', 8],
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
                    expect([...new Set(targets.flatMap((target) => target.broken))]).toEqual([]);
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

test.describe('what the smallest sideways phones still show', () => {
    test.use({ viewport: { width: 640, height: 360 }, hasTouch: true, isMobile: true });

    test('a formula drawn late is measured again and stays whole', async ({ page }) => {
        await openRound(page, { question: ['Qaysi ifoda to\'liq kvadrat?', ['`x^2+2x+1`', '`x^2+2x+2`', '`x^2+3x+1`', '`x^2+4x+1`']], formulaDelay: 6_500 });
        await expect(page.locator('#leftQuizKeypad .MathJax_CHTML, #leftQuizKeypad .mjx-chtml').first()).toBeVisible({ timeout: 10_000 });
        await page.waitForTimeout(500);

        const over = await page.evaluate(() => [...document.querySelectorAll('.quiz-btn')].flatMap((button) => {
            const box = button.getBoundingClientRect();
            const drawn = button.querySelector('.quiz-formula-inline, .quiz-formula-block').getBoundingClientRect();

            return drawn.width > 0 && drawn.left >= box.left && drawn.right <= box.right && button.scrollWidth <= button.clientWidth + 1 ? [] : [button.textContent];
        }));
        expect(over).toEqual([]);
    });

    test('a formula drawn late leaves the answers of an upright phone as they were', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await openRound(page, { question: ['Qaysi ifoda to\'liq kvadrat?', ['`x^2+2x+1`', '`x^2+2x+2`', '`x^2+3x+1`', '`x^2+4x+1`']], formulaDelay: 6_500 });
        const sizes = () => page.locator('#leftQuizKeypad .quiz-btn').evaluateAll((buttons) => buttons.map((button) => getComputedStyle(button.querySelector('.quiz-formula-inline, .quiz-formula-block').parentElement).fontSize));
        const before = await sizes();
        await expect(page.locator('#leftQuizKeypad .MathJax_CHTML, #leftQuizKeypad .mjx-chtml')).toHaveCount(0);
        await expect(page.locator('#leftQuizKeypad .MathJax_CHTML, #leftQuizKeypad .mjx-chtml').first()).toBeVisible({ timeout: 10_000 });
        await page.waitForTimeout(500);

        expect(before).toHaveLength(4);
        expect(await sizes()).toEqual(before);
    });

    for (const [width, height, locale] of [[520, 340, 'uz'], [640, 304, 'uz'], [740, 304, 'uz'], [740, 304, 'de'], [667, 320, 'ru']]) {
        test(`a question with a picture keeps whole words at ${width}x${height} in ${locale}`, async ({ page }) => {
            await page.setViewportSize({ width, height });
            await openRound(page, { image: PICTURE, locale });
            expect([...new Set((await measure(page, '.quiz-btn')).flatMap((answer) => answer.broken))]).toEqual([]);
        });
    }

    test('one overlong word does not break the shorter ones', async ({ page }) => {
        await openRound(page, { locale: 'ru', question: [QUIZ.ru[0], ['Дистиллированная', 'Электроотрицательность', 'Кислород', 'Водород']] });
        expect((await measure(page, '.quiz-btn')).flatMap((answer) => answer.broken)).toEqual([]);
    });

    test('a sum stays on one line', async ({ page }) => {
        await page.setViewportSize({ width: 568, height: 320 });
        await openRound(page, { mode: 'math', operation: '+', notice: true });
        const lines = await page.evaluate(() => {
            const node = document.querySelector('#leftProblemText');
            node.textContent = '663 × 9 = ?';
            const range = document.createRange();
            range.selectNodeContents(node);

            return new Set([...range.getClientRects()].map((rect) => Math.round(rect.top))).size;
        });
        expect(lines).toBe(1);
    });

    test('an upright phone with its keyboard open is not taken for a sideways one', async ({ page }) => {
        await page.setViewportSize({ width: 360, height: 250 });
        await openPage(page, { notice: true });
        await expect(page.locator('#startScreen .setup-header').first()).toHaveCSS('display', /flex|block|grid/);
        expect((await page.locator('.edugames-cookie-consent__card').boundingBox()).height).toBeGreaterThan(60);
    });

    for (const [width, height, above] of [[640, 360, 160], [844, 390, 170], [932, 430, 190]]) {
        test(`the team name being typed is seen above the keyboard at ${width}x${height}`, async ({ page }) => {
            await page.setViewportSize({ width, height });
            await openPage(page, { mode: 'math' });
            const field = page.locator('#startScreen .team-box input:visible').first();

            for (let step = 0; step < 6 && ! await field.isVisible(); step += 1) {
                await page.locator('#setupNextBtn').tap();
                await page.waitForTimeout(120);
            }

            await field.tap();
            await page.setViewportSize({ width, height: above });
            await page.keyboard.type('a');
            await page.waitForTimeout(200);

            const { input, bar } = await page.evaluate(() => ({
                input: document.activeElement.getBoundingClientRect().toJSON(),
                bar: document.querySelector('#startScreen .setup-nav').getBoundingClientRect().toJSON(),
            }));
            expect(input.top).toBeGreaterThanOrEqual(0);
            expect(input.bottom).toBeLessThanOrEqual(bar.top + 1);
        });
    }
});

test.describe('the strip above the keyboard of a phone held sideways', () => {
    test.use({ hasTouch: true, isMobile: true });

    for (const [width, height, above] of [[480, 320, 112], [568, 320, 112], [877, 411, 112], [740, 360, 150], [932, 430, 240]]) {
        for (const notice of [false, true]) {
            test(`holds the whole field at ${width}x${above}, notice ${notice ? 'open' : 'closed'}`, async ({ page }) => {
                await page.setViewportSize({ width, height });
                await openPage(page, { notice });
                await page.locator('#setupNextBtn').tap();

                for (const field of ['#teamLeftName', '#teamRightName']) {
                    await page.setViewportSize({ width, height });
                    await page.locator(field).tap();
                    await page.setViewportSize({ width, height: above });
                    await page.keyboard.type('a');
                    await page.waitForTimeout(300);

                    const seen = await page.locator(field).evaluate((node) => {
                        const { left, right, top, bottom } = node.getBoundingClientRect();
                        const shown = node.closest('.start-modal').getBoundingClientRect();

                        return {
                            whole: top >= shown.top && bottom <= shown.bottom,
                            uncovered: [top + 1, (top + bottom) / 2, bottom - 1].map((y) => document.elementFromPoint((left + right) / 2, y) === node),
                        };
                    });
                    expect(seen, field).toEqual({ whole: true, uncovered: [true, true, true] });
                }

                for (const extra of ['.view-controls', '#startScreen .setup-stepper', '#startScreen .setup-step.active .vs-divider', '#startScreen .setup-step.active .team-box__top >> nth=0']) {
                    await expect(page.locator(extra), extra).toBeHidden();
                }

                await expect(page.locator('#startScreen .setup-nav')).toHaveCSS('position', 'static');
            });
        }
    }
});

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

test.describe('the colours of the question', () => {
    test.use({ hasTouch: true });

    for (const [width, height] of [[844, 390], [390, 844], [768, 1024], [1366, 768], [1920, 1080]]) {
        test(`the question can be read against its panel at ${width}x${height}`, async ({ page }) => {
            await page.setViewportSize({ width, height });
            await openRound(page);
            const ratios = await page.evaluate(() => {
                const light = (rgb) => rgb.map((part) => part / 255).map((part) => (part <= 0.03928 ? part / 12.92 : ((part + 0.055) / 1.055) ** 2.4))
                    .reduce((sum, part, index) => sum + part * [0.2126, 0.7152, 0.0722][index], 0);
                const parse = (color) => color.match(/[\d.]+/g).slice(0, 3).map(Number);

                return [...document.querySelectorAll('.problem-display')].map((node) => {
                    const [front, back] = [getComputedStyle(node).color, getComputedStyle(node).backgroundColor].map((color) => light(parse(color)) + 0.05);

                    return Math.max(front, back) / Math.min(front, back);
                });
            });
            expect(ratios).toHaveLength(2);
            expect(Math.min(...ratios)).toBeGreaterThanOrEqual(4.5);
        });
    }
});
