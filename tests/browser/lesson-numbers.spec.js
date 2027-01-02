import { readFileSync } from 'node:fs';
import { expect, test } from '@playwright/test';
import { ORIGIN, answer, measureLesson } from '../../scripts/check-lesson.mjs';
import { viteTags } from './support/play-page.mjs';

const FIXTURE = JSON.parse(readFileSync(new URL('./support/lesson-numbers.fixture.json', import.meta.url), 'utf8'));
const SLIDE = { think: 2, rule: 5, mistake: 8, quiz: 9, cards: 11, sort: 12, practice: 13, finish: 14 };
const html = `<!doctype html><html lang="uz" class="lesson-page"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
${viteTags(FIXTURE.entries)}</head><body>${FIXTURE.numbers}</body></html>`;

async function open(page, number, size) {
    await page.setViewportSize({ width: size[0], height: size[1] });
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.route('**/*', answer(html));
    await page.goto(`${ORIGIN}/lesson#s=${number}`);
    await page.waitForSelector(`.ls-on[data-slide="${number}"]`);
    await page.evaluate(() => Promise.all([500, 700].map((weight) => document.fonts.load(`${weight} 20px Onest`))));
}

const fractions = (page, root) => page.evaluate((selector) => [...document.querySelectorAll(`${selector} .ls-frac`)].filter((node) => node.getClientRects().length > 0).map((node) => {
    const stack = node.querySelector('[data-top]');
    const box = stack.getBoundingClientRect();
    const around = node.closest('.ls-formula, .ls-options button, .ls-pair p, .ls-front, .ls-back, .ls-piece, .ls-card > .ls-strip, .ls-in, .ls-answer, .ls-card').getBoundingClientRect();

    return {
        said: node.textContent,
        size: parseFloat(getComputedStyle(stack).fontSize),
        beside: parseFloat(getComputedStyle(node.parentElement).fontSize),
        unit: node.closest('.ls-slide') ? node.closest('.ls-slide').getBoundingClientRect().width / 1600 : 0,
        bar: parseFloat(getComputedStyle(stack, '::before').borderBottomWidth),
        high: box.height,
        inside: box.top >= around.top && box.bottom <= around.bottom && box.left >= around.left && box.right <= around.right,
    };
}), root);

test('a lesson with fractions, units and large numbers fits at every size', async ({ browser }) => {
    const slides = [...FIXTURE.numbers.matchAll(/data-slide="(\d+)" data-kind="(\w+)"/g)].map(([, number, kind]) => `${kind}-${number}`);

    expect((await measureLesson(browser, { full: html, slides })).map((problem) => Object.values(problem).join(' '))).toEqual([]);
});

test('cards open in a lesson without a live scene, and a dead card is refused', async ({ browser, page }) => {
    await open(page, SLIDE.cards, [1600, 900]);
    const cards = page.locator('.ls-on [data-card]');
    await expect(page.locator('.ls-on .ls-shut')).toHaveCount(await cards.count());
    await cards.first().click();
    await expect(cards.first().locator('.ls-back')).toBeVisible();
    await page.keyboard.press('ArrowRight');
    await expect(cards.nth(1)).toHaveAttribute('aria-pressed', 'true');

    const dead = html.replace('</body>', '<script>new MutationObserver(() => document.querySelectorAll("[data-card]").forEach((card) => { card.disabled = true; })).observe(document.documentElement, { attributes: true });</script></body>');
    const problems = await measureLesson(browser, { full: dead, slides: Array.from({ length: 14 }, (_, index) => String(index + 1)) }, [[1600, 900]]);
    expect(problems.some(({ text }) => text.startsWith('the card does not open'))).toBe(true);
});

for (const size of [[1920, 1080], [1366, 768], [768, 1024], [740, 360], [360, 740]]) {
    test(`an answer never lies on its question, ${size.join('x')}`, async ({ page }) => {
        await open(page, SLIDE.cards, size);
        const cards = page.locator('.ls-on [data-card]');

        for (let card = 0; card < await cards.count(); card += 1) {
            await expect(cards.nth(card).locator('.ls-back')).toBeHidden();
            await page.keyboard.press('ArrowRight');
            expect(await cards.nth(card).evaluate((node) => {
                const ink = (place) => [...node.querySelectorAll(`${place}, ${place} *`)].filter((one) => [...one.childNodes].some((child) => child.nodeType === 3 && child.data.trim() !== '') || one.matches('[data-top]')).map((one) => [one.getBoundingClientRect(), one.matches('[data-top]') ? 0 : 0.18]).filter(([box]) => box.width > 1).map(([box, air]) => ({ left: box.left, right: box.right, top: box.top + box.height * air, bottom: box.bottom - box.height * air }));

                return ink('.ls-asked').some((a) => ink('.ls-back > b').some((b) => a.left < b.right - 1 && b.left < a.right - 1 && a.top < b.bottom - 1 && b.top < a.bottom - 1));
            })).toBe(false);
        }
    });
}

for (const [size, least] of [[[360, 740], () => 18], [[1600, 900], (unit) => 30 * unit], [[844, 340], () => 16]]) {
    test(`a fraction stands over its bar, readable and inside its box, ${size.join('x')}`, async ({ page }) => {
        for (const number of Object.values(SLIDE)) {
            await open(page, number, size);

            for (let press = 0; press < 12 && await page.locator('.ls-on .ls-later:not(.ls-say), .ls-on .ls-shut').count() > 0; press += 1) {
                await page.locator('[data-part="forward"]').click();
            }

            const found = await fractions(page, '.ls-on');
            expect(found.length, `slide ${number}`).toBeGreaterThan(0);

            for (const { said, size: digits, beside, unit, bar, high, inside } of found) {
                expect(said).toMatch(/^\d+\/\d+$/);
                expect(digits, `slide ${number}: ${said}`).toBeGreaterThanOrEqual(least(unit) - 0.1);
                expect(digits).toBeGreaterThanOrEqual(beside * 0.84);
                expect(bar).toBeGreaterThanOrEqual(1);
                expect(high).toBeGreaterThan(digits * 1.7);
                expect(inside, `slide ${number}: ${said} is cut`).toBe(true);
            }
        }
    });
}

test('options and cards keep one height beside a fraction', async ({ page }) => {
    for (const size of [[360, 740], [1600, 900]]) {
        for (const [number, selector] of [[SLIDE.quiz, '.ls-options button'], [SLIDE.cards, '.ls-flip']]) {
            await open(page, number, size);
            const heights = await page.locator(`.ls-on ${selector}`).evaluateAll((nodes) => nodes.map((node) => Math.round(node.getBoundingClientRect().height)));

            expect(new Set(heights).size, `${selector} at ${size[0]}: ${heights}`).toBe(1);
        }
    }
});

test('short sums with fractions stand on cards in two columns on a phone', async ({ page }) => {
    for (const size of [[320, 568], [360, 740], [390, 844]]) {
        await page.goto('about:blank');
        await open(page, SLIDE.cards, size);
        const lines = await page.locator('.ls-on .ls-front > span').evaluateAll((nodes) => nodes.map((node) => node.getBoundingClientRect().height / parseFloat(getComputedStyle(node).fontSize)));
        const places = await page.locator('.ls-on .ls-flip').evaluateAll((nodes) => nodes.map((node) => Math.round(node.getBoundingClientRect().left)));

        expect(new Set(places).size, `${size}`).toBe(2);
        expect(Math.max(...lines), `${size}`).toBeLessThan(2.4);

        for (const card of await page.locator('.ls-on [data-card]').all()) {
            await card.click();
        }

        const room = await page.locator('.ls-on .ls-back:visible').evaluateAll((nodes) => nodes.map((node) => {
            const [box, text] = [node.closest('.ls-flip').getBoundingClientRect(), document.createRange()];
            const parts = [...node.querySelectorAll('[data-top]')].map((part) => part.getBoundingClientRect());
            text.selectNodeContents(node);

            return Math.min(
                ...parts.flatMap((part) => [part.top - box.top - 3, box.bottom - part.bottom - 7]),
                ...[...parts, ...[...text.getClientRects()].filter(({ width }) => width > 1)].flatMap((part) => [part.left - box.left, box.right - part.right]),
            );
        }));
        expect(room.length, `${size}`).toBe(6);
        expect(Math.min(...room), `${size}`).toBeGreaterThan(2);
    }
});

test('words and a fraction on a card stand in one line', async ({ page }) => {
    await open(page, SLIDE.cards, [1600, 900]);
    const card = page.locator('.ls-on [data-card="1"] .ls-front > span');

    expect((await card.boundingBox()).height).toBeLessThan(await card.evaluate((node) => parseFloat(getComputedStyle(node).fontSize) * 2.4));
});

test('a screen reader hears a fraction once', async ({ page }) => {
    await open(page, SLIDE.quiz, [1366, 768]);
    await expect(page.locator('.ls-on [data-option="0"]')).toMatchAriaSnapshot('- button "A 8/22"');
    await page.locator('.ls-on [data-option="0"]').click();
    await expect(page.locator('[data-part="said"]')).toContainText("11/11 bitta butun, 22/22 ham: pasti qo'shilmaydi.");
});

test('the overview draws the title of a slide like the slide', async ({ page }) => {
    await open(page, 1, [1366, 768]);
    await page.locator('[data-part="grid"]').click();

    await expect(page.locator('.lesson-tiles button').nth(0)).toContainText('48\u202f000 ta mix');
    const fraction = await page.locator('.lesson-tiles .ls-frac').first().evaluate((node) => ({ said: node.textContent, high: node.getBoundingClientRect().height, size: parseFloat(getComputedStyle(node).fontSize) }));
    expect(fraction.said).toBe('5/11');
    expect(fraction.high).toBeGreaterThan(fraction.size * 1.7);
});

test('slides and the plan keep the fractions on paper', async ({ page }) => {
    await open(page, 1, [1366, 768]);
    await page.emulateMedia({ media: 'print' });
    expect((await fractions(page, '.lesson-slides')).every(({ high, size, inside }) => high > size * 1.7 && inside)).toBe(true);
    await page.evaluate(() => {
        document.documentElement.dataset.print = 'plan';
    });

    const plan = await page.locator('.lesson-plan .ls-frac').evaluateAll((nodes) => nodes.map((node) => [parseFloat(getComputedStyle(node).fontSize) / parseFloat(getComputedStyle(node.parentElement).fontSize), node.getBoundingClientRect().height]));
    expect(plan.length).toBeGreaterThan(20);
    plan.forEach(([share, high]) => {
        expect(share).toBeCloseTo(0.85, 2);
        expect(high).toBeGreaterThan(10);
    });
    await expect(page.locator('.lesson-plan')).toContainText('60\u202f000 : 2');
});
