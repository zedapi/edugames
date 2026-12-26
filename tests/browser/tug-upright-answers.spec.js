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
        tall: box.height >= 24,
    };
}));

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

                const box = await card.boundingBox();
                const client = await page.context().newCDPSession(page);
                const drag = (type, ...touchPoints) => client.send('Input.dispatchTouchEvent', { type, touchPoints });
                const x = box.x + box.width / 2;
                const from = box.y + box.height * 0.8;
                await drag('touchStart', { x, y: from });

                for (let by = 12; by <= 180; by += 12) {
                    await drag('touchMove', { x, y: from - by });
                }

                await drag('touchEnd');
                await expect.poll(async () => (await seen()).last).toBe(true);

                if (image) {
                    expect((await seen()).picture).toBeGreaterThanOrEqual(36);
                }
            });
        }
    });
}
