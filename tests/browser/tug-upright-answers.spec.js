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
