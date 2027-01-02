import { readFileSync } from 'node:fs';
import { expect, test } from '@playwright/test';
import { ORIGIN, answer } from '../../scripts/check-lesson.mjs';
import { viteTags } from './support/play-page.mjs';

const FIXTURE = JSON.parse(readFileSync(new URL('./support/lesson-present.fixture.json', import.meta.url), 'utf8'));
const LESSONS = ['sums', 'words', 'scenes'];
const PHONES = [[390, 844], [360, 740]];
const TABLET = [768, 1024];
const WIDE = [1600, 900];
const LARGEST = 1.35;
const EMPTY = 0.15;

const html = (name, change = (markup) => markup) => `<!doctype html><html lang="uz" class="lesson-page"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
${viteTags(FIXTURE.entries)}</head><body>${change(FIXTURE[name])}${FIXTURE.notice}</body></html>`;

async function open(page, name, { size = WIDE, number = 1, motion = 'reduce', change } = {}) {
    await page.setViewportSize({ width: size[0], height: size[1] });
    await page.emulateMedia({ reducedMotion: motion });
    await page.addInitScript(() => localStorage.setItem('edugames:cookie-consent', JSON.stringify({ version: '9999', analytics: false })));
    await page.route('**/*', answer(html(name, change)));
    await page.goto('about:blank');
    await page.goto(`${ORIGIN}/lesson#s=${number}`);
    await page.waitForSelector(`.ls-on[data-slide="${number}"]`);
    await page.evaluate(() => document.fonts.ready);
    await settle(page);
}

const settle = (page) => page.evaluate(() => new Promise((resolve) => {
    requestAnimationFrame(() => requestAnimationFrame(resolve));
}));
const current = (page, selector) => page.locator(`.ls-on ${selector}`);
const count = (page) => page.locator('.lesson-slides > [data-slide]').count();
const at = (page) => page.locator('[data-part="count"]').textContent();
const next = (page) => page.locator('[data-part="forward"]').evaluate((button) => button.click());
const go = async (page, number) => {
    await page.evaluate((target) => {
        location.hash = `#s=${target}`;
    }, number);
    await page.waitForSelector(`.ls-on[data-slide="${number}"]`);
};
const grown = (page) => current(page, '.ls-panel').evaluate((panel) => panel.style.getPropertyValue('--grow'));
const middle = async (locator) => {
    const box = await locator.boundingBox();

    return [box.x + box.width / 2, box.y + box.height / 2];
};

async function everyState(page, look) {
    const slide = await at(page);
    await look();

    for (const key of await current(page, '.ls-screen-only [data-piece]').evaluateAll((nodes) => nodes.sort((a, b) => (a.dataset.to ?? 0) - (b.dataset.to ?? 0) || a.dataset.piece - b.dataset.piece).map((node) => Number(node.dataset.piece)))) {
        await current(page, `.ls-screen-only [data-piece="${key}"]`).evaluate((node) => {
            const root = node.closest('[data-sort]');
            const place = root.dataset.sort === 'baskets' ? node.dataset.to : node.dataset.piece;
            node.click();
            root.querySelector(`[data-place="${place}"]`)?.click();
        });
        expect(await at(page)).toBe(slide);
        await look();
    }

    for (let press = 0; press < 48 && await current(page, ':is(.ls-later:not(.ls-say), .ls-shut)').count() > 0; press += 1) {
        await next(page);
        expect(await at(page)).toBe(slide);
        await look();
    }
}

test('the steps stand on one track and a closed step is a pale bar', async ({ page }) => {
    const track = () => current(page, '.ls-steps').evaluate((list) => [...list.children].map((step) => {
        const [line, bar, box] = [getComputedStyle(step, '::before'), getComputedStyle(step, '::after'), step.getBoundingClientRect()];

        return {
            top: box.top + parseFloat(line.top),
            bottom: box.bottom - parseFloat(line.bottom),
            x: box.left + parseFloat(line.left),
            thick: parseFloat(line.width),
            bar: bar.content === 'none' ? 0 : parseFloat(bar.width),
            pale: bar.backgroundColor,
            words: getComputedStyle(step.querySelector('span')).visibility,
            ring: getComputedStyle(step.querySelector('i')).visibility,
        };
    }));

    for (const size of [WIDE, TABLET, PHONES[1]]) {
        await open(page, 'sums', { size, number: 6 });
        const closed = await track();
        expect(closed).toHaveLength(3);
        closed.forEach((step, index) => {
            expect(step).toMatchObject({ words: 'hidden', ring: 'visible', pale: 'rgb(227, 232, 251)' });
            expect(step.bar).toBeGreaterThan(80);
            expect(step.x).toBeCloseTo(closed[0].x, 1);
            expect(step.thick).toBeGreaterThan(1);

            if (index > 0) {
                expect(Math.abs(step.top - closed[index - 1].bottom)).toBeLessThanOrEqual(1);
            }
        });
        const places = await current(page, '[data-step]').evaluateAll((nodes) => nodes.map((node) => node.getBoundingClientRect().top));
        await next(page);
        expect(await track()).toMatchObject([{ words: 'visible', bar: 0 }, { words: 'hidden' }, { words: 'hidden' }]);
        await expect(current(page, '.ls-now')).toHaveCount(1);
        expect(await current(page, '[data-step]').evaluateAll((nodes) => nodes.map((node) => node.getBoundingClientRect().top))).toEqual(places);
    }
});

for (const size of PHONES) {
    test(`a phone has the low picture and no empty ground, ${size.join('x')}`, async ({ page }) => {
        const empty = [];

        for (const name of LESSONS) {
            await open(page, name, { size });

            for (let number = 1; number <= await count(page); number += 1) {
                await go(page, number);
                let least = Infinity;
                let seen = null;
                await everyState(page, async () => {
                    seen = await page.evaluate(() => {
                        const slide = document.querySelector('.ls-on .ls-slide');
                        const bar = document.querySelector('[data-part="bar"]').getBoundingClientRect().top;
                        const shown = [...slide.querySelectorAll('.ls-panel *')].filter((node) => node.getClientRects().length > 0 && !node.matches('.ls-card, .ls-in') && !node.closest('.ls-later, .ls-sizing'));
                        const picture = slide.querySelector('.ls-pic').getBoundingClientRect();

                        return {
                            kind: slide.parentElement.dataset.kind,
                            table: slide.querySelector('.ls-table') !== null,
                            under: bar - Math.max(...[...slide.querySelectorAll('.ls-panel > *')].map((node) => node.getBoundingClientRect().bottom)),
                            within: bar - Math.max(...shown.map((node) => node.getBoundingClientRect().bottom)),
                            ratio: picture.width / picture.height,
                            sideways: document.documentElement.scrollWidth - window.innerWidth,
                        };
                    });
                    least = Math.min(least, seen.within);
                });
                const where = `${name} ${number}`;
                expect(seen.under, where).toBeLessThanOrEqual(size[1] * EMPTY);
                expect(seen.sideways, where).toBeLessThanOrEqual(0);

                if (seen.table) {
                    expect(seen.ratio, where).toBeCloseTo(16 / 9, 1);
                } else if (!['cover', 'think', 'finish'].includes(seen.kind)) {
                    expect(seen.ratio, where).toBeGreaterThan(2.25);
                }

                if (least > size[1] * EMPTY && Number(await grown(page)) < LARGEST) {
                    empty.push(`${where}: ${Math.round(least)}`);
                }
            }
        }

        expect(empty).toEqual([]);
    });
}

test('an upright tablet has the slide of a phone and no black band', async ({ page }) => {
    for (const name of LESSONS) {
        await open(page, name, { size: TABLET });

        for (let number = 1; number <= await count(page); number += 1) {
            await go(page, number);
            const seen = await page.evaluate(() => {
                const edges = (selector) => document.querySelector(selector).getBoundingClientRect();
                const slide = edges('.ls-on .ls-slide');

                return [slide.left, slide.width, slide.top - edges('[data-part="top"]').bottom, Math.max(0, edges('[data-part="bar"]').top - slide.bottom), document.documentElement.scrollWidth];
            });
            expect(seen, `${name} ${number}`).toEqual([0, TABLET[0], 0, 0, TABLET[0]]);

            if (Number(await grown(page)) > 1) {
                await everyState(page, async () => {
                    expect(await page.evaluate(() => document.documentElement.scrollHeight - window.innerHeight), `${name} ${number}`).toBeLessThanOrEqual(1);
                });
            }
        }
    }

});

test('no text a child reads is small', async ({ page }) => {
    for (const [size, least] of [[PHONES[1], 18], [TABLET, 24], [WIDE, 30]]) {
        for (const name of LESSONS) {
            await open(page, name, { size });

            for (let number = 1; number <= await count(page); number += 1) {
                await go(page, number);
                await everyState(page, async () => {
                    expect(await current(page, '.ls-panel').evaluate((panel, smallest) => {
                        const unit = smallest === 30 ? panel.parentElement.getBoundingClientRect().width / 1600 : 1;

                        return [...panel.querySelectorAll('*')]
                            .filter((node) => node.getClientRects().length > 0 && !node.closest('svg, i, .ls-chip, .ls-mark') && [...node.childNodes].some((text) => text.nodeType === 3 && text.data.trim() !== ''))
                            .filter((node) => parseFloat(getComputedStyle(node).fontSize) < smallest * unit - 0.1)
                            .map((node) => `${node.className || node.tagName} ${parseFloat(getComputedStyle(node).fontSize) / unit}: ${node.textContent.trim()}`);
                    }, least), `${name} ${number} at ${size[0]}`).toEqual([]);
                });
            }
        }
    }
});

test('nothing scrolls sideways on the smallest phone', async ({ page }) => {
    for (const name of LESSONS) {
        await open(page, name, { size: [320, 568] });

        for (let number = 1; number <= await count(page); number += 1) {
            await go(page, number);
            await everyState(page, async () => {
                expect(await page.evaluate(() => document.documentElement.scrollWidth), `${name} ${number}`).toBeLessThanOrEqual(320);
            });
        }
    }
});

test('the tick of a sorted card leaves its first letter free on a phone', async ({ page }) => {
    for (const size of [[320, 568], ...PHONES]) {
        for (const number of [8, 9]) {
            await open(page, 'words', { size, number });
            await everyState(page, async () => {});
            const gaps = await current(page, '.ls-screen-only .ls-piece.ls-ok').evaluateAll((cards) => cards.filter((card) => card.querySelector('svg')).map((card) => {
                const text = document.createRange();
                text.selectNodeContents([...card.childNodes].find((node) => node.textContent.trim() !== ''));
                const [first, tick] = [text.getClientRects()[0], card.querySelector('svg').getBoundingClientRect()];
                const [x, y, radius] = [tick.left + tick.width / 2, tick.top + tick.height / 2, tick.width / 2];

                return Math.hypot(Math.max(first.left - x, 0), Math.max(first.top - y, 0)) - radius;
            }));
            expect(gaps.length, `${size} ${number}`).toBeGreaterThan(2);
            expect(Math.min(...gaps), `${size} ${number}`).toBeGreaterThan(0);
        }
    }
});

test('a word of nine letters stays whole in a basket of the smallest phone', async ({ page }) => {
    await open(page, 'words', { size: [320, 568], number: 8 });
    await everyState(page, async () => {});
    const word = current(page, '.ls-screen-only .ls-basket .ls-piece').filter({ hasText: 'kuchukcha' });

    await expect(word).toHaveCount(1);
    expect(await word.evaluate((card) => {
        const words = document.createTreeWalker(card, NodeFilter.SHOW_TEXT, (node) => (node.data.includes('kuchukcha') ? NodeFilter.FILTER_ACCEPT : NodeFilter.FILTER_SKIP));
        const text = document.createRange();
        const from = words.nextNode().data.indexOf('kuchukcha');
        text.setStart(words.currentNode, from);
        text.setEnd(words.currentNode, from + 'kuchukcha'.length);

        return new Set([...text.getClientRects()].map(({ top }) => Math.round(top))).size;
    })).toBe(1);
});

test('text grows into the free room once and not while the slide is open', async ({ page }) => {
    for (const size of [WIDE, TABLET, PHONES[0]]) {
        await open(page, 'sums', { size });
        const factors = [];

        for (let number = 1; number <= await count(page); number += 1) {
            await go(page, number);
            const first = await grown(page);
            factors.push(Number(first));
            await everyState(page, async () => {
                expect(await grown(page), `${number}`).toBe(first);
            });
        }

        expect(Math.max(...factors)).toBe(LARGEST);
        expect(factors.every((factor) => [1, 1.07, 1.15, 1.25, LARGEST].includes(factor))).toBe(true);
    }

    const size = () => current(page, '.ls-big').evaluate((node) => parseFloat(getComputedStyle(node).fontSize));
    await open(page, 'sums', { number: 14 });
    const factor = Number(await grown(page));
    const large = await size();
    await current(page, '.ls-panel').evaluate((panel) => panel.style.setProperty('--grow', 1));
    expect(factor).toBeGreaterThan(1);
    expect(large / await size()).toBeCloseTo(factor, 2);
});

test('the size is counted again when the width changes, not when only the height does', async ({ page }) => {
    await open(page, 'sums', { size: PHONES[0], number: 12 });
    const mark = () => current(page, '.ls-panel').evaluate((panel) => panel.style.setProperty('--grow', '1.01'));
    await mark();
    await page.setViewportSize({ width: 390, height: 700 });
    await settle(page);
    expect(await grown(page)).toBe('1.01');
    await page.setViewportSize({ width: 412, height: 700 });
    await expect.poll(() => grown(page)).not.toBe('1.01');
});

test('paper keeps the size it was written in', async ({ page }) => {
    await open(page, 'sums', { number: 12 });
    expect(Number(await grown(page))).toBeGreaterThan(1);
    await page.emulateMedia({ media: 'print', reducedMotion: 'reduce' });
    await page.setViewportSize({ width: 1122, height: 794 });
    const [text, width] = await current(page, '.ls-big').evaluate((node) => [parseFloat(getComputedStyle(node).fontSize), node.closest('.ls-slide').getBoundingClientRect().width]);
    const factor = await current(page, '.ls-panel').evaluate((panel) => getComputedStyle(panel).getPropertyValue('--grow').trim());
    expect(factor).toBe('1');
    expect(text).toBeLessThan(width * 0.035);
});

test('an opened card shows its question small above its answer', async ({ page }) => {
    const [question, reply] = ['yigirma harfli savol', 'uzun javob matni'];
    const change = (markup) => {
        const from = markup.indexOf('data-slide="2"');
        const till = markup.indexOf('data-slide="3"');
        const cards = markup.slice(from, till).replace(/class="ls-cards[^"]*"/, 'class="ls-cards ls-long"');
        const swapped = cards.replace(/<b class="ls-calc">[^<]*<\/b>/g, `<b class="ls-calc">${question}</b>`).replace(/<b>[^<]*<\/b>/g, `<b>${reply}</b>`);

        return markup.slice(0, from) + swapped + markup.slice(till);
    };

    for (const size of [[360, 740], TABLET]) {
        await open(page, 'scenes', { size, number: 2, change });
        await current(page, '[data-card="0"]').evaluate((card) => card.click());
        const card = await current(page, '[data-card="0"]').evaluate((node) => {
            const [asked, told] = [node.querySelector('.ls-asked'), node.querySelector('.ls-back > b')];
            const box = node.getBoundingClientRect();

            return {
                texts: [asked, told].map((one) => one.textContent.trim()),
                sizes: [asked, told].map((one) => parseFloat(getComputedStyle(one).fontSize)),
                order: asked.getBoundingClientRect().bottom <= told.getBoundingClientRect().top + 1,
                inside: [asked, told].every((one) => one.getBoundingClientRect().top >= box.top && one.getBoundingClientRect().bottom <= box.bottom && one.scrollWidth <= one.clientWidth + 1),
                hidden: asked.getAttribute('aria-hidden'),
            };
        });
        expect(card).toMatchObject({ texts: [question, reply], order: true, inside: true, hidden: 'true' });
        expect(card.sizes[0]).toBeGreaterThanOrEqual(18);
        expect(card.sizes[1]).toBeGreaterThan(card.sizes[0]);
    }
});

async function mouseDrag(page, from, till) {
    await page.mouse.move(...from);
    await page.mouse.down();
    await page.mouse.move((from[0] + till[0]) / 2, (from[1] + till[1]) / 2, { steps: 4 });
    await page.mouse.move(...till, { steps: 4 });
    await page.mouse.up();
}

async function fingerDrag(page, from, till) {
    const client = await page.context().newCDPSession(page);
    const touch = (type, points) => client.send('Input.dispatchTouchEvent', { type, touchPoints: points.map(([x, y]) => ({ x, y })) });
    await touch('touchStart', [from]);

    for (let step = 1; step <= 8; step += 1) {
        await touch('touchMove', [[from[0] + ((till[0] - from[0]) * step) / 8, from[1] + ((till[1] - from[1]) * step) / 8]]);
    }

    await touch('touchEnd', []);
    await client.detach();
}

test.describe('a card is dragged', () => {
    test.use({ hasTouch: true });

    for (const [way, drag, size] of [['by mouse', mouseDrag, WIDE], ['by finger', fingerDrag, [390, 844]], ['by finger on a tablet', fingerDrag, TABLET]]) {
        test(`to a basket, a pair and a place ${way}`, async ({ page }) => {
            const piece = (text) => current(page, '.ls-screen-only [data-piece]').filter({ hasText: text });
            const solved = current(page, '.ls-screen-only .ls-ok');
            const move = async (from, till) => drag(page, await middle(from), await middle(till));
            await open(page, 'words', { size, number: 8 });
            const basket = (index) => current(page, '.ls-screen-only .ls-basket').nth(index);

            await move(piece('iliq'), basket(0));
            await expect(piece('iliq')).toHaveClass(/ls-bad/);
            await expect(solved).toHaveCount(0);
            await expect(piece('iliq')).toHaveCSS('translate', 'none');
            await move(piece('iliq'), basket(1));
            await expect(solved).toHaveCount(1);
            await expect(basket(1)).toContainText('iliq');
            await move(piece('kuchukcha'), current(page, '.ls-strip'));
            await expect(solved).toHaveCount(1);
            await expect(piece('kuchukcha')).not.toHaveClass(/ls-bad|ls-sel/);
            expect(await at(page)).toBe('8 / 15');

            await go(page, 9);
            await move(piece('bulut'), current(page, '.ls-screen-only [data-place="1"]'));
            await expect(piece('bulut')).toHaveClass(/ls-bad/);
            await move(piece('bulut'), current(page, '.ls-screen-only [data-place="0"]'));
            await expect(solved).toHaveCount(2);
            expect(await at(page)).toBe('9 / 15');

            await go(page, 10);
            const row = (index) => current(page, '.ls-screen-only li').nth(index);
            await move(piece('It chopdi'), row(0));
            await expect(piece('It chopdi')).toHaveClass(/ls-bad/);
            await move(piece('It chopdi'), row(2));
            await move(piece('Shabada esdi'), row(0));
            await move(piece("Parranda to'xtadi"), row(1));
            await expect(solved).toHaveCount(3);
            await expect(current(page, '.ls-why')).toBeVisible();
            expect(await at(page)).toBe('10 / 15');
            expect(await page.locator('.lesson-surface canvas').first().evaluate((canvas) => canvas.getContext('2d').getImageData(0, 0, canvas.width, canvas.height).data.some((value) => value > 0))).toBe(false);
        });
    }
});

const confetti = (page) => page.evaluate(() => {
    window.bursts = [];
    new MutationObserver((records) => records.forEach(({ addedNodes }) => addedNodes.forEach((node) => {
        if (node.classList?.contains('ls-burst')) {
            const box = node.parentElement.getBoundingClientRect();
            window.bursts.push([box.left + parseFloat(node.style.left), box.top + parseFloat(node.style.top)]);
        }
    }))).observe(document.querySelector('.lesson-slides'), { childList: true, subtree: true });
});

test('the last right answer bursts from what was pressed', async ({ page }) => {
    const near = async (from) => {
        await expect.poll(() => page.evaluate(() => window.bursts.length)).toBe(1);
        const [[x, y]] = await page.evaluate(() => window.bursts);
        expect(Math.hypot(x - from[0], y - from[1]), `${[x, y]} from ${from}`).toBeLessThan(40);
    };
    await open(page, 'sums', { number: 9, motion: 'no-preference' });
    await confetti(page);
    const option = current(page, '[data-right]');
    const spot = await middle(option);
    await option.click();
    await near(spot);

    await open(page, 'words', { number: 8, motion: 'no-preference' });
    await confetti(page);

    for (const [text, place] of [['kuchukcha', 0], ['iliq', 1], ['shamol', 0], ['kulrang', 1], ['jajji', 1]]) {
        expect(await page.evaluate(() => window.bursts.length)).toBe(0);
        await current(page, '.ls-screen-only [data-piece]').filter({ hasText: text }).click();
        await current(page, `.ls-screen-only [data-place="${place}"]`).click();
    }

    await near(await middle(current(page, '.ls-screen-only .ls-ok').filter({ hasText: 'jajji' })));

    await open(page, 'scenes', { number: 2, motion: 'no-preference' });
    await confetti(page);
    const cards = await current(page, '[data-card]').count();

    for (let index = 0; index < cards; index += 1) {
        expect(await page.evaluate(() => window.bursts.length)).toBe(0);
        await current(page, `[data-card="${index}"]`).click();
    }

    await near(await middle(current(page, `[data-card="${cards - 1}"]`)));
});

test('a card that lands swells, and with reduced motion nothing moves and every state is reached', async ({ page }) => {
    const swells = () => page.evaluate(() => document.getAnimations().filter(({ effect }) => effect.target?.matches?.('.ls-ok') && effect.getKeyframes().some(({ scale }) => Number(scale) > 1)).length);
    const land = async () => {
        await current(page, '.ls-screen-only [data-piece]').filter({ hasText: 'iliq' }).evaluate((node) => node.click());

        return current(page, '.ls-screen-only [data-place="1"]').evaluate((node) => {
            node.click();

            return document.getAnimations().filter(({ effect }) => effect.target?.matches?.('.ls-ok') && effect.getKeyframes().some(({ scale }) => Number(scale) > 1)).length;
        });
    };
    await open(page, 'words', { number: 8, motion: 'no-preference' });
    expect(await land()).toBe(1);
    await expect.poll(swells).toBe(0);

    for (const name of LESSONS) {
        await open(page, name);
        await confetti(page);

        for (let number = 1; number <= await count(page); number += 1) {
            await go(page, number);
            await everyState(page, async () => {
                expect(await page.evaluate(() => document.getAnimations().filter(({ playState, effect }) => playState === 'running' && effect.getComputedTiming().duration > 1).length), `${name} ${number}`).toBe(0);
            });
        }

        expect(await page.evaluate(() => window.bursts.length)).toBe(0);
    }
});
