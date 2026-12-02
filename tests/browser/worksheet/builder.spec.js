import { expect, test } from '@playwright/test';

const CREATE_URL = '/uz/materials/worksheet/create';

const compare = (number, a, b) => ({
    number,
    a,
    b,
    operation: 'compare',
    operator: '?',
    answer: a < b ? '<' : (a > b ? '>' : '='),
    answer_length: 1,
});

const FIVE_DIGIT_SHEET = {
    config: { operations: ['compare', 'addition'], first_digits: 5, second_digits: 5, problem_count: 25 },
    metadata: { operations: ['compare', 'addition'], operation: 'mixed', topic: 'Five digit probe' },
    problems: [
        ...Array.from({ length: 13 }, (item, index) => ({
            number: index + 1,
            a: 77180 + index,
            b: 38500 + index,
            operation: 'addition',
            operator: '+',
            answer: String(115680 + (index * 2)),
            answer_length: 6,
        })),
        ...Array.from({ length: 12 }, (item, index) => compare(index + 14, 10627 + (index * 137), 82033 - (index * 211))),
    ],
};

async function openBuilder(page) {
    await page.goto(CREATE_URL, { waitUntil: 'domcontentloaded' });
    await page.waitForFunction(() => Boolean(window.Alpine) && typeof window.worksheetMaterial === 'function');

    return page.locator('.material-page');
}

test('five-digit compare problems stay inside their cards', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 1000 });
    await openBuilder(page);

    await page.evaluate((worksheet) => {
        const app = window.Alpine.$data(document.querySelector('.material-page'));
        app.mode = 'view';
        app.setData(worksheet);
    }, FIVE_DIGIT_SHEET);
    await page.locator('.worksheet-compare-shell').first().waitFor();

    // Element rects stop at the column edge, so overflowing digits are only
    // visible through a Range over the text itself.
    const overflow = await page.locator('.worksheet-problem').evaluateAll((cards) => cards.flatMap((card) => {
        const cardBox = card.getBoundingClientRect();
        const range = document.createRange();

        return [...card.querySelectorAll('*')]
            .filter((node) => node.getClientRects().length > 0 && node.children.length === 0 && node.textContent.trim() !== '')
            .map((node) => {
                range.selectNodeContents(node);

                return { node, rect: range.getBoundingClientRect() };
            })
            .filter(({ rect }) => rect.width > 0 && (rect.left < cardBox.left - 0.5 || rect.right > cardBox.right + 0.5))
            .map(({ node, rect }) => `${node.textContent.trim()}: ${Math.round(rect.left)}-${Math.round(rect.right)} outside ${Math.round(cardBox.left)}-${Math.round(cardBox.right)}`);
    }));

    expect(overflow, 'no operand may spill out of its card at five digits').toEqual([]);
});

test('the digit sliders stay available for fractions and stop at two', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 1000 });
    await openBuilder(page);

    const sliders = page.locator('.material-workspace-sidebar input[type="range"]');
    const digits = page.locator('.material-workspace-sidebar').getByText('Xonalar soni', { exact: true });

    await expect(digits, 'whole numbers use the digit sliders').toBeVisible();
    await expect(sliders.nth(0)).toHaveAttribute('max', '3');

    await page.locator('.material-operation-chip', { hasText: 'Kasrlar' }).click();

    await expect(
        page.locator('.material-workspace-sidebar').getByText('Maxraj xonalari soni', { exact: true }),
        'fractions size their denominators with the same control',
    ).toBeVisible();
    await expect(sliders.nth(0), 'a fraction denominator stops at two digits').toHaveAttribute('max', '2');
    await expect(sliders.nth(1)).toHaveAttribute('max', '2');

    const chosen = await page.evaluate(() => {
        const app = window.Alpine.$data(document.querySelector('.material-page'));

        return [app.form.first_digits, app.form.second_digits];
    });

    expect(chosen, 'fractions start at single-digit denominators').toEqual([1, 1]);
});

test('the generate button disables itself and spins while a sheet is being built', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 1000 });
    await openBuilder(page);

    const button = page.locator('.material-primary-submit');
    await expect(button).toBeEnabled();
    await expect(button.locator('.material-action__spinner')).toBeHidden();

    await page.evaluate(() => {
        window.Alpine.$data(document.querySelector('.material-page')).busy = true;
    });

    await expect(button, 'a second click must not queue a second sheet').toBeDisabled();
    await expect(button.locator('.material-action__spinner'), 'the button reports the work it started').toBeVisible();
    await expect(button).toHaveAttribute('aria-busy', 'true');
    await expect(button).toContainText('Yaratilmoqda');
});

test('fractions carry their own operations and never mix with whole numbers', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 1000 });
    await openBuilder(page);

    const chip = (label) => page.locator('.material-operation-chip', { hasText: label });
    const selected = async () => (await page.locator('.material-operation-chip[aria-pressed="true"]').allTextContents())
        .map((text) => text.replace(/\s+/g, ' ').trim());

    expect((await selected()).join(' '), 'addition is the default').toContain("Qo'shish");

    await chip('Kasrlar').click();
    expect(await selected(), 'the fraction domain keeps the operation already chosen').toEqual(["+ Qo'shish", '1/2 Kasrlar']);

    await chip("Ko'paytirish").click();
    expect(await selected(), 'fractions can be multiplied as well as added').toEqual(["+ Qo'shish", "× Ko'paytirish", '1/2 Kasrlar']);

    await chip("Qo'shish").click();
    expect(await selected(), 'dropping one operation leaves the rest of the fraction sheet').toEqual(["× Ko'paytirish", '1/2 Kasrlar']);

    await chip("Ko'paytirish").click();
    expect(await selected(), 'a fraction sheet needs at least one operation').toEqual(["× Ko'paytirish", '1/2 Kasrlar']);

    await chip('Taqqoslash').click();
    expect(await selected(), 'whole-number comparison cannot share a sheet with fractions').toEqual(["× Ko'paytirish", '<=> Taqqoslash']);

    const digits = await page.evaluate(() => {
        const app = window.Alpine.$data(document.querySelector('.material-page'));

        return [app.form.first_digits, app.form.second_digits, app.digitLimit()];
    });

    expect(digits, 'leaving the fraction domain restores the whole-number digit choice').toEqual([2, 2, 3]);
});
