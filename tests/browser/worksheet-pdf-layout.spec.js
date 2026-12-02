import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const WORKSHEET_SCRIPT = path.resolve(HERE, '../../resources/js/materials/worksheet.js');
const UTILS_SCRIPT = path.resolve(HERE, '../../resources/js/materials/utils.js');

const ORIGIN = 'https://worksheet-pdf-harness.test';
const HARNESS_HTML = '<!doctype html><meta charset="utf-8"><title>worksheet pdf harness</title><script type="module" src="/worksheet.js"></script>';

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

test('positions arithmetic operators beside the lower operand in worksheet PDFs', async ({ page }) => {
    await setupHarness(page);

    const calls = await page.evaluate(() => {
        const app = window.worksheetMaterial();
        const textCalls = [];
        const doc = {
            text: (...args) => textCalls.push(args),
            setFontSize: () => {},
            setTextColor: () => {},
            setDrawColor: () => {},
            setLineWidth: () => {},
            line: () => {},
        };

        app.drawPdfProblem(doc, { number: 12, a: 53, b: 67, operator: '+', operation: 'addition' }, 20, 40, 40, 42, 16, false);

        return textCalls.map(([text, x, y]) => ({ text, x, y }));
    });

    const operator = calls.find((call) => call.text === '+');
    const topOperand = calls.find((call) => call.text === '53');
    const lowerOperand = calls.find((call) => call.text === '67');
    const questionNumber = calls.find((call) => call.text === '12)');

    expect(operator.x).toBeGreaterThanOrEqual(questionNumber.x + 8);
    const operandMidpoint = (topOperand.y + lowerOperand.y) / 2;

    expect(operator.y).toBeGreaterThan(topOperand.y + 3);
    expect(operator.y).toBeLessThan(lowerOperand.y - 3);
    expect(Math.abs(operator.y - operandMidpoint)).toBeLessThanOrEqual(1.5);
});

test('keeps both compare operands apart on a five-column PDF sheet', async ({ page }) => {
    await setupHarness(page);

    const cells = await page.evaluate(() => {
        const app = window.worksheetMaterial();
        const problems = Array.from({ length: 25 }, (item, index) => ({
            number: index + 1,
            a: 70134 - (index * 91),
            b: 87751 + (index * 77),
            operation: 'compare',
            operator: '?',
            answer: '<',
            answer_length: 1,
        }));

        app.setData({
            config: { operations: ['compare'], problem_count: 25 },
            metadata: { operations: ['compare'], operation: 'compare' },
            problems,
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

        const cells = [];
        const drawCell = app.drawPdfProblem.bind(app);
        app.drawPdfProblem = (target, problem, x, y, w, h, font, answers) => {
            const first = texts.length;
            drawCell(target, problem, x, y, w, h, font, answers);
            cells.push({ number: problem.number, x, w, texts: texts.slice(first) });
        };

        app.drawWorksheetPdfProblems(doc, app.data.problems, {
            pageWidth: 210,
            pageHeight: 297,
            margin: 16,
            startY: 52,
        });

        return cells;
    });

    // jsPDF centres the operands on a point; Helvetica digits are 0.556 em wide,
    // so the printed box is the only way to see two numbers running together.
    const box = (call) => {
        const width = call.text.length * 0.556 * call.fontSize * (25.4 / 72);

        return { left: call.x - (width / 2), right: call.x + (width / 2) };
    };

    for (const cell of cells) {
        const operands = cell.texts.filter((call) => /^\d{2,}$/.test(call.text));

        expect(operands.length, `problem ${cell.number} prints both operands`).toBe(2);

        const [left, right] = operands.map(box);

        expect(
            right.left - left.right,
            `problem ${cell.number}: the operands must stay apart, not read as one number`,
        ).toBeGreaterThanOrEqual(2);
        expect(left.left, `problem ${cell.number}: the left operand stays in the cell`).toBeGreaterThanOrEqual(cell.x);
        expect(right.right, `problem ${cell.number}: the right operand stays in the cell`).toBeLessThanOrEqual(cell.x + cell.w);
    }
});

test('keeps the operator next to the column it applies to', async ({ page }) => {
    await setupHarness(page);

    const calls = await page.evaluate(() => {
        const app = window.worksheetMaterial();
        const textCalls = [];
        const lineCalls = [];
        let fontSize = 0;
        const doc = {
            text: (text, x, y, options) => textCalls.push({ text: String(text), x, y, align: options?.align || 'left', fontSize }),
            setFontSize: (size) => { fontSize = size; },
            setTextColor: () => {},
            setDrawColor: () => {},
            setLineWidth: () => {},
            line: (x1, y1, x2, y2) => lineCalls.push({ x1, y1, x2, y2 }),
        };

        app.drawPdfProblem(doc, { number: 3, a: 929, b: 150, operator: '-', operation: 'subtraction' }, 20, 40, 36, 30, 16, false);

        return { texts: textCalls, lines: lineCalls };
    });

    const PT_TO_MM = 25.4 / 72;
    const operator = calls.texts.find((call) => call.text === '-');
    const operand = calls.texts.find((call) => call.text === '150');
    const operandLeft = operand.x - (operand.text.length * 0.556 * operand.fontSize * PT_TO_MM);
    const operatorRight = operator.x + (0.556 * operator.fontSize * PT_TO_MM * 0.5);
    const rule = calls.lines[0];

    expect(
        operandLeft - operatorRight,
        'the operator reads with its operands, not stranded at the cell edge',
    ).toBeLessThanOrEqual(4);
    expect(operandLeft - operatorRight, 'the operator still clears the digits').toBeGreaterThanOrEqual(0.4);
    expect(rule.x1, 'the rule starts under the operator, not at the far edge').toBeGreaterThanOrEqual(operator.x - 4);
    expect(rule.x1, 'the rule still reaches under the operator').toBeLessThanOrEqual(operator.x);
});
