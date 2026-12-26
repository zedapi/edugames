import { expect, test } from '@playwright/test';
import { openRound } from './support/tug-round.mjs';

/**
 * On an upright phone or tablet a question picture takes the width of its card, short answers stand
 * two by two under it, and nothing of this is left behind when the picture or the position goes.
 */
const svg = (width, height) => `<svg xmlns="http://www.w3.org/2000/svg" width="${width}" height="${height}"><rect width="${width}" height="${height}" fill="#fd6"/></svg>`;
const inline = (width, height) => `data:image/svg+xml,${encodeURIComponent(svg(width, height))}`;
const WIDE = inline(640, 400);
const TALL = inline(400, 800);
const LATE = 'https://tug-landscape-harness.test/late.svg';

const TRIP = ['Avtobusda 20 kishi bor edi. Bekatda 7 kishi tushdi, 4 kishi mindi. Endi necha kishi?', ['13', '23', '16', '17']];
const COUNT = ['Jami nechta olma bor?', ['8', '7', '9', '6']];
const PIZZA = ["Ikkita bir xil pitsadan qaysi biri ko'proq qoldi?", ["Ikkalasi ham to'liq", 'Ikkalasi teng', 'Chapdagisi', "O'ngdagisi"]];
const LONG = ['Warum sind Tag und Nacht gleich lang?', [
    'Die Erdachse steht dann senkrecht zur Richtung der Sonne 1234',
    'Die Erde ist dann am weitesten von der Sonne entfernt 123456',
    'Der Mond verdeckt dann einen Teil des Sonnenlichts 123456789',
    'Die Erde dreht sich dann langsamer um ihre Achse 12345678901',
]];
const THREE = ['Rasmdagi shakl qaysi?', ['Uchburchak', 'Kvadrat', 'Doira']];
const SHORT = ['Rasmda nima bor?', ['Olma', 'Nok', "Olxo'ri", 'Uzum']];

const hash = (text) => {
    let value = 5381;

    for (const char of String(text)) {
        value = (value << 5) + value + char.charCodeAt(0);
    }

    return (value >>> 0).toString(36);
};

const serve = (page, questions) => page.route('**/questions', (route) => route.fulfill({
    status: 200,
    contentType: 'application/json',
    body: JSON.stringify(questions.map(([[question, options], image]) => ({ question, options, h: hash(options[0]), ...(image ? { imageUrl: image } : {}) }))),
}));

const panels = (page) => page.locator('.calculator-panel').evaluateAll((all) => all.map((panel) => {
    const box = panel.querySelector('.problem-display');
    const image = box.querySelector('img');
    const keypad = panel.querySelector('.quiz-keypad');
    const buttons = [...keypad.querySelectorAll('.quiz-btn')];
    const ratio = image.naturalWidth / image.naturalHeight;

    return {
        picture: image.getAttribute('src') ? Math.floor(Math.min(image.clientHeight, image.clientWidth / ratio)) : 0,
        question: Number.parseFloat(getComputedStyle(box.querySelector('span')).fontSize),
        layout: keypad.dataset.layout,
        columns: new Set(buttons.map((button) => button.offsetLeft)).size,
        row: Math.min(...buttons.map((button) => button.offsetHeight)),
        fonts: [...new Set(buttons.map((button) => Number.parseFloat(getComputedStyle(button.querySelector('.quiz-btn-text')).fontSize)))],
        badges: buttons.filter((button) => getComputedStyle(button, '::before').display !== 'none').length,
        scrolls: box.scrollHeight > box.clientHeight + 1 || keypad.scrollHeight > keypad.clientHeight + 1,
        cut: buttons.filter((button) => {
            const range = document.createRange();
            range.selectNodeContents(button.querySelector('.quiz-btn-text'));
            const edge = button.getBoundingClientRect();

            return edge.bottom > panel.getBoundingClientRect().bottom + 1
                || [...range.getClientRects()].some((line) => line.top < edge.top - 1 || line.bottom > edge.bottom + 1 || line.left < edge.left - 1 || line.right > edge.right + 1);
        }).length,
        pageScrolls: document.documentElement.scrollHeight > window.innerHeight,
    };
}));

const state = (page) => page.locator('.calculator-panel').evaluateAll((all) => all.map((panel) => {
    const box = panel.querySelector('.problem-display');
    const keypad = panel.querySelector('.quiz-keypad');

    return {
        picture: box.dataset.picture ?? null,
        boxStyle: box.getAttribute('style') ?? '',
        box: [box.offsetWidth, box.offsetHeight],
        image: box.querySelector('img').offsetHeight,
        question: getComputedStyle(box.querySelector('span')).fontSize,
        layout: keypad.dataset.layout,
        badges: [...keypad.querySelectorAll('.quiz-btn')].filter((button) => getComputedStyle(button, '::before').display !== 'none').length,
        keypadStyle: keypad.getAttribute('style'),
        buttons: [...keypad.querySelectorAll('.quiz-btn')].map((button) => {
            const label = button.querySelector('.quiz-btn-text');

            return `${label.textContent} ${button.offsetWidth}x${button.offsetHeight} ${getComputedStyle(label).fontSize}`;
        }).sort(),
    };
}));

const play = async (page, questions) => {
    await serve(page, questions);
    await openRound(page);
    await page.waitForTimeout(900);
};

const bothPanels = async (page, expected) => {
    const found = await panels(page);
    expect(found).toHaveLength(2);

    for (const panel of found) {
        expect(panel).toMatchObject({ cut: 0, scrolls: false, pageScrolls: false, ...expected });
    }

    return found;
};

for (const [width, height, floor] of [[360, 640, 80], [390, 844, 90]]) {
    test.describe(`${width}x${height}`, () => {
        test.use({ viewport: { width, height }, hasTouch: true, isMobile: true });

        for (const [name, question] of [['an 84-character question', TRIP], ['a counting question', COUNT]]) {
            test(`${name} has a picture at least ${floor}px high over answers two by two`, async ({ page }) => {
                await play(page, [[question, WIDE]]);

                for (const panel of await bothPanels(page, { layout: 'pairs', columns: 2, badges: 0 })) {
                    expect(panel.picture).toBeGreaterThanOrEqual(floor);
                    expect(panel.row).toBeGreaterThanOrEqual(44);
                    expect(panel.fonts).toHaveLength(1);
                    expect(panel.fonts[0]).toBeGreaterThanOrEqual(16);
                }
            });
        }

        test('answers that need a whole line each stand in one column, or two by two with the same floor', async ({ page }) => {
            await play(page, [[PIZZA, WIDE]]);

            for (const panel of await bothPanels(page, {})) {
                expect(panel.picture).toBeGreaterThanOrEqual(panel.layout === 'pairs' ? floor : 64);
                expect(panel.fonts[0]).toBeGreaterThanOrEqual(14);
            }
        });

        test('four long answers stand in one column under a picture at least 64px high', async ({ page }) => {
            await play(page, [[LONG, WIDE]]);

            for (const panel of await bothPanels(page, { layout: 'stack', columns: 1 })) {
                expect(panel.picture).toBeGreaterThanOrEqual(64);
                expect(panel.row).toBeGreaterThanOrEqual(36);
            }
        });

        for (const [name, options] of [['two', ['Ha', "Yo'q"]], ['three', ['Uchburchak', 'Kvadrat', 'Doira']]]) {
            test(`${name} answers stand in one column`, async ({ page }) => {
                await play(page, [[['Rasmdagi shakl qaysi?', options], WIDE]]);

                for (const panel of await bothPanels(page, { layout: 'stack', columns: 1, badges: 0 })) {
                    expect(panel.picture).toBeGreaterThanOrEqual(floor);
                    expect(panel.row).toBeGreaterThanOrEqual(44);
                }
            });
        }

        test('a portrait picture is higher than a wide one', async ({ page }) => {
            await play(page, [[SHORT, TALL]]);
            const [tall] = await bothPanels(page, { layout: 'pairs' });
            const edge = await page.locator('#leftProblemImage').evaluate((image) => image.clientWidth / 1.6);

            expect(tall.picture).toBeGreaterThan(edge * 1.2);
        });
    });
}

test.describe('412x915', () => {
    test.use({ viewport: { width: 412, height: 915 }, hasTouch: true, isMobile: true });

    test('a phrase that fits two by two only below 16px stands in one column, larger', async ({ page }) => {
        await play(page, [[PIZZA, WIDE]]);

        for (const panel of await bothPanels(page, { layout: 'stack', columns: 1, badges: 0 })) {
            expect(panel.picture).toBeGreaterThanOrEqual(99);
            expect(panel.fonts[0]).toBeGreaterThanOrEqual(20);
        }
    });
});

test.describe('768x1024', () => {
    test.use({ viewport: { width: 768, height: 1024 }, hasTouch: true, isMobile: true });

    for (const [name, question] of [['an 84-character question', TRIP], ['a counting question', COUNT], ['a phrase', PIZZA]]) {
        test(`${name} has a picture at least 150px high over answers two by two`, async ({ page }) => {
            await play(page, [[question, WIDE]]);

            for (const panel of await bothPanels(page, { layout: 'pairs', columns: 2, badges: 0 })) {
                expect(panel.picture).toBeGreaterThanOrEqual(150);
                expect(panel.row).toBeGreaterThanOrEqual(56);
                expect(panel.fonts[0]).toBeGreaterThanOrEqual(16);
            }
        });
    }

    test('four long answers stand in one column under a picture at least 110px high', async ({ page }) => {
        await play(page, [[LONG, WIDE]]);

        for (const panel of await bothPanels(page, { layout: 'stack', columns: 1, badges: 0 })) {
            expect(panel.question).toBeGreaterThanOrEqual(16);
            expect(panel.picture).toBeGreaterThanOrEqual(110);
            expect(panel.row).toBeGreaterThanOrEqual(56);
            expect(panel.fonts[0]).toBeGreaterThanOrEqual(18);
        }
    });

    test('a short question keeps its size when the picture is only a little short of its width', async ({ page }) => {
        await play(page, [[THREE, WIDE]]);

        for (const panel of await bothPanels(page, { layout: 'stack', columns: 1, badges: 0 })) {
            expect(panel.question).toBeGreaterThanOrEqual(18);
            expect(panel.picture).toBeGreaterThanOrEqual(160);
        }
    });

    test('a portrait picture leaves the rows their height', async ({ page }) => {
        await play(page, [[SHORT, TALL]]);

        for (const panel of await bothPanels(page, { layout: 'pairs' })) {
            expect(panel.picture).toBeGreaterThanOrEqual(150);
            expect(panel.row).toBeGreaterThanOrEqual(56);
        }
    });

    test('a tablet turned sideways and back is drawn as in a fresh round', async ({ page }) => {
        await play(page, [[TRIP, WIDE]]);
        await page.evaluate(() => document.fullscreenElement && document.exitFullscreen());
        await page.waitForTimeout(900);
        const expected = await state(page);
        expect(expected.map(({ layout }) => layout)).toEqual(['pairs', 'pairs']);

        await page.setViewportSize({ width: 1024, height: 768 });
        await page.waitForTimeout(900);

        for (const panel of await state(page)) {
            expect(panel).toMatchObject({ picture: null, boxStyle: expect.not.stringContaining('--picture-height') });
            expect(panel.layout).not.toBe('pairs');
            expect(panel.keypadStyle ?? '').not.toContain('--quiz-row-min');
        }

        await page.setViewportSize({ width: 768, height: 1024 });
        await page.waitForTimeout(900);

        expect(await state(page)).toEqual(expected);
    });
});

test.describe('390x844, a picture that changes', () => {
    test.use({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });

    test('a picture that arrives late ends where one that arrives at once does', async ({ page, browser }) => {
        const delayed = async (target, delay) => {
            await target.route('**/late.svg', async (route) => {
                await new Promise((resolve) => setTimeout(resolve, delay));
                await route.fulfill({ status: 200, contentType: 'image/svg+xml', body: svg(400, 800) });
            });
            await play(target, [[SHORT, LATE]]);
            await expect.poll(() => target.locator('.problem-image').evaluateAll((images) => images.every((image) => image.complete && image.naturalWidth > 0)), { timeout: 10_000 }).toBe(true);
            await target.waitForTimeout(300);

            return (await state(target)).map(({ buttons, ...rest }) => ({ ...rest, buttons: buttons.length }));
        };
        const context = await browser.newContext({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });
        const atOnce = await delayed(await context.newPage(), 0);
        await context.close();

        expect(await delayed(page, 3000)).toEqual(atOnce);
    });

    test('a question without a picture after one with a picture is drawn as in a fresh round', async ({ page, browser }) => {
        const plain = ["O'zbekiston poytaxti qaysi shahar?", ['Toshkent', 'Samarqand', 'Buxoro', 'Xiva']];
        const context = await browser.newContext({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });
        const fresh = await context.newPage();
        await play(fresh, [[plain, '']]);
        const [expected] = await state(fresh);
        await context.close();

        await play(page, [[SHORT, WIDE], [plain, '']]);
        const box = page.locator('#leftProblem');

        for (let turn = 0; turn < 4 && await box.getAttribute('data-has-image') !== 'true'; turn += 1) {
            await page.locator('#leftQuizKeypad .quiz-btn', { hasText: plain[1][0] }).tap();
            await page.waitForTimeout(1600);
        }

        await expect(box).toHaveAttribute('data-picture', '');
        await page.locator('#leftQuizKeypad .quiz-btn', { hasText: SHORT[1][0] }).tap();
        await expect(box).toHaveAttribute('data-has-image', 'false');
        await page.waitForTimeout(900);

        expect((await state(page))[0]).toEqual(expected);
    });

    test('a phone turned sideways and back is drawn as in a fresh round', async ({ page }) => {
        await play(page, [[TRIP, WIDE]]);
        await page.evaluate(() => document.fullscreenElement && document.exitFullscreen());
        await page.waitForTimeout(900);
        const expected = await state(page);
        expect(expected.map(({ layout }) => layout)).toEqual(['pairs', 'pairs']);

        await page.setViewportSize({ width: 844, height: 390 });
        await page.waitForTimeout(900);

        for (const panel of await state(page)) {
            expect(panel).toMatchObject({ picture: null, boxStyle: expect.not.stringContaining('--picture-height') });
            expect(panel.layout).not.toBe('pairs');
            expect(panel.keypadStyle ?? '').not.toContain('--quiz-row-min');
        }

        await page.setViewportSize({ width: 390, height: 844 });
        await page.waitForTimeout(900);

        expect(await state(page)).toEqual(expected);
    });
});
