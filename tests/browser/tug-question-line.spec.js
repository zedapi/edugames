import { existsSync } from 'node:fs';
import { chromium, expect, test, webkit } from '@playwright/test';
import { hash, openRound } from './support/tug-round.mjs';

const PICTURE = '/images/games/47988719-cbb8-56b1-83c8-d2563fad860d.webp';
const NUMBERS = ['108', '36', '216', '48'];
const SHORT = ['432 : 4 = ?', '1/8 + 6/8 = ?', '(12 + 8) : 4 = ?', '125 × 4 = ?', 'x + 125 = 432', '125+48=?'];
const LONG = '(1 250 + 3 480) : 5 + 1/8 + 6/8 - 12 × 14 + 1 000 = ?';
const ROWS = {
    '125 + 348 + 99 + 1 250 = ?': [['1 250'], /^[+=]/],
    '5, 10, 15, 20, 25, 30, 35, ?': [['10,', '35,'], /^[\d?]/],
    '2 4 6 8 10 12 ?': [['10', '12'], /^\d/],
    '2 4 6 8 10 12 14 16 18 20 ?': [['10', '20'], /^\d/],
    '3,5, 1 250, 2 500, 10 + 5, 3 750, 1 1/8, ?': [['3,5,', '1 250,', '2 500,', '3 750,', '1 1/8,'], /^[\d+?]/],
};
const LEAST = { 320: 16, 390: 20 };
const WHOLE = ['(1 250', '3 480)', '1/8', '6/8', '1 000'];
const SENTENCES = [
    'Amir Temur davrida qaysi shahar davlat poytaxti bo\'lgan va u yerda qanday mashhur binolar qurilgan?',
    'Welche Wissenschaft untersucht die Oberfläche der Erde und die Entstehung ihrer Landschaften?',
];
const ALL = [...SHORT, LONG, ...Object.keys(ROWS), ...SENTENCES];
const SIZES = [[320, 568], [360, 740], [390, 844], [412, 915], [844, 390], [768, 1024], [1440, 900]];

const questions = (page) => page.locator('#leftProblemText, #rightProblemText').evaluateAll((nodes) => nodes.map((node) => {
    const lines = [];
    const range = document.createRange();
    const walker = document.createTreeWalker(node, NodeFilter.SHOW_TEXT);
    let top = null;

    while (walker.nextNode()) {
        for (let index = 0; index < walker.currentNode.data.length; index += 1) {
            range.setStart(walker.currentNode, index);
            range.setEnd(walker.currentNode, index + 1);
            const [box] = range.getClientRects();

            if (! box?.width) {
                continue;
            }

            if (top === null || Math.abs(box.top - top) > 5) {
                lines.push('');
                top = box.top;
            }

            lines[lines.length - 1] += walker.currentNode.data[index];
        }
    }

    range.selectNodeContents(node);
    const text = range.getBoundingClientRect();
    const card = node.closest('.problem-display').getBoundingClientRect();

    return {
        lines: lines.map((line) => line.trim()),
        size: Number.parseFloat(getComputedStyle(node).fontSize),
        inside: text.left >= card.left && text.right <= card.right && text.top >= card.top && text.bottom <= card.bottom,
    };
}));

const isCalculation = (text) => SHORT.includes(text) || text === LONG || text in ROWS;
const textOf = (lines) => ALL.find((text) => text.replaceAll(' ', '') === lines.join('').replaceAll(' ', ''));

const readAll = async (page) => {
    await page.route('**/questions', (route) => route.fulfill({
        contentType: 'application/json',
        body: JSON.stringify(ALL.map((question) => ({ question, options: NUMBERS, h: hash(NUMBERS[0]) }))),
    }));
    await openRound(page);
    const seen = { left: new Map(), right: new Map() };

    while (new Set([...seen.left.keys(), ...seen.right.keys()]).size < ALL.length) {
        for (const [index, side] of ['left', 'right'].entries()) {
            await expect(async () => {
                const card = (await questions(page))[index];
                const text = textOf(card.lines);
                expect(text).toBeTruthy();
                expect(seen[side].has(text)).toBe(false);
                await page.waitForTimeout(150);
                seen[side].set(text, (await questions(page))[index]);
            }).toPass({ timeout: 8_000 });

            await page.locator(`#${side}QuizKeypad .quiz-btn`, { hasText: NUMBERS[0] }).tap();
        }
    }

    return [...seen.left, ...seen.right];
};

for (const [name, engine] of Object.entries({ chromium, webkit })) {
    for (const [width, height] of SIZES) {
        test(`${name} breaks no calculation it can hold at ${width}x${height}`, async () => {
            test.skip(! existsSync(engine.executablePath()), `${name} is not installed`);
            test.setTimeout(90_000);
            const browser = await engine.launch();

            try {
                const page = await browser.newPage({ viewport: { width, height }, hasTouch: true });
                const cards = await readAll(page);

                for (const [text, { lines, size, inside }] of cards) {
                    if (SHORT.includes(text)) {
                        expect.soft(lines, text).toEqual([text]);
                        expect.soft(size, text).toBeGreaterThanOrEqual(16);
                    } else if (text in ROWS) {
                        const [parts, start] = ROWS[text];
                        expect.soft(size, text).toBeGreaterThanOrEqual(LEAST[width] ?? 14);
                        expect.soft(parts.filter((part) => ! lines.some((line) => line.includes(part))), text).toEqual([]);
                        expect.soft(lines.slice(1).filter((line) => ! start.test(line)), text).toEqual([]);
                    } else {
                        expect.soft(lines.length, text).toBeGreaterThan(1);
                    }

                    if (text === LONG) {
                        expect.soft(lines.slice(1).filter((line) => ! /^[+\-×:=]/.test(line))).toEqual([]);
                        expect.soft(WHOLE.filter((part) => ! lines.some((line) => line.includes(part)))).toEqual([]);
                    }

                    if (isCalculation(text)) {
                        expect.soft(inside, text).toBe(true);
                    }
                }
            } finally {
                await browser.close();
            }
        });
    }
}

for (const [width, height] of [[390, 844], [844, 390], [768, 1024], [1440, 900]]) {
    test.describe(`beside a picture at ${width}x${height}`, () => {
        test.use({ viewport: { width, height }, hasTouch: true });

        test('a calculation stands on one line', async ({ page }) => {
            await openRound(page, { question: ['(12 + 8) : 4 = ?', NUMBERS], image: PICTURE });

            for (const { lines, inside } of await questions(page)) {
                expect(lines).toEqual(['(12 + 8) : 4 = ?']);
                expect(inside).toBe(true);
            }
        });
    });
}

test.describe('a phone that is turned', () => {
    test.use({ viewport: { width: 390, height: 844 }, hasTouch: true });

    test('keeps the calculation on one line both ways', async ({ page }) => {
        await openRound(page, { question: ['432 : 4 = ?', NUMBERS] });
        const upright = await questions(page);
        await page.evaluate(() => document.fullscreenElement && document.exitFullscreen());

        for (const viewport of [{ width: 844, height: 390 }, { width: 390, height: 844 }]) {
            await page.setViewportSize(viewport);
            await page.waitForTimeout(600);
            expect((await questions(page)).map(({ lines }) => lines)).toEqual([['432 : 4 = ?'], ['432 : 4 = ?']]);
        }

        expect(await questions(page)).toEqual(upright);
    });
});
