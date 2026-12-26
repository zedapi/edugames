import { existsSync } from 'node:fs';
import { expect, test, webkit } from '@playwright/test';
import { openRound } from './support/tug-round.mjs';

/**
 * On tablets, notebooks and the classroom board a long answer grows to what its button holds,
 * no word is broken, and an answer that was large enough stays as it is.
 */
const LONG = ['Warum sind Tag und Nacht gleich lang?', ['Die Erdachse steht dann senkrecht zur Richtung der Sonne', 'Die Erde ist dann am weitesten von der Sonne entfernt', 'Der Mond verdeckt dann einen Teil des Sonnenlichts', 'Die Erde dreht sich dann langsamer um ihre Achse']];
const MIXED = ['Fizik hodisa bu nima', ['Yangi modda hosil bo\'lmasdan jism holati yoki harakatining o\'zgarishi', 'Yangi modda hosil bo\'lishi', 'O\'simlik o\'sishi', 'Kimyoviy reaksiya']];
const SHORT = ['Italiya poytaxti?', ['Rim', 'Bern', 'Köln', 'Kiel']];
const WHOLE_WORDS = ['Welche Stadt ist die Hauptstadt?', ['Berlin', 'München', 'Hamburg', 'Köln']];
const LONG_WORDS = ['Что обозначает действие?', ['Существительное', 'Глагол', 'Прилагательное', 'Наречие']];
const LONGEST_WORD = ['Womit schreibt man einen Brief am Computer?', ['Ein Textverarbeitungsprogramm', 'Ein Taschenrechner', 'Ein Virenscanner', 'Ein Webbrowser']];
const FORMULAS = ['Formula', ['`sum_(i=1)^n i=(n(n+1))/2`', '`int_0^1 x^2 dx=1/3`', '`x_1+x_2=-b/a`', '`sqrt(b^2-4ac)`']];

const panels = (page) => page.locator('.quiz-keypad').evaluateAll((keypads) => keypads.map((keypad) => {
    const zoom = keypad.getBoundingClientRect().width / keypad.offsetWidth;
    const area = keypad.getBoundingClientRect();
    const buttons = [...keypad.children];

    return {
        columns: new Set(buttons.map((button) => Math.round(button.getBoundingClientRect().left))).size,
        spacer: getComputedStyle(buttons[0], '::after').display !== 'none',
        answers: buttons.map((button) => {
            const label = button.querySelector('.quiz-btn-text');
            const box = button.getBoundingClientRect();
            const range = document.createRange();
            range.selectNodeContents(label);

            return {
                drawn: Number.parseFloat(getComputedStyle(label).fontSize) * zoom,
                badge: getComputedStyle(button, '::before').display !== 'none',
                height: Math.round(box.height),
                broken: label.classList.contains('is-force-wrap'),
                whole: box.bottom <= area.bottom + 1 && [...range.getClientRects()]
                    .every((line) => line.top >= box.top - 1 && line.bottom <= box.bottom + 1 && line.left >= box.left - 1 && line.right <= box.right + 1),
            };
        }),
    };
}));

const settled = async (page) => {
    await page.waitForTimeout(900);

    return panels(page);
};

const leaveFullScreen = (page) => page.evaluate(() => document.fullscreenElement && document.exitFullscreen());

const expectReadable = ([left, right], aim, target) => {
    const answers = [...left.answers, ...right.answers];
    expect(answers).toHaveLength(8);
    expect(Math.min(...answers.map(({ drawn }) => Math.round(drawn)))).toBeGreaterThanOrEqual(aim);
    expect(Math.min(...answers.map(({ height }) => height))).toBeGreaterThanOrEqual(target);
    expect(answers.filter(({ whole, broken }) => ! whole || broken)).toEqual([]);
    expect([right.columns, right.spacer]).toEqual([left.columns, left.spacer]);
};

for (const [width, height, aim, target, short] of [
    [585, 730, 14, 44, { columns: 1, size: 20 }],
    [768, 1024, 16, 48, { columns: 2, size: 24 }],
    [1024, 768, 16, 48, { columns: 2, size: 24 }],
    [1280, 800, 16, 48, { columns: 1, size: 24 }],
    [1920, 1080, 24, 48, { columns: 1, size: 33 }],
]) {
    test.describe(`${width}x${height}`, () => {
        test.use({ viewport: { width, height }, hasTouch: true });

        for (const [name, question] of [['four long answers', LONG], ['one long answer among short ones', MIXED]]) {
            test(`${name} can be read from in front of the screen`, async ({ page }) => {
                await openRound(page, { question });
                const sides = await settled(page);
                expectReadable(sides, aim, target);
                expect(sides.every(({ answers }) => answers.every(({ badge }) => badge))).toBe(width > 585);
            });
        }

        test('short answers keep their size, badge and place', async ({ page }) => {
            await openRound(page, { question: SHORT });

            for (const { columns, spacer, answers } of await settled(page)) {
                expect({ columns, spacer }).toEqual({ columns: short.columns, spacer: true });
                expect(new Set(answers.map(({ drawn }) => Math.round(drawn)))).toEqual(new Set([short.size]));
                expect(answers.every(({ badge, whole, broken }) => badge && whole && ! broken)).toBe(true);
            }
        });
    });
}

test.describe('an upright tablet', () => {
    test.use({ viewport: { width: 768, height: 1024 }, hasTouch: true });

    test('an ordinary word is not broken into pieces', async ({ page }) => {
        await openRound(page, { locale: 'de', question: WHOLE_WORDS });

        for (const { answers } of await settled(page)) {
            expect(answers.filter(({ broken, whole }) => broken || ! whole)).toEqual([]);
        }
    });

    test('formulas stay in two columns', async ({ page }) => {
        await openRound(page, { question: FORMULAS });
        expect((await settled(page)).map(({ columns }) => columns)).toEqual([2, 2]);
    });

    for (const [name, question] of [['a long answer', MIXED], ['long words', LONG_WORDS]]) {
        test(`a tablet with ${name} that is turned and turned back shows the first state again`, async ({ page }) => {
            await openRound(page, { question });
            await leaveFullScreen(page);
            const upright = await settled(page);
            await page.setViewportSize({ width: 1024, height: 768 });
            expect(await settled(page)).not.toEqual(upright);
            await page.setViewportSize({ width: 768, height: 1024 });
            expect(await settled(page)).toEqual(upright);
        });
    }
});

for (const [name, width, height, columns, keepsBadge] of [
    ['an upright tablet gives the longest word a full row', 768, 1024, 1, true],
    ['a tablet held sideways gives the longest word the room of the badge', 1024, 768, 2, false],
]) {
    test.describe(name, () => {
        test.use({ viewport: { width, height }, hasTouch: true });

        test('and it stays readable', async ({ page }) => {
            await openRound(page, { locale: 'de', question: LONGEST_WORD });
            const sides = await settled(page);
            expectReadable(sides, 16, 48);
            expect(sides.map((side) => side.columns)).toEqual([columns, columns]);
            expect(sides.every(({ answers }) => answers.every(({ badge }) => badge === keepsBadge))).toBe(true);
        });
    });
}

test('in WebKit the answers of a tablet held sideways stay large enough for a finger', async () => {
    test.skip(! existsSync(webkit.executablePath()), 'WebKit is not installed');
    const browser = await webkit.launch();

    try {
        const page = await browser.newPage({ viewport: { width: 1024, height: 768 }, hasTouch: true });
        await openRound(page, { question: LONG });
        const sides = await settled(page);
        expectReadable(sides, 16, 48);
        expect(sides.map(({ columns }) => columns)).toEqual([2, 2]);
    } finally {
        await browser.close();
    }
});
