import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const WORKSHEET_SCRIPT = path.resolve(HERE, '../../resources/js/materials/worksheet.js');
const UTILS_SCRIPT = path.resolve(HERE, '../../resources/js/materials/utils.js');

const ORIGIN = 'https://worksheet-fraction-pdf-harness.test';
const HARNESS_HTML = '<!doctype html><meta charset="utf-8"><title>worksheet fraction pdf harness</title><script type="module" src="/worksheet.js"></script>';

const PAGE = { pageWidth: 210, pageHeight: 297, margin: 16, startY: 52 };
const PT_TO_MM = 25.4 / 72;

async function setupHarness(page) {
    await page.context().route(`${ORIGIN}/**`, (route) => {
        const { pathname } = new URL(route.request().url());

        if (pathname === '/') {
            return route.fulfill({ contentType: 'text/html', body: HARNESS_HTML });
        }

        if (pathname === '/worksheet.js') {
            return route.fulfill({ contentType: 'text/javascript', path: WORKSHEET_SCRIPT });
        }

        if (pathname === '/utils') {
            return route.fulfill({ contentType: 'text/javascript', path: UTILS_SCRIPT });
        }

        if (pathname === '/pdf-helpers') {
            return route.fulfill({
                contentType: 'text/javascript',
                body: `
                    export const appendPdfFooters = () => {};
                    export const createPdfDoc = () => {};
                    export const drawPdfCenteredTitle = () => ({ endY: 20 });
                    export const drawPdfSheetFrame = () => {};
                    export const ensurePdfSupport = async () => {};
                    export const setPdfFont = () => {};
                `,
            });
        }

        return route.abort();
    });

    await page.goto(ORIGIN);
}

function renderSheet(page, problems, answers = false) {
    return page.evaluate(([sheet, withAnswers, metrics]) => {
        const app = window.worksheetMaterial();
        app.setData({
            config: { operations: ['addition', 'fraction'], problem_count: sheet.length },
            metadata: { operations: ['addition', 'fraction'], operation: 'mixed' },
            problems: sheet,
        });

        const texts = [];
        const lines = [];
        let fontSize = 0;
        const doc = {
            text: (text, x, y, options) => texts.push({ text: String(text), x, y, align: options?.align || 'left', fontSize }),
            line: (x1, y1, x2, y2) => lines.push({ x1, y1, x2, y2 }),
            setFontSize: (size) => { fontSize = size; },
            setTextColor: () => {},
            setDrawColor: () => {},
            setLineWidth: () => {},
        };

        const cells = [];
        const drawCell = app.drawPdfProblem.bind(app);
        app.drawPdfProblem = (target, problem, x, y, w, h, font, showAnswers) => {
            const firstText = texts.length;
            const firstLine = lines.length;
            drawCell(target, problem, x, y, w, h, font, showAnswers);
            cells.push({
                number: problem.number,
                operation: problem.operation,
                x,
                y,
                w,
                h,
                font,
                texts: texts.slice(firstText),
                lines: lines.slice(firstLine),
            });
        };

        app.drawWorksheetPdfProblems(doc, app.data.problems, {
            pageWidth: metrics.pageWidth,
            pageHeight: metrics.pageHeight,
            margin: metrics.margin,
            startY: metrics.startY,
        });

        return cells;
    }, [problems, answers, PAGE]);
}

const integer = (number, a, b) => ({
    number,
    a,
    b,
    operation: 'addition',
    operator: '+',
    answer: String(a + b),
    answer_length: String(a + b).length,
});

const fraction = (number, operator, left, right, answer) => ({
    number,
    a: `${left[0]}/${left[1]}`,
    b: `${right[0]}/${right[1]}`,
    operation: 'fraction',
    operator,
    fractions: {
        left: { numerator: left[0], denominator: left[1] },
        right: { numerator: right[0], denominator: right[1] },
        answer: { numerator: answer[0], denominator: answer[1] },
    },
    answer: `${answer[0]}/${answer[1]}`,
    answer_length: `${answer[0]}/${answer[1]}`.length,
});

const SHEET = [
    integer(1, 42, 17),
    integer(2, 58, 26),
    integer(3, 73, 19),
    integer(4, 31, 64),
    integer(5, 67, 97),
    integer(6, 66, 31),
    fraction(7, '+', [1, 2], [4, 5], [13, 10]),
    fraction(8, '-', [7, 9], [2, 11], [59, 99]),
    fraction(9, '+', [3, 5], [1, 3], [14, 15]),
    fraction(10, '-', [4, 11], [3, 4], [-17, 44]),
    fraction(11, '+', [2, 3], [1, 4], [11, 12]),
    fraction(12, '-', [1, 5], [1, 4], [-1, 20]),
];

test('draws worksheet PDF fractions as one horizontal expression', async ({ page }) => {
    await setupHarness(page);

    const calls = await page.evaluate(() => {
        const app = window.worksheetMaterial();
        const textCalls = [];
        const lineCalls = [];
        let fontSize = 0;
        const doc = {
            text: (...args) => textCalls.push([...args, fontSize]),
            line: (...args) => lineCalls.push(args),
            setFontSize: (size) => { fontSize = size; },
            setTextColor: () => {},
            setDrawColor: () => {},
            setLineWidth: () => {},
        };
        const problem = {
            number: 9,
            operation: 'fraction',
            operator: '+',
            a: '7/8',
            b: '3/5',
            fractions: {
                left: { numerator: 7, denominator: 8 },
                right: { numerator: 3, denominator: 5 },
                answer: { numerator: 59, denominator: 40 },
            },
            answer: '59/40',
            answer_length: 5,
        };

        app.drawPdfProblem(doc, problem, 20, 40, 45, 44, 16, false);

        return {
            texts: textCalls.map(([text, x, y,, fontSize]) => ({ text, x, y, fontSize })),
            lines: lineCalls,
        };
    });

    const text = (value) => calls.texts.find((call) => call.text === value);
    const leftDenominator = text('8');
    const rightDenominator = text('5');
    const operator = text('+');
    const equals = text('=');

    expect(text('7')).toBeTruthy();
    expect(text('3')).toBeTruthy();
    expect(leftDenominator).toBeTruthy();
    expect(rightDenominator).toBeTruthy();
    expect(operator).toBeTruthy();
    expect(equals).toBeTruthy();
    expect(rightDenominator.x).toBeGreaterThan(leftDenominator.x + 8);
    expect(Math.abs(rightDenominator.y - leftDenominator.y)).toBeLessThan(2);
    expect(operator.x).toBeGreaterThan(leftDenominator.x);
    expect(operator.x).toBeLessThan(rightDenominator.x);
    expect(equals.x).toBeGreaterThan(rightDenominator.x);
    expect(calls.lines.length).toBeGreaterThanOrEqual(3);
});

test('prints fraction digits at a size close to the integer digits on the same sheet', async ({ page }) => {
    await setupHarness(page);

    const cells = await renderSheet(page, SHEET);
    const integerCell = cells.find((cell) => cell.operation === 'addition');
    const fractionCells = cells.filter((cell) => cell.operation === 'fraction');

    expect(fractionCells.length, 'the sheet must lay out every fraction problem').toBe(6);

    const operandFont = Math.max(...integerCell.texts
        .filter((call) => /^\d+$/.test(call.text))
        .map((call) => call.fontSize));

    for (const cell of fractionCells) {
        const digits = cell.texts.filter((call) => /^-?\d+$/.test(call.text) && !call.text.endsWith(')'));
        const digitFont = Math.min(...digits.map((call) => call.fontSize));
        const where = `problem ${cell.number} (cell ${cell.w.toFixed(1)}x${cell.h.toFixed(1)}mm, operand font ${operandFont}pt)`;

        expect(digitFont, `${where}: fraction digits must stay readable in print`).toBeGreaterThanOrEqual(11.5);
        expect(
            digitFont / operandFont,
            `${where}: fraction digits must read close to the integer digits`,
        ).toBeGreaterThanOrEqual(0.85);
    }
});

test('keeps every enlarged fraction inside its cell, in order, with a writable answer line', async ({ page }) => {
    await setupHarness(page);

    const cells = await renderSheet(page, SHEET);

    for (const cell of cells.filter((item) => item.operation === 'fraction')) {
        const where = `problem ${cell.number}`;
        const index = cell.texts.find((call) => call.text.endsWith(')'));
        const digits = cell.texts.filter((call) => /^-?\d+$/.test(call.text));
        const operator = cell.texts.find((call) => call.text === '+' || call.text === '-');
        const equals = cell.texts.find((call) => call.text === '=');
        const bars = cell.lines.filter((line) => line.y1 === line.y2);
        const answerLine = bars[bars.length - 1];
        const glyph = Math.max(...digits.map((call) => call.fontSize)) * PT_TO_MM;

        expect(index, `${where}: the problem number is printed`).toBeTruthy();
        expect(digits.length, `${where}: four fraction digits are printed`).toBe(4);
        expect(operator, `${where}: the operator is printed`).toBeTruthy();
        expect(equals, `${where}: the equals sign is printed`).toBeTruthy();

        const [leftNumerator, leftDenominator, rightNumerator, rightDenominator] = digits;

        expect(leftDenominator.y, `${where}: the denominator sits under its numerator`).toBeGreaterThan(leftNumerator.y);
        expect(
            leftDenominator.y - leftNumerator.y,
            `${where}: numerator and denominator must not collide`,
        ).toBeGreaterThanOrEqual(glyph * 0.9);
        expect(
            leftDenominator.y - leftNumerator.y,
            `${where}: numerator and denominator must stay one stacked fraction`,
        ).toBeLessThanOrEqual(glyph * 2.1);

        expect(operator.x, `${where}: the operator follows the left fraction`).toBeGreaterThan(leftDenominator.x);
        expect(rightNumerator.x, `${where}: the right fraction follows the operator`).toBeGreaterThan(operator.x);
        expect(equals.x, `${where}: the equals sign follows the right fraction`).toBeGreaterThan(rightDenominator.x);
        expect(answerLine.x1, `${where}: the answer line follows the equals sign`).toBeGreaterThan(equals.x);

        expect(
            answerLine.x2 - answerLine.x1,
            `${where}: the answer line must be wide enough to write a fraction on`,
        ).toBeGreaterThanOrEqual(8);
        expect(
            Math.abs(answerLine.y1 - bars[0].y1),
            `${where}: the blank is a fraction bar on the problem's own bar line, so a numerator and a denominator can be written around it`,
        ).toBeLessThanOrEqual(0.2);

        const top = leftNumerator.y - (glyph * 0.75);
        const bottom = Math.max(leftDenominator.y, rightDenominator.y);

        expect(top, `${where}: the fraction must not ride over the problem number`).toBeGreaterThanOrEqual(index.y);
        expect(bottom, `${where}: the fraction must stay inside its cell`).toBeLessThanOrEqual(cell.y + cell.h);
        expect(Math.min(...cell.lines.map((line) => line.x1)), `${where}: nothing may start left of the cell`).toBeGreaterThanOrEqual(cell.x);
        expect(Math.max(...cell.lines.map((line) => line.x2)), `${where}: nothing may run past the cell`).toBeLessThanOrEqual(cell.x + cell.w);
    }
});

test('prints the answer key fraction under the equals sign at a readable size', async ({ page }) => {
    await setupHarness(page);

    const cells = await page.evaluate(([sheet, metrics]) => {
        const app = window.worksheetMaterial();
        app.setData({
            config: { operations: ['fraction'], problem_count: sheet.length },
            metadata: { operations: ['fraction'], operation: 'fraction' },
            problems: sheet,
        });

        const texts = [];
        let fontSize = 0;
        const doc = {
            text: (text, x, y, options) => texts.push({ text: String(text), x, y, align: options?.align || 'left', fontSize }),
            line: () => {},
            setFontSize: (size) => { fontSize = size; },
            setTextColor: () => {},
            setDrawColor: () => {},
            setLineWidth: () => {},
        };
        const layout = app.pdfProblemLayout(sheet.length);
        const cellWidth = (metrics.pageWidth - (metrics.margin * 2) - (layout.gapX * (layout.cols - 1))) / layout.cols;

        app.drawPdfProblem(doc, sheet[4], metrics.margin, metrics.startY, cellWidth, 40, layout.font, true);

        return texts;
    }, [SHEET.filter((problem) => problem.operation === 'fraction'), PAGE]);

    const digits = cells.filter((call) => /^-?\d+$/.test(call.text));
    const answerDigits = digits.slice(4);

    expect(answerDigits.length, 'the printed answer key keeps the fraction stacked').toBe(2);
    expect(answerDigits.map((call) => call.text), 'the answer key prints the reduced fraction').toEqual(['11', '12']);
    expect(
        Math.min(...answerDigits.map((call) => call.fontSize)),
        'the answer key fraction must stay readable in print',
    ).toBeGreaterThanOrEqual(11.5);
});

const gcd = (a, b) => (b === 0 ? Math.abs(a) : gcd(b, a % b));

const solve = (operator, [a, b], [c, d]) => {
    const [numerator, denominator] = operator === '×'
        ? [a * c, b * d]
        : operator === '÷'
            ? [a * d, b * c]
            : operator === '+'
                ? [(a * d) + (c * b), b * d]
                : [(a * d) - (c * b), b * d];
    const divisor = Math.max(1, gcd(numerator, denominator));

    return [numerator / divisor, denominator / divisor];
};

const wide = (number, operator, left, right) => fraction(number, operator, left, right, solve(operator, left, right));

const WIDE_SHEET = [
    wide(1, '+', [97, 99], [95, 98]),
    wide(2, '-', [71, 89], [13, 97]),
    wide(3, '×', [7, 97], [5, 93]),
    wide(4, '÷', [7, 97], [5, 93]),
    wide(5, '+', [19, 73], [41, 67]),
    wide(6, '-', [53, 91], [17, 79]),
    wide(7, '×', [31, 64], [27, 95]),
    wide(8, '÷', [11, 96], [43, 87]),
    wide(9, '+', [23, 45], [37, 98]),
    wide(10, '-', [61, 77], [19, 88]),
    wide(11, '×', [13, 52], [29, 74]),
    wide(12, '÷', [17, 99], [23, 82]),
];

const textBox = (call) => {
    const width = call.text.length * 0.556 * call.fontSize * PT_TO_MM;

    return call.align === 'center'
        ? { left: call.x - (width / 2), right: call.x + (width / 2) }
        : { left: call.x, right: call.x + width };
};

test('two-digit fraction operands keep their distance from the operator and each other', async ({ page }) => {
    await setupHarness(page);

    const cells = await renderSheet(page, WIDE_SHEET);

    expect(cells.length, 'every two-digit fraction problem is laid out').toBe(12);

    for (const cell of cells) {
        const digits = cell.texts.filter((call) => /^-?\d+$/.test(call.text) && !call.text.endsWith(')'));
        const operator = cell.texts.find((call) => ['+', '-', '×', '÷'].includes(call.text));
        const equals = cell.texts.find((call) => call.text === '=');
        const bars = cell.lines.filter((line) => line.y1 === line.y2);
        const answerLine = bars[bars.length - 1];
        const where = `problem ${cell.number} (${cell.texts.find((call) => call.text.endsWith(')'))?.text})`;

        expect(digits.length, `${where}: both operands print a numerator and a denominator`).toBe(4);

        const [leftNumerator, leftDenominator, rightNumerator, rightDenominator] = digits.map(textBox);
        const operatorBox = textBox(operator);
        const equalsBox = textBox(equals);
        const leftEdge = Math.max(leftNumerator.right, leftDenominator.right);
        const rightEdge = Math.min(rightNumerator.left, rightDenominator.left);

        expect(leftEdge, `${where}: the left fraction must not run into the operator`).toBeLessThanOrEqual(operatorBox.left);
        expect(operatorBox.right, `${where}: the operator must not run into the right fraction`).toBeLessThanOrEqual(rightEdge);
        expect(
            Math.max(rightNumerator.right, rightDenominator.right),
            `${where}: the right fraction must not run into the equals sign`,
        ).toBeLessThanOrEqual(equalsBox.left);
        expect(equalsBox.right, `${where}: the answer line starts after the equals sign`).toBeLessThanOrEqual(answerLine.x1);
        expect(
            Math.min(leftNumerator.left, leftDenominator.left),
            `${where}: nothing may start left of the cell`,
        ).toBeGreaterThanOrEqual(cell.x);
        expect(answerLine.x2, `${where}: nothing may run past the cell`).toBeLessThanOrEqual(cell.x + cell.w);
        expect(
            Math.min(...digits.map((call) => call.fontSize)),
            `${where}: two-digit fractions must stay readable in print`,
        ).toBeGreaterThanOrEqual(11);
    }
});

test('a five-digit answer key fraction stays inside the answer slot', async ({ page }) => {
    await setupHarness(page);

    const answerCell = await page.evaluate(([sheet, metrics]) => {
        const app = window.worksheetMaterial();
        app.setData({
            config: { operations: ['fraction', 'addition'], problem_count: sheet.length },
            metadata: { operations: ['fraction', 'addition'], operation: 'fraction' },
            problems: sheet,
        });

        const texts = [];
        let fontSize = 0;
        const doc = {
            text: (text, x, y, options) => texts.push({ text: String(text), x, y, align: options?.align || 'left', fontSize }),
            line: () => {},
            setFontSize: (size) => { fontSize = size; },
            setTextColor: () => {},
            setDrawColor: () => {},
            setLineWidth: () => {},
        };
        const layout = app.pdfProblemLayout(sheet.length);
        const cellWidth = (metrics.pageWidth - (metrics.margin * 2) - (layout.gapX * (layout.cols - 1))) / layout.cols;

        app.drawPdfProblem(doc, app.data.problems[0], metrics.margin, metrics.startY, cellWidth, 40, layout.font, true);

        return { texts, x: metrics.margin, w: cellWidth };
    }, [WIDE_SHEET, PAGE]);

    const digits = answerCell.texts.filter((call) => /^-?\d+$/.test(call.text) && !call.text.endsWith(')'));
    const answerDigits = digits.slice(4);

    expect(answerDigits.map((call) => call.text), 'the answer key prints the reduced five-digit fraction').toEqual(['18911', '9702']);

    for (const call of answerDigits) {
        const box = textBox(call);

        expect(box.right, 'the answer key must stay inside the cell').toBeLessThanOrEqual(answerCell.x + answerCell.w);
        expect(call.fontSize, 'the answer key must stay legible').toBeGreaterThanOrEqual(9);
    }
});

test('the problem number is printed large enough to find on the sheet', async ({ page }) => {
    await setupHarness(page);

    const cells = await renderSheet(page, SHEET);

    for (const cell of cells) {
        const index = cell.texts.find((call) => call.text.endsWith(')'));
        const digits = cell.texts.filter((call) => /^-?\d+$/.test(call.text));
        const operandFont = Math.max(...digits.map((call) => call.fontSize));
        const where = `problem ${cell.number} (${cell.operation}, operand font ${operandFont}pt)`;

        expect(index, `${where}: the problem number is printed`).toBeTruthy();
        expect(index.fontSize, `${where}: the problem number must be legible in print`).toBeGreaterThanOrEqual(9);
        expect(
            index.fontSize / operandFont,
            `${where}: the problem number must not shrink away beside its operands`,
        ).toBeGreaterThanOrEqual(0.6);
    }
});

test('the answer key stacks a fraction answer over its bar', async ({ page }) => {
    await setupHarness(page);

    const state = await page.evaluate(([sheet, metrics]) => {
        const app = window.worksheetMaterial();
        app.setData({
            config: { operations: ['fraction', 'addition'], problem_count: sheet.length },
            metadata: { operations: ['fraction', 'addition'], operation: 'mixed' },
            problems: sheet,
        });

        const texts = [];
        const lines = [];
        let fontSize = 0;
        const doc = {
            text: (text, x, y, options) => texts.push({ text: String(text), x, y, align: options?.align || 'left', fontSize }),
            line: (x1, y1, x2, y2) => lines.push({ x1, y1, x2, y2 }),
            setFontSize: (size) => { fontSize = size; },
            setTextColor: () => {},
            setDrawColor: () => {},
            setLineWidth: () => {},
        };

        app.drawWorksheetPdfAnswers(doc, app.data.problems, {
            pageWidth: metrics.pageWidth,
            pageHeight: metrics.pageHeight,
            margin: metrics.margin,
            startY: metrics.startY,
        });

        return { texts, lines };
    }, [SHEET, PAGE]);

    const joined = state.texts.filter((call) => call.text.includes('/'));

    expect(joined, 'a fraction answer is never printed as one slashed string').toEqual([]);

    const numerator = state.texts.find((call) => call.text === '11');
    const denominator = state.texts.find((call) => call.text === '12');
    const glyph = (numerator?.fontSize || 0) * PT_TO_MM;

    expect(numerator, 'the answer key prints the numerator').toBeTruthy();
    expect(denominator, 'the answer key prints the denominator').toBeTruthy();
    expect(Math.abs(numerator.x - denominator.x), 'numerator and denominator share one column').toBeLessThanOrEqual(0.6);
    expect(denominator.y - numerator.y, 'the denominator sits under the numerator').toBeGreaterThanOrEqual(glyph * 0.9);

    const bar = state.lines.find((line) => line.y1 === line.y2
        && line.y1 > numerator.y && line.y1 < denominator.y
        && Math.abs(((line.x1 + line.x2) / 2) - numerator.x) <= 0.6);

    expect(bar, 'a fraction bar separates the two').toBeTruthy();

    const rows = state.texts.filter((call) => call.text.endsWith(')'));

    expect(rows.length, 'every answer keeps its problem number').toBe(SHEET.length);
    expect(
        Math.min(...rows.map((call) => call.fontSize)),
        'the answer key numbering must be legible in print',
    ).toBeGreaterThanOrEqual(9.5);
});
