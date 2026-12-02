import { expect, test } from '@playwright/test';

const CREATE_URL = '/uz/materials/worksheet/create';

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

const WORKSHEET = {
    config: { operations: ['addition', 'fraction'], first_digits: 2, second_digits: 2, problem_count: 12 },
    metadata: { operations: ['addition', 'fraction'], operation: 'mixed', topic: 'Fraction layout probe' },
    problems: [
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
    ],
};

async function openPreview(page) {
    await page.goto(CREATE_URL, { waitUntil: 'domcontentloaded' });
    await page.waitForFunction(() => Boolean(window.Alpine) && typeof window.worksheetMaterial === 'function');

    await page.evaluate((worksheet) => {
        const app = window.Alpine.$data(document.querySelector('.material-page'));
        app.mode = 'view';
        app.setData(worksheet);
    }, WORKSHEET);

    await page.locator('.worksheet-problem--fraction').first().waitFor();
}

const cardGeometry = (card) => {
    const cardBox = card.getBoundingClientRect();
    const style = window.getComputedStyle(card);
    const contentLeft = cardBox.left + parseFloat(style.paddingLeft);
    const box = (node) => {
        const rect = node.getBoundingClientRect();

        return {
            left: rect.left,
            right: rect.right,
            top: rect.top,
            bottom: rect.bottom,
            centerY: rect.top + (rect.height / 2),
        };
    };
    const expression = box(card.querySelector('.worksheet-fraction-expression'));
    const equals = box(card.querySelector('.worksheet-fraction-equals'));
    const answerNode = [...card.querySelectorAll('.worksheet-fraction-entry .worksheet-fraction, .worksheet-fraction--blank, .worksheet-fraction-answer')]
        .find((node) => node.getClientRects().length > 0);
    const overflow = [...card.querySelectorAll('*')]
        .filter((node) => node.getClientRects().length > 0)
        .map((node) => ({ node, rect: node.getBoundingClientRect() }))
        .filter(({ rect }) => rect.left < cardBox.left - 0.5
            || rect.right > cardBox.right + 0.5
            || rect.top < cardBox.top - 0.5
            || rect.bottom > cardBox.bottom + 0.5)
        .map(({ node, rect }) => `${node.className || node.tagName} [${Math.round(rect.left)},${Math.round(rect.right)}]x[${Math.round(rect.top)},${Math.round(rect.bottom)}]`);

    const rowParts = [
        ['left fraction', card.querySelectorAll('.worksheet-fraction-expression > .worksheet-fraction')[0]],
        ['operator', card.querySelector('.worksheet-fraction-operator')],
        ['right fraction', card.querySelectorAll('.worksheet-fraction-expression > .worksheet-fraction')[1]],
        ['equals', card.querySelector('.worksheet-fraction-equals')],
        ['answer', answerNode],
    ].filter(([, node]) => node && node.getClientRects().length > 0)
        .map(([name, node]) => ({ name, ...box(node) }));

    return {
        card: { left: cardBox.left, right: cardBox.right, contentLeft },
        expression,
        fractionHeight: card.querySelector('.worksheet-fraction').getBoundingClientRect().height,
        equals,
        answer: box(answerNode),
        answerClass: String(answerNode.className),
        topGap: expression.top - cardBox.top,
        rowParts,
        overflow,
    };
};

for (const view of [
    { name: 'desktop', width: 1280, height: 900, sheet: 794 },
    { name: 'tablet', width: 606, height: 900, sheet: 520 },
    { name: 'mobile', width: 443, height: 900, sheet: 360 },
]) {
    test(`${view.name}: a fraction problem starts at the card edge and keeps the answer on the "=" row`, async ({ page }) => {
        await page.setViewportSize({ width: view.width, height: view.height });
        await openPreview(page);

        const sheet = await page.locator('.worksheet-a4-page').evaluate((node) => Math.round(node.getBoundingClientRect().width));
        const layout = await page.locator('.worksheet-problem--fraction').nth(4).evaluate(cardGeometry);
        const where = `${view.name} (${sheet}px sheet)`;

        expect(sheet, `${where}: the sheet renders at the reviewed width`).toBeGreaterThanOrEqual(view.sheet - 6);
        expect(sheet, `${where}: the sheet renders at the reviewed width`).toBeLessThanOrEqual(view.sheet + 6);
        expect(layout.overflow, `${where}: nothing may leave the card`).toEqual([]);
        expect(
            layout.expression.left - layout.card.contentLeft,
            `${where}: the expression starts at the card's content edge`,
        ).toBeLessThanOrEqual(12);
        expect(
            layout.answer.left,
            `${where}: the answer sits after "=", not under it (${layout.answerClass})`,
        ).toBeGreaterThanOrEqual(layout.equals.right - 1);
        expect(
            Math.abs(layout.answer.centerY - layout.equals.centerY),
            `${where}: the answer shares the "=" row`,
        ).toBeLessThanOrEqual(6);
        expect(layout.topGap, `${where}: no dead space above the expression`).toBeLessThanOrEqual(44);
        expect(
            layout.rowParts.map((part) => part.name),
            `${where}: the whole expression is on the row — left fraction, operator, right fraction, "=" and the answer`,
        ).toEqual(['left fraction', 'operator', 'right fraction', 'equals', 'answer']);
        expect(
            layout.rowParts
                .filter((part) => Math.abs(part.centerY - layout.equals.centerY) > 8)
                .map((part) => `${part.name} ${Math.round(part.centerY - layout.equals.centerY)}px off`),
            `${where}: nothing may drop to a second line — every part shares the "=" row`,
        ).toEqual([]);
    });
}

test('the answer is written as a stacked fraction: numerator over a bar over denominator', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 900 });
    await openPreview(page);

    const card = page.locator('.worksheet-problem--fraction').nth(4);
    await expect(card.locator('.worksheet-fraction-num').first()).toHaveText('2');

    const numerator = card.locator('.worksheet-fraction-input--numerator');
    const denominator = card.locator('.worksheet-fraction-input--denominator');

    await expect(numerator, 'the answer has its own numerator field').toBeVisible();
    await expect(denominator, 'the answer has its own denominator field').toBeVisible();

    await numerator.fill('11');
    await denominator.fill('12');
    await denominator.blur();

    const stack = await card.evaluate((node) => {
        const rect = (selector) => node.querySelector(selector).getBoundingClientRect();
        const top = rect('.worksheet-fraction-input--numerator');
        const bar = rect('.worksheet-fraction-entry .worksheet-fraction-bar');
        const bottom = rect('.worksheet-fraction-input--denominator');
        const equals = rect('.worksheet-fraction-equals');
        const cardBox = node.getBoundingClientRect();

        return {
            numeratorAboveBar: top.bottom <= bar.top + 1,
            denominatorBelowBar: bottom.top >= bar.bottom - 1,
            centred: Math.abs((top.left + top.right) / 2 - ((bottom.left + bottom.right) / 2)) <= 1,
            afterEquals: top.left >= equals.right - 1,
            insideCard: top.top >= cardBox.top && bottom.bottom <= cardBox.bottom && bar.right <= cardBox.right,
        };
    });

    expect(stack, 'the answer stacks like the problem fractions, on the "=" row').toEqual({
        numeratorAboveBar: true,
        denominatorBelowBar: true,
        centred: true,
        afterEquals: true,
        insideCard: true,
    });
    await expect(card.locator('.worksheet-answer-feedback')).toHaveClass(/is-correct/);
});

test('three fraction problems share a row on the 794px sheet, two on the 520px sheet', async ({ page }) => {
    for (const view of [{ width: 1280, sheet: 794, perRow: 3 }, { width: 606, sheet: 520, perRow: 2 }]) {
        await page.setViewportSize({ width: view.width, height: 900 });
        await openPreview(page);

        const perRow = await page.locator('.worksheet-problem--fraction').evaluateAll((cards) => {
            const rows = new Map();
            cards.forEach((card) => {
                const top = Math.round(card.getBoundingClientRect().top);
                rows.set(top, (rows.get(top) || 0) + 1);
            });

            return Math.max(...rows.values());
        });

        expect(perRow, `${view.sheet}px sheet: fraction cards per row`).toBe(view.perRow);
    }
});

test('the fraction expression is centred in its card and the answer fields carry no fill', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 900 });
    await openPreview(page);

    const measured = await page.locator('.worksheet-problem--fraction').evaluateAll((cards) => cards.map((node) => {
        const cardBox = node.getBoundingClientRect();
        const index = node.querySelector('.worksheet-problem-index').getBoundingClientRect();
        const expression = node.querySelector('.worksheet-fraction-expression').getBoundingClientRect();

        return {
            number: node.querySelector('.worksheet-problem-index').textContent.trim(),
            topGap: Math.round(index.top - cardBox.top),
            bottomGap: Math.round(cardBox.bottom - expression.bottom),
        };
    }));
    const offCentre = measured.filter((card) => Math.abs(card.topGap - card.bottomGap) > 6);
    const fill = await page.locator('.worksheet-fraction-input').first()
        .evaluate((input) => window.getComputedStyle(input).backgroundColor);

    expect(
        offCentre,
        'every example must sit in the middle of its card, including cards stretched by a taller neighbour',
    ).toEqual([]);
    expect(fill, 'the answer field must not be tinted').toBe('rgba(0, 0, 0, 0)');
});

test('a wrong denominator stays wrong, the exact answer reads correct, and neither is clipped', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 900 });
    await openPreview(page);

    const card = page.locator('.worksheet-problem--fraction').nth(4);
    const numerator = card.locator('.worksheet-fraction-input--numerator');
    const denominator = card.locator('.worksheet-fraction-input--denominator');

    await numerator.fill('11');
    await denominator.fill('1');
    await denominator.blur();
    await expect(card.locator('.worksheet-answer-feedback')).toHaveClass(/is-incorrect/);

    await denominator.fill('12');
    await denominator.blur();
    await expect(card.locator('.worksheet-answer-feedback')).toHaveClass(/is-correct/);

    const typed = await card.evaluate((node) => [...node.querySelectorAll('.worksheet-answer-input')]
        .map((input) => ({ value: input.value, overflow: input.scrollWidth - input.clientWidth })));

    expect(typed.map((input) => input.value), 'both fields keep every digit of 11/12').toEqual(['11', '12']);
    expect(
        Math.max(...typed.map((input) => input.overflow)),
        `neither field may clip its digits (${JSON.stringify(typed)})`,
    ).toBeLessThanOrEqual(1);
});

test('an equivalent fraction is accepted and the integer layout is unchanged', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 900 });
    await openPreview(page);

    const fractionCard = page.locator('.worksheet-problem--fraction').nth(2);
    await fractionCard.locator('.worksheet-fraction-input--numerator').fill('28');
    await fractionCard.locator('.worksheet-fraction-input--denominator').fill('30');
    await fractionCard.locator('.worksheet-fraction-input--denominator').blur();
    await expect(fractionCard.locator('.worksheet-answer-feedback')).toHaveClass(/is-correct/);

    const integerLayout = await page.locator('.worksheet-problem:not(.worksheet-problem--fraction)').first().evaluate((card) => {
        const cardBox = card.getBoundingClientRect();
        const rect = (selector) => card.querySelector(selector).getBoundingClientRect();
        const top = rect('.worksheet-number-top');
        const bottom = rect('.worksheet-number-bottom');
        const line = rect('.worksheet-line');
        const entry = rect('.worksheet-answer-entry');
        const overflow = [...card.querySelectorAll('*')]
            .filter((node) => node.getClientRects().length > 0)
            .map((node) => node.getBoundingClientRect())
            .filter((box) => box.left < cardBox.left - 0.5 || box.right > cardBox.right + 0.5
                || box.top < cardBox.top - 0.5 || box.bottom > cardBox.bottom + 0.5)
            .length;

        return {
            stacked: bottom.top > top.top,
            lineBelowOperands: line.top >= bottom.bottom - 1,
            entryBelowLine: entry.top >= line.bottom - 1,
            rightAligned: Math.abs(entry.right - top.right) <= 2,
            overflow,
        };
    });

    expect(integerLayout, 'the integer vertical layout stays stacked, ruled and right-aligned').toEqual({
        stacked: true,
        lineBelowOperands: true,
        entryBelowLine: true,
        rightAligned: true,
        overflow: 0,
    });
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

const TWO_DIGIT_WORKSHEET = {
    config: { operations: ['fraction', 'addition', 'subtraction', 'multiplication', 'division'], first_digits: 2, second_digits: 2, problem_count: 12 },
    metadata: { operations: ['fraction', 'addition', 'subtraction', 'multiplication', 'division'], operation: 'fraction', topic: 'Two digit fraction probe' },
    problems: [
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
    ],
};

for (const view of [
    { name: 'desktop', width: 1280, height: 900 },
    { name: 'tablet', width: 606, height: 900 },
    { name: 'mobile', width: 443, height: 900 },
]) {
    test(`${view.name}: two-digit fraction problems and their answers stay inside the card`, async ({ page }) => {
        await page.setViewportSize({ width: view.width, height: view.height });
        await page.goto(CREATE_URL, { waitUntil: 'domcontentloaded' });
        await page.waitForFunction(() => Boolean(window.Alpine) && typeof window.worksheetMaterial === 'function');
        await page.evaluate((worksheet) => {
            const app = window.Alpine.$data(document.querySelector('.material-page'));
            app.mode = 'view';
            app.setData(worksheet);
        }, TWO_DIGIT_WORKSHEET);
        await page.locator('.worksheet-problem--fraction').first().waitFor();

        const cards = await page.locator('.worksheet-problem--fraction').evaluateAll((nodes) => nodes.map((card) => {
            const cardBox = card.getBoundingClientRect();
            const range = document.createRange();
            const spill = [...card.querySelectorAll('*')]
                .filter((node) => node.getClientRects().length > 0)
                .map((node) => {
                    if (node.children.length === 0 && node.textContent.trim() !== '') {
                        range.selectNodeContents(node);

                        return { node, rect: range.getBoundingClientRect() };
                    }

                    return { node, rect: node.getBoundingClientRect() };
                })
                .filter(({ rect }) => rect.width > 0
                    && (rect.left < cardBox.left - 0.5 || rect.right > cardBox.right + 0.5
                        || rect.top < cardBox.top - 0.5 || rect.bottom > cardBox.bottom + 0.5))
                .map(({ node, rect }) => `${node.className || node.tagName}: ${node.textContent.trim()} [${Math.round(rect.left)},${Math.round(rect.right)}]`);
            const equals = card.querySelector('.worksheet-fraction-equals').getBoundingClientRect();
            const answer = card.querySelector('.worksheet-fraction-entry .worksheet-fraction').getBoundingClientRect();

            return {
                number: card.querySelector('.worksheet-problem-index').textContent.trim(),
                spill,
                afterEquals: answer.left >= equals.right - 1,
                sameRow: Math.abs((answer.top + (answer.height / 2)) - (equals.top + (equals.height / 2))) <= 6,
            };
        }));

        expect(cards.length, 'every fraction problem is rendered').toBe(12);
        expect(
            cards.filter((card) => card.spill.length > 0).map((card) => `${card.number} ${card.spill.join(' | ')}`),
            `${view.name}: no two-digit fraction may leave its card`,
        ).toEqual([]);
        expect(
            cards.filter((card) => !card.afterEquals || !card.sameRow).map((card) => card.number),
            `${view.name}: the answer stays on the "=" row`,
        ).toEqual([]);
    });
}

test('a five-digit fraction answer can be typed in full', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 900 });
    await page.goto(CREATE_URL, { waitUntil: 'domcontentloaded' });
    await page.waitForFunction(() => Boolean(window.Alpine) && typeof window.worksheetMaterial === 'function');
    await page.evaluate((worksheet) => {
        const app = window.Alpine.$data(document.querySelector('.material-page'));
        app.mode = 'view';
        app.setData(worksheet);
    }, TWO_DIGIT_WORKSHEET);
    await page.locator('.worksheet-problem--fraction').first().waitFor();

    const card = page.locator('.worksheet-problem--fraction').first();
    const numerator = card.locator('.worksheet-fraction-input--numerator');
    const denominator = card.locator('.worksheet-fraction-input--denominator');

    await numerator.fill('18911');
    await denominator.fill('9702');
    await denominator.blur();

    const typed = await card.evaluate((node) => [...node.querySelectorAll('.worksheet-answer-input')]
        .map((input) => ({ value: input.value, overflow: input.scrollWidth - input.clientWidth })));

    expect(typed.map((input) => input.value), 'both fields keep every digit of 18911/9702').toEqual(['18911', '9702']);
    expect(
        Math.max(...typed.map((input) => input.overflow)),
        `neither field may clip a five-digit answer (${JSON.stringify(typed)})`,
    ).toBeLessThanOrEqual(1);
    await expect(card.locator('.worksheet-answer-feedback')).toHaveClass(/is-correct/);
});
