import { expect, test } from '@playwright/test';
import { QUIZ, openRound } from './support/tug-round.mjs';

/**
 * On a small upright phone every answer is whole inside its button, every button is inside its
 * panel, and a question or picture that does not fit can be reached.
 */
const PICTURE = `data:image/svg+xml,${encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="640" height="480"><rect width="640" height="480" fill="#fd6"/></svg>')}`;
const LONGEST = {
    question: ['Auf einer Karte im Maßstab 1 : 100 000 liegen zwei Orte 7 cm auseinander. Wie weit ist das in Wirklichkeit?', ['700 m', '7000 km', '70 km', '7 km']],
    answer: ['Fizik hodisa bu nima', ['Yangi modda hosil bo\'lishi', 'Yangi modda hosil bo\'lmasdan jism holati yoki harakatining o\'zgarishi', 'O\'simlik o\'sishi', 'Kimyoviy reaksiya']],
};
const LONG_ANSWERS = ['Die Erdachse steht dann senkrecht zur Richtung der Sonne', 'Die Erde ist dann am weitesten von der Sonne entfernt', 'Der Mond verdeckt dann einen Teil des Sonnenlichts', 'Die Erde dreht sich dann langsamer um ihre Achse'];
const TOO_LONG = `${QUIZ.uz[0]} `.repeat(4).trim();

const answers = (page) => page.locator('.quiz-btn').evaluateAll((buttons) => buttons.map((button) => {
    const label = button.querySelector('.quiz-btn-text');
    const box = button.getBoundingClientRect();
    const panel = button.closest('.calculator-panel').getBoundingClientRect();
    const range = document.createRange();
    range.selectNodeContents(label);
    const lines = [...range.getClientRects()];
    const hit = document.elementFromPoint(box.x + box.width / 2, box.bottom - 4);

    return {
        text: label.textContent,
        cut: lines.some((line) => line.top < box.top - 1 || line.bottom > box.bottom + 1 || line.left < box.left - 1 || line.right > box.right + 1),
        inside: box.bottom <= panel.bottom + 1,
        reached: button.contains(hit),
        size: Number.parseFloat(getComputedStyle(label).fontSize),
        tall: box.height >= 24,
    };
}));

const drag = async (page, card) => {
    const box = await card.boundingBox();
    const client = await page.context().newCDPSession(page);
    const touch = (type, ...touchPoints) => client.send('Input.dispatchTouchEvent', { type, touchPoints });
    const x = box.x + box.width / 2;
    const from = box.y + box.height * 0.8;
    await touch('touchStart', { x, y: from });

    for (let by = 12; by <= 180; by += 12) {
        await touch('touchMove', { x, y: from - by });
    }

    await touch('touchEnd');
};

const fade = (card) => card.evaluate((node) => getComputedStyle(node).maskImage);

const whole = ({ cut, inside, reached, tall }) => ! cut && inside && reached && tall;

for (const [width, height] of [[320, 568], [360, 640], [390, 844]]) {
    test.describe(`${width}x${height}`, () => {
        test.use({ viewport: { width, height }, hasTouch: true, isMobile: true });

        for (const [name, options] of [
            ['ordinary answers', {}],
            ['ordinary Russian answers', { locale: 'ru' }],
            ['the longest question shipped', { locale: 'de', question: LONGEST.question }],
            ['the longest answer shipped', { question: LONGEST.answer }],
            ['a picture', { image: PICTURE }],
        ]) {
            test(`${name} can be read and pressed`, async ({ page }) => {
                await openRound(page, options);
                await page.waitForTimeout(500);
                const found = await answers(page);
                expect(found).toHaveLength(8);
                expect(found.filter((answer) => ! whole(answer))).toEqual([]);
            });
        }

        test('an ordinary word is not broken to fit', async ({ page }) => {
            await openRound(page);
            await page.waitForTimeout(500);
            await expect(page.locator('.quiz-btn-text.is-force-wrap')).toHaveCount(0);
        });

        for (const [name, image] of [['alone', ''], ['with a picture', PICTURE]]) {
            test(`a question too long for its card, ${name}, starts at its first line and a finger brings its last`, async ({ page }) => {
                await openRound(page, { question: [TOO_LONG, QUIZ.uz[1]], image });
                await page.waitForTimeout(500);
                const card = page.locator('#leftProblem');
                const seen = () => card.evaluate((node) => {
                    const box = node.getBoundingClientRect();
                    const text = node.querySelector('span').getBoundingClientRect();
                    const picture = node.querySelector('img')?.getBoundingClientRect();

                    return { firstLine: text.top >= box.top, last: (picture ?? text).bottom <= box.bottom + 1, picture: picture?.height ?? null };
                });
                expect(await seen()).toMatchObject({ firstLine: true });

                await drag(page, card);
                await expect.poll(async () => (await seen()).last).toBe(true);

                if (image) {
                    expect((await seen()).picture).toBeGreaterThanOrEqual(36);
                }
            });
        }
    });
}

test.describe('390x844', () => {
    test.use({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });

    for (const [name, question] of [
        ['four long answers use', ['Warum sind Tag und Nacht gleich lang?', LONG_ANSWERS]],
        ['one long answer among short ones uses', ["Ekologiya nimani o'rganadi", ['Hujayrani', 'Irsiyatni', 'Tirik organizmlarning muhit bilan munosabatini', 'Organlarni']]],
    ]) {
        test(`${name} the room of the buttons`, async ({ page }) => {
            await openRound(page, { question });
            await page.waitForTimeout(500);
            const found = await answers(page);
            expect(found.filter((answer) => ! whole(answer))).toEqual([]);
            expect(Math.min(...found.map(({ size }) => size))).toBeGreaterThanOrEqual(14);
        });
    }

    test('a question that fits its card has no fade', async ({ page }) => {
        await openRound(page, { question: ["O'zbekiston poytaxti qaysi shahar?", ['Toshkent', 'Samarqand', 'Buxoro', 'Xiva']] });
        await page.waitForTimeout(500);
        expect(await fade(page.locator('#leftProblem'))).toBe('none');
    });
});

test.describe('360x640', () => {
    test.use({ viewport: { width: 360, height: 640 }, hasTouch: true, isMobile: true });

    test('the next long question starts at its first line after a finger scrolled the last one', async ({ page }) => {
        await openRound(page, { question: [TOO_LONG, QUIZ.uz[1]] });
        await page.waitForTimeout(500);
        const card = page.locator('#leftProblem');
        const top = () => card.evaluate((node) => node.scrollTop);
        await drag(page, card);
        await expect.poll(top).toBeGreaterThan(20);
        await page.locator('#leftQuizKeypad .quiz-btn', { hasText: QUIZ.uz[1][0] }).tap();
        await expect(page.locator('#leftScore')).toHaveText('1');
        await expect(page.locator('#leftQuizKeypad .quiz-btn.correct')).toHaveCount(0);
        await page.waitForTimeout(900);
        expect(await top()).toBe(0);
    });

    test('a card with more below fades at its lower edge until the last line is reached', async ({ page }) => {
        await openRound(page, { question: [TOO_LONG, QUIZ.uz[1]] });
        await page.waitForTimeout(500);
        const card = page.locator('#leftProblem');
        expect(await fade(card)).toContain('gradient');
        await drag(page, card);
        await expect.poll(() => fade(card)).toBe('none');
    });
});

const holdTheVerdict = (page) => page.evaluate(() => {
    const real = window.setTimeout;
    window.setTimeout = (run, wait, ...rest) => ([850, 1000].includes(wait) ? 0 : real(run, wait, ...rest));
});

const pickWrong = async (page, theme, question) => {
    await openRound(page, question ? { question } : {});
    await page.evaluate((dark) => document.documentElement.classList.toggle('dark', dark), theme === 'dark');
    await holdTheVerdict(page);
    const right = (question ?? QUIZ.uz)[1][0];
    await page.locator('#leftQuizKeypad .quiz-btn').filter({ hasNotText: right }).first().tap();
};

const verdicts = (page, keypad = '#leftQuizKeypad') => page.evaluate((root) => ['.correct', '.wrong', 'button:not(.correct, .wrong)']
    .map((selector) => getComputedStyle(document.querySelector(`${root} ${selector}`)))
    .map((style) => ({ mark: style.backgroundImage, colour: style.backgroundColor, opacity: style.opacity, text: style.color })), keypad);

const settled = (page, keypad = '#leftQuizKeypad') => page.evaluate((root) => Promise.all(document.querySelector(root)
    .getAnimations({ subtree: true }).map((animation) => animation.finished)), keypad);

const standApart = async (page, keypad) => {
    await expect.poll(async () => (await verdicts(page, keypad)).slice(0, 2).map(({ opacity }) => opacity)).toEqual(['1', '1']);
    await settled(page, keypad);
    const [correct, wrong, untouched] = await verdicts(page, keypad);

    expect([correct.mark, wrong.mark]).not.toContain('none');
    expect(correct.mark).not.toBe(wrong.mark);
    expect(new Set([correct.colour, wrong.colour, untouched.colour]).size).toBe(3);
    expect(Number(untouched.opacity)).toBeLessThan(1);

    return [correct, wrong];
};

const luminance = (parts) => parts.map((part) => part / 255)
    .map((part) => (part <= 0.04045 ? part / 12.92 : ((part + 0.055) / 1.055) ** 2.4))
    .reduce((sum, part, at) => sum + part * [0.2126, 0.7152, 0.0722][at], 0);

const contrast = (first, second) => {
    const [light, dark] = [luminance(first), luminance(second)].sort((a, b) => b - a);

    return (light + 0.05) / (dark + 0.05);
};

const disc = (mark) => {
    const [, hex] = decodeURIComponent(mark).match(/<circle[^>]*fill='#([0-9a-f]{6})'/);

    return [0, 2, 4].map((at) => Number.parseInt(hex.slice(at, at + 2), 16));
};

const inkUnderMark = async (button) => {
    const shot = async (mark, label) => {
        await button.evaluate((node, [keepMark, keepLabel]) => {
            node.style.backgroundImage = keepMark ? '' : 'none';
            node.querySelector('.quiz-btn-text').style.visibility = keepLabel ? '' : 'hidden';
        }, [mark, label]);

        return (await button.screenshot({ animations: 'disabled', scale: 'css' })).toString('base64');
    };
    const shots = [await shot(false, false), await shot(true, false), await shot(false, true)];

    return button.evaluate(async (node, sources) => {
        const [plain, mark, label] = await Promise.all(sources.map(async (source) => {
            const image = new Image();
            image.src = `data:image/png;base64,${source}`;
            await image.decode();
            const context = new OffscreenCanvas(image.width, image.height).getContext('2d');
            context.drawImage(image, 0, 0);

            return context.getImageData(0, 0, image.width, image.height).data;
        }));
        const differs = (data, at) => [0, 1, 2].some((part) => Math.abs(data[at + part] - plain[at + part]) > 24);
        let marked = 0;
        let covered = 0;

        for (let at = 0; at < plain.length; at += 4) {
            if (differs(mark, at)) {
                marked += 1;
                covered += differs(label, at) ? 1 : 0;
            }
        }

        return { marked, covered };
    }, shots);
};

for (const [width, height] of [[390, 844], [360, 640]]) {
    test.describe(`after a wrong pick at ${width}x${height}`, () => {
        test.use({ viewport: { width, height }, hasTouch: true, isMobile: true });

        for (const theme of ['light', 'dark']) {
            test(`the right and the wrong answer stand apart in the ${theme} theme`, async ({ page }) => {
                await pickWrong(page, theme, LONGEST.answer);

                for (const { mark, text } of await standApart(page, '#leftQuizKeypad')) {
                    expect(contrast(disc(mark), text.match(/\d+/g).slice(0, 3).map(Number))).toBeGreaterThan(4);
                }
            });

            test(`the right and the wrong sign stand apart in the ${theme} theme`, async ({ page }) => {
                await openRound(page, { mode: 'math', operation: 'compare' });
                await page.evaluate((dark) => document.documentElement.classList.toggle('dark', dark), theme === 'dark');
                await holdTheVerdict(page);
                const [first, second] = (await page.locator('#leftProblemText').textContent()).match(/\d+/g).map(Number);
                await page.locator(`#leftCompareKeypad [data-compare="${first > second ? '<' : '>'}"]`).tap();
                await standApart(page, '#leftCompareKeypad');
            });
        }

        test('a one-line answer does not run under its mark', async ({ page }) => {
            await pickWrong(page, 'light', [QUIZ.uz[0], ['Industrializatsiya', 'Elektrlashtirish', 'Mustamlakachilik', 'Konstitutsiyaviylik']]);
            await settled(page);
            const buttons = await page.locator('#leftQuizKeypad :is(.correct, .wrong)').all();
            expect(buttons).toHaveLength(2);

            for (const button of buttons) {
                const { marked, covered } = await inkUnderMark(button);

                expect(marked).toBeGreaterThan(60);
                expect(covered).toBeLessThanOrEqual(2);
            }
        });
    });
}
