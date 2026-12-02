import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const WORKSHEET_SCRIPT = path.resolve(HERE, '../../resources/js/materials/worksheet.js');
const UTILS_SCRIPT = path.resolve(HERE, '../../resources/js/materials/utils.js');
const MATERIALS_CSS = path.resolve(HERE, '../../resources/css/materials.css');

const ORIGIN = 'https://worksheet-fraction-harness.test';
const HARNESS_HTML = `
    <!doctype html>
    <meta charset="utf-8">
    <title>worksheet fraction harness</title>
    <link rel="stylesheet" href="/materials.css">
    <style>
        .p-3 { padding: 0.75rem; }
        .mx-auto { margin-left: auto; margin-right: auto; }
        .border { border: 1px solid #e5e7eb; }
        .rounded-lg { border-radius: 0.5rem; }
        .font-mono { font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; }
        .font-bold { font-weight: 700; }
        .text-gray-950 { color: #030712; }
        .text-brand-600 { color: #465fff; }
    </style>
    <script type="module" src="/worksheet.js"></script>
`;

async function setupHarness(page) {
    await page.context().route(`${ORIGIN}/**`, (route) => {
        const { pathname } = new URL(route.request().url());

        if (pathname === '/') {
            return route.fulfill({ contentType: 'text/html', body: HARNESS_HTML });
        }

        if (pathname === '/worksheet.js') {
            return route.fulfill({ contentType: 'text/javascript', path: WORKSHEET_SCRIPT });
        }

        if (pathname === '/materials.css') {
            return route.fulfill({ contentType: 'text/css', path: MATERIALS_CSS });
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

test('accepts equivalent reduced fraction answers', async ({ page }) => {
    await setupHarness(page);

    const state = await page.evaluate(() => {
        const app = window.worksheetMaterial();
        const problem = {
            number: 1,
            operation: 'fraction',
            operator: '+',
            a: '1/4',
            b: '1/4',
            fractions: {
                left: { numerator: 1, denominator: 4 },
                right: { numerator: 1, denominator: 4 },
                answer: { numerator: 1, denominator: 2 },
            },
            answer: '1/2',
            answer_length: 3,
        };

        app.answerInputs = { 1: '2/4' };
        app.answerStates = {};
        app.evaluateAnswer(problem, { force: true });

        return app.answerStates['1'];
    });

    expect(state).toBe('correct');
});

test('splits a pasted fraction across the numerator and denominator fields', async ({ page }) => {
    await setupHarness(page);

    const entered = await page.evaluate(() => {
        const app = window.worksheetMaterial();
        const problem = {
            number: 1,
            operation: 'fraction',
            operator: '+',
            fractions: { answer: { numerator: 1, denominator: 2 } },
            answer: '1/2',
            answer_length: 3,
        };

        document.body.innerHTML = '<div class="worksheet-fraction-entry">'
            + '<input class="worksheet-fraction-input--numerator">'
            + '<input class="worksheet-fraction-input--denominator">'
            + '</div>';
        const numerator = document.querySelector('.worksheet-fraction-input--numerator');
        numerator.value = ' 2 / 4 ';
        app.updateFractionPart(problem, 'numerator', { target: numerator });

        return {
            parts: app.answerParts['1'],
            value: app.answerInputs['1'],
            field: numerator.value,
            focused: document.activeElement?.className,
        };
    });

    expect(entered.parts).toEqual({ numerator: '2', denominator: '4' });
    expect(entered.value).toBe('2/4');
    expect(entered.field).toBe('2');
    expect(entered.focused).toBe('worksheet-fraction-input--denominator');
});

test('accepts a whole-number answer with an empty denominator', async ({ page }) => {
    await setupHarness(page);

    const state = await page.evaluate(() => {
        const app = window.worksheetMaterial();
        const problem = {
            number: 3,
            operation: 'fraction',
            operator: '+',
            a: '1/2',
            b: '1/2',
            fractions: {
                left: { numerator: 1, denominator: 2 },
                right: { numerator: 1, denominator: 2 },
                answer: { numerator: 1, denominator: 1 },
            },
            answer: '1',
            answer_length: 1,
        };

        app.setFractionParts(problem, { numerator: '1', denominator: '' });
        app.evaluateAnswer(problem, { force: true });

        return { state: app.answerStates['3'], stacks: app.fractionAnswerStacks(problem) };
    });

    expect(state).toEqual({ state: 'correct', stacks: false });
});

test('keeps sample worksheet fraction answers reduced and consistent', async ({ page }) => {
    await setupHarness(page);

    const answers = await page.evaluate(() => {
        const app = window.worksheetMaterial();
        const samples = [
            [{ numerator: 1, denominator: 2 }, '+', { numerator: 3, denominator: 5 }, '11/10'],
            [{ numerator: 1, denominator: 2 }, '-', { numerator: 5, denominator: 11 }, '1/22'],
            [{ numerator: 1, denominator: 4 }, '+', { numerator: 2, denominator: 3 }, '11/12'],
            [{ numerator: 1, denominator: 9 }, '-', { numerator: 1, denominator: 8 }, '-1/72'],
            [{ numerator: 3, denominator: 4 }, '+', { numerator: 7, denominator: 10 }, '29/20'],
            [{ numerator: 4, denominator: 5 }, '-', { numerator: 2, denominator: 3 }, '2/15'],
            [{ numerator: 1, denominator: 4 }, '+', { numerator: 1, denominator: 9 }, '13/36'],
            [{ numerator: 5, denominator: 7 }, '-', { numerator: 10, denominator: 11 }, '-15/77'],
        ];

        return samples.map(([left, operator, right, answer], index) => app.problemAnswer({
            number: index + 9,
            operation: 'fraction',
            operator,
            a: `${left.numerator}/${left.denominator}`,
            b: `${right.numerator}/${right.denominator}`,
            fractions: {
                left,
                right,
                answer: app.parseFractionInput(answer),
            },
            answer,
            answer_length: answer.length,
        }));
    });

    expect(answers).toEqual(['11/10', '1/22', '11/12', '-1/72', '29/20', '2/15', '13/36', '-15/77']);
});

// Both answer surfaces the card renders; the entry also carries `worksheet-answer-entry`.
const ANSWER_SURFACES = {
    'answer blank': '<span class="worksheet-fraction worksheet-fraction--blank">'
        + '<span class="worksheet-fraction-num"></span>'
        + '<span class="worksheet-fraction-bar"></span>'
        + '<span class="worksheet-fraction-den"></span>'
        + '</span>',
    'answer entry': '<div class="worksheet-answer-entry worksheet-fraction-entry">'
        + '<span class="worksheet-fraction">'
        + '<input type="text" class="worksheet-answer-input worksheet-fraction-input worksheet-fraction-input--numerator" maxlength="3" value="11">'
        + '<span class="worksheet-fraction-bar"></span>'
        + '<input type="text" class="worksheet-answer-input worksheet-fraction-input worksheet-fraction-input--denominator" maxlength="2" value="12">'
        + '</span>'
        + '<span class="worksheet-answer-feedback is-correct">Correct</span>'
        + '</div>',
};

test('keeps fraction preview expressions aligned inside their problem cards across viewports', async ({ page }) => {
    await setupHarness(page);

    for (const [surface, answerMarkup] of Object.entries(ANSWER_SURFACES)) {
    for (const scenario of [
        { width: 794, cols: 4, font: 20 },
        { width: 520, cols: 2, font: 18 },
        { width: 360, cols: 1, font: 17 },
    ]) {
        await page.setViewportSize({ width: scenario.width + 40, height: 500 });
        await page.setContent(`${HARNESS_HTML}
            <main class="worksheet-a4-page" style="width: ${scenario.width}px; min-height: auto; aspect-ratio: auto; --worksheet-cols: ${scenario.cols}; --worksheet-font: ${scenario.font}px; --worksheet-gap: 14px; --worksheet-problem-height: 132px; --worksheet-answer-width: 7;">
                <section class="worksheet-a4-grid">
                    <article class="worksheet-problem worksheet-problem--fraction rounded-lg border p-3">
                        <div class="worksheet-problem-index">12)</div>
                        <div class="worksheet-fraction-expression mx-auto font-mono font-bold text-gray-950">
                            <span class="worksheet-fraction"><span class="worksheet-fraction-num">10</span><span class="worksheet-fraction-bar"></span><span class="worksheet-fraction-den">11</span></span>
                            <span class="worksheet-fraction-operator text-brand-600">+</span>
                            <span class="worksheet-fraction"><span class="worksheet-fraction-num">4</span><span class="worksheet-fraction-bar"></span><span class="worksheet-fraction-den">5</span></span>
                            <span class="worksheet-fraction-equals">=</span>
                            ${answerMarkup}
                        </div>
                    </article>
                </section>
            </main>`);

        const layout = await page.locator('.worksheet-problem').evaluate((card) => {
            const cardBox = card.getBoundingClientRect();
            const expression = card.querySelector('.worksheet-fraction-expression');
            const expressionBox = expression.getBoundingClientRect();
            const equalsBox = card.querySelector('.worksheet-fraction-equals').getBoundingClientRect();
            const answerBox = card.querySelector('.worksheet-fraction--blank, .worksheet-fraction-entry .worksheet-fraction').getBoundingClientRect();
            const offenders = [...card.querySelectorAll('.worksheet-fraction-expression *, .worksheet-fraction-expression > *')]
                .filter((node) => node.getClientRects().length > 0)
                .map((node) => {
                    const box = node.getBoundingClientRect();

                    return {
                        text: node.textContent?.trim() || node.className,
                        left: box.left,
                        right: box.right,
                        top: box.top,
                        bottom: box.bottom,
                    };
                })
                .filter((box) => box.left < cardBox.left || box.right > cardBox.right || box.top < cardBox.top || box.bottom > cardBox.bottom);

            return {
                card: { left: cardBox.left, right: cardBox.right },
                expression: { left: expressionBox.left, right: expressionBox.right },
                equalsRight: equalsBox.right,
                equalsCenterY: equalsBox.top + (equalsBox.height / 2),
                answerLeft: answerBox.left,
                answerCenterY: answerBox.top + (answerBox.height / 2),
                offenders,
            };
        });

        const where = `${scenario.width}px ${surface}`;

        expect(layout.offenders, `${where} overflow`).toEqual([]);
        expect(layout.expression.left - layout.card.left, `${where} left gap`).toBeLessThanOrEqual(24);
        expect(layout.expression.right, `${where} expression right`).toBeLessThanOrEqual(layout.card.right);
        expect(layout.answerLeft, `${where} answer after equals`).toBeGreaterThanOrEqual(layout.equalsRight - 1);
        expect(Math.abs(layout.answerCenterY - layout.equalsCenterY), `${where} answer baseline`).toBeLessThanOrEqual(4);
    }
    }
});
