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
const FLAT = inline(900, 300);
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
const FLAGS = ["QAYSI DAVLAT BAYROG'I", ['MONACO', "QOZOG'ISTON", 'BELGIYA', 'SLOVENIYA']];
const THREE = ['Rasmdagi shakl qaysi?', ['Uchburchak', 'Kvadrat', 'Doira']];
const SHORT = ['Rasmda nima bor?', ['Olma', 'Nok', "Olxo'ri", 'Uzum']];
const MID = ['Rasmda qaysi tarixiy obida tasvirlangan?', ['Samarqanddagi Registon maydoni', 'Buxorodagi Minorai Kalon', 'Xivadagi Ichan Qala majmuasi', 'Toshkentdagi Hazrati Imom']];
const LONG_QUESTION = ["Rasmdagi jadvalga qarab ayting: yil davomida eng ko'p yog'ingarchilik qaysi oyda kuzatilgan va bu ko'rsatkich o'tgan yilning shu oyiga nisbatan qanday o'zgargan, sababini ham tanlang?", ['Aprel, ikki barobar oshgan', 'Mart, kamaygan', 'May, oshgan', "Iyun, o'zgarmagan"]];
const SEED = 7;
const FORMULAS = ['Rasmdagi yuza qaysi: `sum_(i=1)^n i=(n(n+1))/2`', ['`sum_(i=1)^n i=(n(n+1))/2`', '`int_0^1 x^2 dx=1/3`', '`x_1+x_2=-b/a`', '`sqrt(b^2-4ac)`']];
const FORMULA_ANSWERS = ['Rasmdagi shaklning yuzasi qaysi formula bilan topiladi?', FORMULAS[1]];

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

const seeded = (page, seed) => page.addInitScript((start) => {
    let value = start;
    Math.random = () => (value = (value * 16807) % 2147483647) / 2147483647;
}, seed);

const bothPanels = async (page, expected) => {
    const found = await panels(page);
    expect(found).toHaveLength(2);

    for (const panel of found) {
        expect(panel).toMatchObject({ cut: 0, scrolls: false, pageScrolls: false, ...expected });
    }

    return found;
};

for (const [width, height, floor, columnFloor] of [[360, 640, 80, 46], [390, 844, 90, 64]]) {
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
                expect(panel.picture).toBeGreaterThanOrEqual(panel.layout === 'pairs' ? floor : columnFloor);
                expect(panel.question).toBeGreaterThanOrEqual(13);
                expect(panel.fonts[0]).toBeGreaterThanOrEqual(14);
            }
        });

        test(`four long answers stand in one column under a picture at least ${columnFloor}px high`, async ({ page }) => {
            await play(page, [[LONG, WIDE]]);

            for (const panel of await bothPanels(page, { layout: 'stack', columns: 1 })) {
                expect(panel.picture).toBeGreaterThanOrEqual(columnFloor);
                expect(panel.question).toBeGreaterThanOrEqual(13);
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

for (const [width, height, floor] of [[360, 600, 50], [360, 640, 46], [360, 700, 60], [375, 667, 46], [390, 664, 46]]) {
    test.describe(`${width}x${height}, four answers one under another`, () => {
        test.use({ viewport: { width, height }, hasTouch: true, isMobile: true });

        test(`the question stays readable beside a picture at least ${floor}px high`, async ({ page }) => {
            await play(page, [[FLAGS, WIDE]]);

            for (const panel of await bothPanels(page, { layout: 'stack', columns: 1 })) {
                expect(panel.question).toBeGreaterThanOrEqual(13);
                expect(panel.picture).toBeGreaterThanOrEqual(floor);
                expect(panel.row).toBeGreaterThanOrEqual(41);
            }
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

    test('a question without a picture after one with a picture is drawn as in a fresh round', async ({ page, browser }) => {
        const plain = ["O'zbekiston poytaxti qaysi shahar?", ['Toshkent', 'Samarqand', 'Buxoro', 'Xiva']];
        const context = await browser.newContext({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });
        const fresh = await context.newPage();
        await play(fresh, [[plain, '']]);
        const [expected] = await state(fresh);
        await context.close();

        await play(page, [[SHORT, WIDE], [plain, '']]);
        const box = page.locator('#leftProblem');

        let pictured = false;

        for (let turn = 0; turn < 8; turn += 1) {
            const has = await box.getAttribute('data-has-image') === 'true';

            if (! has && pictured) {
                break;
            }

            if (has) {
                await expect(box).toHaveAttribute('data-picture', '');
                pictured = true;
            }

            await page.locator('#leftQuizKeypad .quiz-btn', { hasText: (has ? SHORT : plain)[1][0] }).tap();
            await page.waitForTimeout(1600);
        }

        expect(pictured).toBe(true);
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

test.describe('412x915, a picture that arrives after its answers', () => {
    test.use({ viewport: { width: 412, height: 915 }, hasTouch: true, isMobile: true });

    test('is drawn whole without moving a button', async ({ page }) => {
        const boxes = () => page.locator('.quiz-btn').evaluateAll((buttons) => buttons.map((button) => {
            const { x, y, width, height } = button.getBoundingClientRect();

            return [x, y, width, height].map(Math.round);
        }));
        let before;

        await page.route('**/late.svg', async (route) => {
            await page.locator('#rightQuizKeypad .quiz-btn').first().waitFor({ state: 'attached' });
            await page.waitForTimeout(300);
            before = await boxes();
            await route.fulfill({ status: 200, contentType: 'image/svg+xml', body: svg(600, 600) });
        });
        await play(page, [[SHORT, LATE]]);
        await expect.poll(() => page.locator('.problem-image').evaluateAll((images) => images.every((image) => image.naturalWidth > 0))).toBe(true);
        await page.waitForTimeout(900);

        expect(before).toHaveLength(8);
        expect(await boxes()).toEqual(before);
        await bothPanels(page, { layout: 'pairs' });
    });
});

for (const [width, height, floor] of [[585, 730, 64], [540, 720, 64], [690, 829, 64], [653, 748, 48]]) {
    test.describe(`${width}x${height}`, () => {
        test.use({ viewport: { width, height }, hasTouch: true, isMobile: true });

        for (const [name, question] of [['answers of 25 to 29 characters', MID], ['answers of 60 characters', LONG]]) {
            test(`${name} leave the picture whole`, async ({ page }) => {
                await play(page, [[question, WIDE]]);

                for (const panel of await bothPanels(page, { columns: 1 })) {
                    expect(panel.picture).toBeGreaterThanOrEqual(floor);
                    expect(panel.row).toBeGreaterThanOrEqual(36);
                }
                expect((await state(page)).map(({ picture }) => picture)).toEqual(['', '']);
            });
        }
    });
}

for (const [width, height] of [[481, 600], [320, 480]]) {
    test.describe(`${width}x${height}`, () => {
        test.use({ viewport: { width, height }, hasTouch: true, isMobile: true });

        test('a panel too small for the large picture keeps the former layout and stands still', async ({ page }) => {
            await play(page, [[MID, WIDE]]);
            await page.locator('#leftQuizKeypad .quiz-btn').evaluateAll((buttons) => buttons.forEach((button) => button.setAttribute('data-old', '')));
            await page.locator('#leftQuizKeypad .quiz-btn', { hasText: MID[1][0] }).tap();
            await page.locator('#leftQuizKeypad .quiz-btn:not([data-old])').first().waitFor();
            await page.waitForTimeout(200);
            const early = await state(page);
            await page.waitForTimeout(800);

            expect(await state(page)).toEqual(early);

            for (const panel of early) {
                expect(panel).toMatchObject({ picture: null, boxStyle: '' });
                expect(panel.keypadStyle).not.toContain('--quiz-row-min');
            }

            if (width > 480) {
                for (const panel of await panels(page)) {
                    expect(panel.cut).toBe(0);
                }
            }
        });
    });
}

for (const [width, height] of [[390, 844], [585, 730]]) {
    test.describe(`${width}x${height}, formulas`, () => {
        test.use({ viewport: { width, height }, hasTouch: true, isMobile: true });

        test('a question with formulas keeps the former layout and its answers do not jump while they are typeset', async ({ page }) => {
            await page.addInitScript(() => {
                window.seen = [];
                const watch = () => {
                    const panel = document.querySelector('.calculator-panel');
                    const buttons = [...(panel?.querySelectorAll('.quiz-btn') ?? [])];
                    const box = panel?.querySelector('.problem-display');

                    if (buttons.length && box.querySelector('.quiz-formula-inline, .quiz-formula-block')) {
                        const now = `${box.dataset.picture === undefined} ${buttons.map((button) => `${button.offsetLeft},${button.offsetTop}`).join(' ')}`;
                        if (window.seen.at(-1) !== now) window.seen.push(now);
                    }
                    requestAnimationFrame(watch);
                };
                requestAnimationFrame(watch);
            });
            await serve(page, [[FORMULAS, WIDE]]);
            await openRound(page, { formulaDelay: 1500 });
            await expect(page.locator('.quiz-btn .MathJax_CHTML')).toHaveCount(8, { timeout: 15_000 });
            await page.waitForTimeout(500);

            const seen = await page.evaluate(() => window.seen);
            expect(seen.filter((layout) => ! layout.startsWith('true'))).toEqual([]);
            expect(seen.length).toBeLessThanOrEqual(2);
        });

        test('a question whose answers hold formulas is fitted at once after one with a large picture', async ({ page }) => {
            await page.addInitScript(() => {
                window.first = null;
                new MutationObserver(() => {
                    const box = document.querySelector('.problem-display');
                    if (window.first || ! document.querySelector('#leftQuizKeypad :is(.quiz-formula-inline, .quiz-formula-block)')) return;
                    window.first = [box.dataset.picture ?? null, getComputedStyle(box.querySelector('span')).fontSize];
                }).observe(document, { childList: true, subtree: true });
            });
            await seeded(page, SEED);
            await play(page, [[TRIP, WIDE], [FORMULA_ANSWERS, WIDE]]);
            await expect(page.locator('#leftProblemText')).toHaveText(TRIP[0]);
            await page.locator('#leftQuizKeypad .quiz-btn', { hasText: TRIP[1][0] }).tap();
            await expect(page.locator('#leftProblemText')).toHaveText(FORMULA_ANSWERS[0]);
            await page.waitForTimeout(1000);
            const [left] = await state(page);
            expect(left.picture).toBeNull();
            expect(await page.evaluate(() => window.first)).toEqual([null, left.question]);
        });
    });
}

test.describe('585x730, a long question', () => {
    test.use({ viewport: { width: 585, height: 730 }, hasTouch: true, isMobile: true });

    test('is whole in the former layout when the large picture has no room', async ({ page }) => {
        await play(page, [[LONG_QUESTION, WIDE]]);

        expect((await state(page)).map(({ picture }) => picture)).toEqual([null, null]);
        await bothPanels(page, { scrolls: false });
    });
});

test.describe('320x454, a list of answers to scroll', () => {
    test.use({ viewport: { width: 320, height: 454 }, hasTouch: true, isMobile: true });

    test('keeps its place while the question is fitted again', async ({ page }) => {
        await play(page, [[MID, WIDE]]);
        const keypad = page.locator('#leftQuizKeypad');
        await keypad.locator('.quiz-btn').evaluateAll((buttons) => buttons.forEach((button) => button.setAttribute('data-old', '')));
        await keypad.locator('.quiz-btn', { hasText: MID[1][0] }).tap();
        await keypad.locator('.quiz-btn:not([data-old])').first().waitFor();
        const place = await keypad.evaluate((list) => {
            list.scrollTop = 999;

            return list.scrollTop;
        });
        await page.waitForTimeout(1000);

        expect(place).toBeGreaterThan(10);
        expect(await keypad.evaluate((list) => list.scrollTop)).toBeGreaterThan(place / 2);
    });
});

test.describe('390x844, shapes', () => {
    test.use({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });

    test('a tall picture after a flat one gets its own height', async ({ page }) => {
        await seeded(page, SEED);
        await play(page, [[COUNT, FLAT], [SHORT, TALL]]);
        await expect(page.locator('#leftProblemImage')).toHaveAttribute('src', FLAT);
        await page.locator('#leftQuizKeypad .quiz-btn', { hasText: COUNT[1][0] }).tap();
        await expect(page.locator('#leftProblemImage')).toHaveAttribute('src', TALL);
        await page.waitForTimeout(900);

        expect((await panels(page))[0].picture).toBeGreaterThanOrEqual(200);
    });
});

test.describe('390x844, pictures ahead', () => {
    test.use({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });

    test('the next picture is asked for before its question is drawn, once', async ({ page }) => {
        const questions = [1, 2, 3, 4, 5, 6].map((number) => [[`Savol ${number}?`, [`${number}0`, `${number}1`, `${number}2`, `${number}3`]], `https://tug-landscape-harness.test/ahead-${number}.svg`]);
        await seeded(page, 7);
        await page.addInitScript(() => {
            window.askedAhead = [];
            const source = Object.getOwnPropertyDescriptor(HTMLImageElement.prototype, 'src');
            Object.defineProperty(HTMLImageElement.prototype, 'src', {
                ...source,
                set(value) {
                    if (! this.isConnected && String(value).includes('/ahead-')) window.askedAhead.push(value);
                    source.set.call(this, value);
                },
            });
        });
        await page.route('**/ahead-*.svg', (route) => route.fulfill({ status: 200, contentType: 'image/svg+xml', body: svg(640, 400) }));
        await play(page, questions);
        const image = page.locator('#leftProblemImage');

        for (let turn = 0; turn < 3; turn += 1) {
            const asked = await page.evaluate(() => [...window.askedAhead]);
            const shown = await image.getAttribute('src');
            const [[, [right]]] = questions.find(([, url]) => url === shown);
            await page.locator('#leftQuizKeypad .quiz-btn', { hasText: right }).tap();
            await expect(image).not.toHaveAttribute('src', shown);

            expect(asked).toContain(await image.getAttribute('src'));
            await page.waitForTimeout(900);
        }

        const asked = await page.evaluate(() => window.askedAhead);
        expect(asked).toEqual([...new Set(asked)]);
    });
});

/**
 * A grouping set of picture cards carries no caption, so the server sends a question whose text is
 * empty and whose picture is the whole prompt. Every such card was dropped at the client's entry
 * gate, which left the round with nothing to ask and the advertised game unusable on 22 sets.
 */
test.describe('a picture card with no caption', () => {
    test.use({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });

    test('still opens the round and shows the picture', async ({ page }) => {
        await play(page, [[['', ['Mevalar', 'Sabzavotlar']], WIDE]]);

        const image = page.locator('#leftProblemImage');
        await expect(image).toHaveAttribute('src', WIDE);
        await expect(page.locator('#leftQuizKeypad .quiz-btn', { hasText: 'Mevalar' })).toBeVisible();
        await expect(page.locator('#leftProblemText')).toHaveText('');
    });
});
