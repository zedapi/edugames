import { expect, test } from '@playwright/test';
import { gamePages } from './support/game-pages.mjs';
import { openFreeGame } from './support/free-game-round.mjs';

const GAME = 'mental-arithmetic';
const STORE = `edugames:free-games:${GAME}:settings`;
const OWN = { stage: null, method: 'individual', operation: 'addsub', law: 'simple', numbers: 3, digits: 1, examples: 5, pause_ms: 1000, soundEnabled: false };
const FIRST_STAGE = { ...OWN, stage: 1, examples: 10, pause_ms: 3000 };
const LONG = { ...OWN, numbers: 20, digits: 3, pause_ms: 500 };
const CLASS = { ...LONG, method: 'group' };
const SIZES = [[320, 568], [390, 844], [568, 320], [667, 375], [740, 360], [844, 390], [820, 1180], [1366, 641], [1918, 1078]];
const NARROW = [[320, 568], [360, 560], [360, 600], [375, 553], [375, 560], [390, 600], [470, 620]];
const LONGEST_CHAIN = `999${' + 999'.repeat(19)} = 19980`;
const GROUNDS = ['plain', 'classroom', 'meadow', 'ocean', 'space', 'forest', 'tulips', 'samarkand', 'courtyard', 'khiva', 'peacock', 'steppe', 'canyon', 'tea'];

const open = async (page, { settings = OWN, ground = 'plain', ...options } = {}) => {
    await page.addInitScript(({ key, stored, chosen }) => {
        Element.prototype.requestFullscreen = () => Promise.reject(new Error('windowed'));
        window.__terms = [];
        localStorage.setItem(key, JSON.stringify(stored));
        localStorage.setItem('edugames:game:background', chosen);
        document.addEventListener('DOMContentLoaded', () => {
            const term = document.getElementById('ma-term');
            new MutationObserver(() => term.textContent && window.__terms.push(term.textContent)).observe(term, { childList: true });
        });
    }, { key: STORE, stored: settings, chosen: ground });

    const game = await openFreeGame(page, { game: GAME, size: [1366, 768], ...options });
    await page.locator('#ma-start-btn').click();
    await page.locator('#ma-countdown').waitFor();

    return game;
};

const until = async (page, selector) => {
    for (let step = 0; step < 300; step += 1) {
        if (await page.locator(selector).isVisible()) {
            return;
        }

        await page.clock.runFor(100);
    }

    throw new Error(`${selector} never appeared`);
};

const flashed = (page) => page.evaluate(() => window.__terms.splice(0).reduce((total, term) => total + Number(term.replace('−', '-')), 0));

const answer = async (page, offset, how = 'click') => {
    await until(page, '#ma-answer');
    await page.clock.runFor(60);
    const total = await flashed(page);
    await page.locator('#ma-answer-input').fill(String(total + offset));

    if (how === 'enter') {
        await page.locator('#ma-answer-input').press('Enter');
    } else {
        await page.locator('.ma-key[data-key="ok"]').click();
    }

    await page.locator('#ma-feedback').waitFor();

    return total;
};

const eachSize = async (page, sizes, check) => {
    for (const [width, height] of sizes) {
        await page.setViewportSize({ width, height });
        await page.clock.runFor(50);
        await page.evaluate(() => document.getAnimations().forEach((animation) => animation.finish()));
        await check(`${width}x${height}`);
    }
};

const layout = (page, parts, { text = '' } = {}) => page.evaluate(({ selectors, texts }) => {
    const box = (node) => {
        const { left, top, right, bottom, width, height } = node.getBoundingClientRect();

        return { left, top, right, bottom, width, height };
    };
    const shown = (node) => node.getClientRects().length > 0 && getComputedStyle(node).visibility === 'visible';
    const board = document.getElementById('ma-board');
    const frame = box(board);
    const controls = [...document.querySelectorAll('.view-home-btn, .view-settings-btn')].map(box);
    const problems = [];

    for (const selector of selectors) {
        const nodes = [...board.querySelectorAll(selector)].filter(shown);

        if (nodes.length === 0) {
            problems.push(`${selector} is not on the screen`);
        }

        for (const node of nodes) {
            const area = box(node);

            if (area.left < frame.left - 0.5 || area.right > frame.right + 0.5 || area.top < frame.top - 0.5 || area.bottom > frame.bottom + 0.5) {
                problems.push(`${selector} leaves the board ${JSON.stringify(area)} ${JSON.stringify(frame)}`);
            }

            if (node.matches('.ma-chain') && getComputedStyle(node).overflowY === 'visible' && node.scrollHeight > node.clientHeight + 2) {
                problems.push(`${selector} runs over what stands below it`);
            }

            if (controls.some((control) => area.left < control.right && area.right > control.left && area.top < control.bottom && area.bottom > control.top)) {
                problems.push(`${selector} lies under the corner buttons`);
            }
        }
    }

    for (const node of texts ? board.querySelectorAll(texts) : []) {
        if (! shown(node) || ! node.textContent.trim()) {
            continue;
        }

        const drawn = node.closest('svg');
        const scale = drawn ? drawn.getScreenCTM().a : 1;
        const size = parseFloat(getComputedStyle(node).fontSize) * scale;

        if (size < 15.9) {
            problems.push(`"${node.textContent}" is ${size.toFixed(1)}px`);
        }

        if (! drawn && node.scrollWidth > node.clientWidth + 1 && getComputedStyle(node).display !== 'inline') {
            problems.push(`"${node.textContent}" is wider than its box`);
        }
    }

    return problems;
}, { selectors: parts, texts: text });

const worst = async (page, marks) => {
    const found = await page.evaluate((list) => list.flatMap(([selector, kind]) => {
        const nodes = [...document.querySelectorAll(selector)].filter((node) => node.getClientRects().length > 0);

        return nodes.flatMap((node) => {
            const style = getComputedStyle(node);
            const range = document.createRange();
            range.selectNodeContents(node);
            const own = node.getBoundingClientRect();
            const lines = kind === 'text' ? [...range.getClientRects()] : [own];
            const areas = lines.map((line) => {
                const [left, top] = [Math.max(line.left, own.left), Math.max(line.top, own.top)];

                return { left, top, width: Math.min(line.right, own.right) - left, height: Math.min(line.bottom, own.bottom) - top };
            });

            return areas.filter(({ width, height }) => width > 1 && height > 1).map(({ left, top, width, height }) => ({
                name: `${selector} ${node.textContent.trim().slice(0, 20)}`,
                ink: kind === 'ring' ? style.borderTopColor : style.color,
                least: kind === 'text' ? 4.5 : 3,
                area: [left, top, width, height],
            }));
        });
    }), marks);
    const veil = await page.addStyleTag({ content: '#ma-board * { color: transparent !important; caret-color: transparent !important; border-color: transparent !important; outline: 0 !important; } #ma-dots { opacity: 0 !important; }' });
    await page.waitForTimeout(60);
    const shot = (await page.screenshot()).toString('base64');
    await veil.evaluate((node) => node.remove());

    return page.evaluate(async ({ source, items }) => {
        const image = new Image();
        image.src = `data:image/png;base64,${source}`;
        await image.decode();
        const canvas = document.createElement('canvas');
        canvas.width = image.width;
        canvas.height = image.height;
        const context = canvas.getContext('2d', { willReadFrequently: true });
        context.drawImage(image, 0, 0);
        const light = (rgb) => rgb.map((value) => value / 255)
            .map((value) => (value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4))
            .reduce((sum, value, index) => sum + value * [0.2126, 0.7152, 0.0722][index], 0);

        return items.flatMap(({ name, ink, least, area: [left, top, width, height] }) => {
            const own = light(ink.match(/[\d.]+/g).slice(0, 3).map(Number));
            const { data } = context.getImageData(Math.max(0, left), Math.max(0, top), Math.max(1, width), Math.max(1, height));
            let ratio = 21;

            for (let index = 0; index < data.length; index += 28) {
                const ground = light([data[index], data[index + 1], data[index + 2]]);
                ratio = Math.min(ratio, (Math.max(own, ground) + 0.05) / (Math.min(own, ground) + 0.05));
            }

            return ratio < least ? [`${name}: ${ratio.toFixed(2)}`] : [];
        });
    }, { source: shot, items: found });
};

const expectReadable = async (page, marks) => {
    await page.addStyleTag({ content: '#ma-board * { transition: none !important; }' });

    for (const theme of ['light', 'dark']) {
        for (const ground of GROUNDS) {
            await page.evaluate(({ dark, id }) => {
                const root = document.documentElement;
                root.classList.toggle('dark', dark);
                root.dataset.gameBg = id;
                root.toggleAttribute('data-game-bg-active', id !== 'plain');
            }, { dark: theme === 'dark', id: ground });
            expect(await worst(page, marks), `${theme}, ${ground}`).toEqual([]);
        }
    }
};

const screen = (page) => page.evaluate(() => ['ma-answer', 'ma-feedback', 'ma-ask', 'ma-reveal', 'ma-flash', 'ma-countdown'].find((id) => ! document.getElementById(id).hidden));

test.beforeAll(() => {
    test.setTimeout(150_000);
    gamePages();
});

test.describe('mental arithmetic: the drill', () => {
    test.setTimeout(90_000);

    test('the whole area under the bar is the board: bare on a plain ground, one card on a picture', async ({ page }) => {
        const { errors } = await open(page, { ground: 'plain' });
        const measured = () => page.evaluate(() => {
            const board = document.getElementById('ma-board');
            const shell = document.getElementById('ma-shell');
            const { left, top, right, bottom } = board.getBoundingClientRect();
            const { borderTopWidth, boxShadow, borderRadius, backgroundColor } = getComputedStyle(board);
            const bar = document.querySelector('.game-play-topbar').getBoundingClientRect().bottom;

            return {
                gaps: [left, top - bar, innerWidth - right, innerHeight - bottom].map(Math.round),
                card: [borderTopWidth, boxShadow === 'none' ? 'none' : 'shadow', borderRadius, backgroundColor],
                veil: getComputedStyle(shell).backgroundImage,
                scrolls: shell.scrollHeight > shell.clientHeight,
            };
        });

        await eachSize(page, SIZES, async (size) => {
            expect(await measured(), size).toEqual({ gaps: [0, 0, 0, 0], card: ['0px', 'none', '0px', 'rgba(0, 0, 0, 0)'], veil: 'none', scrolls: false });
        });

        await page.evaluate(() => {
            document.documentElement.dataset.gameBg = 'meadow';
            document.documentElement.setAttribute('data-game-bg-active', '');
        });

        await eachSize(page, SIZES, async (size) => {
            const seen = await measured();
            const [width] = size.split('x').map(Number);

            expect(seen, size).toMatchObject({ card: ['0px', 'shadow', '24px', 'rgb(255, 255, 255)'], veil: 'none', scrolls: false });
            expect(Math.min(seen.gaps[0], seen.gaps[2]), size).toBeGreaterThanOrEqual(width >= 1024 ? Math.floor(width * 0.05) : 8);
        });
        expect(errors).toEqual([]);
    });

    test('the number is as large as the board allows and keeps its size to the last one', async ({ page }) => {
        const measured = () => page.evaluate(() => {
            const board = document.getElementById('ma-board').getBoundingClientRect();
            const term = document.getElementById('ma-term');
            const range = document.createRange();
            range.selectNodeContents(term);
            const font = parseFloat(getComputedStyle(term).fontSize);

            return { font, high: (font * 0.716) / board.height, wide: range.getBoundingClientRect().width / board.width, lying: board.width > board.height };
        });

        await open(page, { settings: { ...OWN, numbers: 5, digits: 2, pause_ms: 1500 } });
        await until(page, '#ma-flash');
        const fonts = new Set();

        for (let index = 0; index < 5; index += 1) {
            await expect(page.locator('#ma-term')).not.toBeEmpty();
            const { font } = await measured();
            fonts.add(font);
            await expect(page.locator('.ma-dot').nth(index)).toHaveClass(/is-active/);

            if (index < 4) {
                await page.clock.runFor(1580);
            }
        }

        expect([...fonts], 'the digits change their size between numbers').toHaveLength(1);
        await page.locator('#ma-term').evaluate((term) => { term.textContent = '−88'; });
        await eachSize(page, SIZES, async (size) => {
            const { high, wide, lying } = await measured();
            expect(high, `${size}: height`).toBeLessThanOrEqual(lying ? 0.665 : 0.445);
            expect(wide, `${size}: width`).toBeLessThanOrEqual(lying ? 0.665 : 0.89);
            expect(high > (lying ? 0.6 : 0.4) || wide > 0.38, `${size}: ${high.toFixed(2)} high, ${wide.toFixed(2)} wide`).toBe(true);
            await expect.poll(() => layout(page, ['#ma-term', '.ma-dot']), size).toEqual([]);
        });
    });

    test('stage 1 shows the abacus beside the number, above it on an upright screen', async ({ page }) => {
        await open(page, { settings: FIRST_STAGE });
        await until(page, '#ma-flash');
        await page.clock.runFor(3100);

        await eachSize(page, SIZES, async (size) => {
            const seen = await page.evaluate(() => {
                const area = (selector) => document.querySelector(selector).getBoundingClientRect();
                const [board, abacus, term, dots] = ['#ma-board', '#ma-flash-abacus svg', '#ma-term', '#ma-dots'].map(area);
                const lying = board.width > board.height;

                return {
                    lying,
                    abacus: abacus.height / board.height,
                    term: term.height / board.height,
                    apart: lying ? term.left - abacus.right : term.top - abacus.bottom,
                    dots: lying ? (board.bottom - dots.bottom) / board.height : (dots.top - term.bottom) / board.height,
                    middle: Math.abs((dots.left + dots.right) / 2 - (board.left + board.right) / 2),
                };
            });
            expect(seen.abacus, `${size}: abacus`).toBeCloseTo(seen.lying ? 0.64 : 0.4, 2);
            expect(seen.term, `${size}: number`).toBeLessThanOrEqual(seen.lying ? 0.665 : 0.305);
            expect(seen.term, `${size}: number`).toBeGreaterThan(seen.lying ? 0.5 : 0.23);
            expect(seen.apart, `${size}: apart`).toBeGreaterThan(8);
            expect(seen.middle, `${size}: dots`).toBeLessThan(1);

            if (seen.lying) {
                expect(seen.dots, `${size}: dots`).toBeCloseTo(0.06, 2);
            } else {
                expect(seen.dots, `${size}: dots`).toBeGreaterThan(0.02);
            }

            await expect.poll(() => layout(page, ['#ma-flash-abacus svg', '#ma-term', '.ma-dot']), size).toEqual([]);
        });
    });

    test('the first number and the next one leave the abacus where it is', async ({ page }) => {
        await open(page, { settings: FIRST_STAGE });
        await until(page, '#ma-flash');
        const left = () => page.locator('#ma-flash-abacus svg').evaluate((node) => Math.round(node.getBoundingClientRect().left));
        const first = await left();
        await page.clock.runFor(3080);
        expect(await page.locator('#ma-term').innerText()).toMatch(/^[+−]\d$/);
        expect(await left()).toBe(first);
    });

    test('a number stands still from its first frame, and nothing moves with less motion', async ({ page }) => {
        await open(page, { settings: { ...OWN, pause_ms: 500 } });
        await until(page, '#ma-flash');
        const frames = () => page.locator('#ma-term').evaluate((node) => node.getAnimations().map((animation) => ({
            time: animation.effect.getTiming().duration,
            changes: animation.effect.getKeyframes().flatMap((frame) => Object.keys(frame)).filter((key) => ! ['offset', 'computedOffset', 'easing', 'composite', 'opacity'].includes(key)),
        })));
        const pop = () => page.locator('#ma-term').evaluate((node) => {
            node.classList.remove('is-pop');
            void node.offsetWidth;
            node.classList.add('is-pop');
        });

        await pop();
        const [shown] = await frames();
        expect(shown.changes, 'the digit is moved or scaled').toEqual([]);
        expect(shown.time).toBeLessThanOrEqual(100);
        await page.emulateMedia({ reducedMotion: 'reduce' });
        await pop();
        expect(await frames()).toEqual([]);
    });

    test('every key can be pressed at every size, with the cookie notice too', async ({ page }) => {
        await open(page, { locale: 'de', consent: 'open' });
        await until(page, '#ma-answer');
        await page.locator('#ma-answer-input').fill('88888');
        const parts = ['.ma-key', '#ma-answer-input', '#ma-answer-prompt'];
        await eachSize(page, NARROW, async (size) => {
            await expect.poll(() => layout(page, parts), `${size} with the notice`).toEqual([]);
            const sound = await page.evaluate(() => {
                const [input, pad] = ['#ma-answer-input', '#ma-keypad'].map((selector) => document.querySelector(selector));
                const [one, two] = [input, pad].map((node) => node.getBoundingClientRect());

                return {
                    apart: one.right < two.left || one.bottom < two.top,
                    whole: input.scrollWidth <= input.clientWidth + 1,
                    wide: Math.min(...[...pad.children].map((key) => key.offsetWidth)) >= 44,
                };
            });
            expect(sound, size).toEqual({ apart: true, whole: true, wide: true });
        });
        const keys = () => page.evaluate(() => {
            const board = document.getElementById('ma-board').getBoundingClientRect();
            const share = board.width > board.height ? 0.17 : 0.11;
            const wanted = Math.min(128, Math.max(48, board.height * share));

            return [...document.querySelectorAll('.ma-key')].map((key) => key.getBoundingClientRect())
                .filter(({ width, height }) => Math.abs(height - wanted) > 1 || width > height * 1.6 + 1 || width < 44)
                .map(({ width, height }) => `${width.toFixed(0)}x${height.toFixed(0)}, not ${wanted.toFixed(0)}`);
        });

        await expect(page.locator('#cookieConsentBanner')).toBeVisible();
        await eachSize(page, SIZES, async (size) => {
            await expect.poll(() => layout(page, parts), `${size} with the notice`).toEqual([]);
        });
        await page.locator('#cookieConsentBanner button').first().click();
        await eachSize(page, SIZES, async (size) => {
            await expect.poll(() => layout(page, parts, { text: '.ma-key, #ma-answer-prompt' }), size).toEqual([]);
            expect(await keys(), size).toEqual([]);
            expect(await page.locator('.ma-key[data-key="5"]').evaluate((key) => parseFloat(getComputedStyle(key).fontSize)), size).toBeGreaterThanOrEqual(22);
        });

        const sides = await page.evaluate(() => {
            const [question, pad] = ['.ma-answer__ask', '#ma-keypad'].map((selector) => document.querySelector(selector).getBoundingClientRect());

            return question.right < pad.left && question.top > pad.top;
        });
        expect(sides, 'the question is not left of the keys').toBe(true);
    });

    test('the mistake keeps its button on the screen with twenty long numbers', async ({ page }) => {
        await open(page, { settings: LONG, locale: 'ru', consent: 'open' });
        await answer(page, 1);
        await page.evaluate((chain) => {
            document.getElementById('ma-feedback-chain').textContent = chain.replace(/([+=]) /g, '$1\u00a0');
            document.getElementById('ma-feedback-given').textContent = '88888';
            document.getElementById('ma-stage').style.setProperty('--ma-answer-chars', '4');
        }, LONGEST_CHAIN);
        const parts = ['#ma-feedback-next', '#ma-feedback-title', '.ma-answer-tile', '#ma-feedback-abacus svg', '#ma-feedback-chain'];
        const text = '#ma-feedback-title, .ma-answer-tile__label, .ma-answer-tile__value, #ma-feedback-chain, #ma-feedback-next-label, .ma-abacus__digit';
        const order = () => page.evaluate((selectors) => {
            const areas = selectors.map((selector) => document.querySelector(`#ma-board ${selector}`).getBoundingClientRect());
            const board = document.getElementById('ma-board').getBoundingClientRect();
            const [next, title, tile, abacus, chain] = areas;
            const below = (list) => list.every((area, index) => index === 0 || area.top >= list[index - 1].bottom - 1);

            return {
                ordered: board.width > board.height
                    ? below([title, tile, chain, next]) && abacus.right < tile.left
                    : below([title, tile, abacus, chain, next]),
                button: next.height,
                abacus: abacus.height / board.height,
                board: board.height,
            };
        }, parts);

        await eachSize(page, SIZES, async (size) => {
            const small = size === '320x568';
            await expect.poll(() => layout(page, parts.filter((part) => ! small || part !== '#ma-feedback-abacus svg')), `${size} with the notice`).toEqual([]);
        });
        await page.locator('#cookieConsentBanner button').first().click();
        await eachSize(page, SIZES, async (size) => {
            await expect.poll(() => layout(page, parts, { text }), size).toEqual([]);
            const seen = await order();
            expect(seen.ordered, `${size}: order`).toBe(true);
            expect(seen.button, `${size}: button`).toBeGreaterThanOrEqual(44);

            if (Number(size.split('x')[0]) >= 1366) {
                expect(seen.abacus, `${size}: abacus`).toBeCloseTo(0.7, 1);
            }
        });

        for (let width = 320; width <= 1440; width += 40) {
            for (const height of [360, 568, 800]) {
                await page.setViewportSize({ width, height });
                const small = width < 480 && height < 480;
                await expect.poll(() => layout(page, parts.filter((part) => ! small || part !== '#ma-feedback-abacus svg')), `${width}x${height}`).toEqual([]);
            }
        }
    });

    test('the class buttons stay clear of home and gear while the cookie notice is open', async ({ page }) => {
        await open(page, { settings: CLASS, consent: 'open', size: [390, 844] });
        await until(page, '#ma-flash');
        await eachSize(page, NARROW, async (size) => {
            await expect.poll(() => layout(page, ['#ma-term', '.ma-dot']), size).toEqual([]);
        });
        await until(page, '#ma-ask');
        await eachSize(page, NARROW, async (size) => {
            await expect.poll(() => layout(page, ['.ma-ask__mark', '#ma-ask-btn']), size).toEqual([]);
        });
        await page.clock.runFor(300);
        await page.locator('#ma-ask-btn').click();
        await eachSize(page, NARROW, async (size) => {
            await expect.poll(() => layout(page, ['#ma-reveal-value', '#ma-reveal-abacus svg', '#ma-reveal-chain', '#ma-reveal-next']), size).toEqual([]);
        });
    });

    test('an answer ends at five digits and stands on one line of the mistake', async ({ page }) => {
        await open(page);
        await until(page, '#ma-answer');
        await page.clock.runFor(60);
        const field = page.locator('#ma-answer-input');

        for (let press = 0; press < 7; press += 1) {
            await page.locator('.ma-key[data-key="8"]').click();
        }

        await expect(field, 'by the keys').toHaveValue('88888');
        await field.fill('');
        await field.pressSequentially('1234567');
        await expect(field, 'by the keyboard').toHaveValue('12345');
        await field.evaluate((node) => {
            node.value = '';
            node.focus();
            document.execCommand('insertText', false, '88 888 888');
        });
        await expect(field, 'by a paste').toHaveValue('88888');
        await field.press('Enter');
        await expect(page.locator('#ma-feedback-given')).toHaveText('88888');

        await eachSize(page, [[320, 568], [375, 812], [390, 844], [412, 915], [430, 932], ...SIZES], async (size) => {
            const seen = await page.locator('.ma-answer-tile__value').evaluateAll((nodes) => nodes.map((node) => {
                const range = document.createRange();
                range.selectNodeContents(node);
                const own = range.getBoundingClientRect();
                const tile = node.parentElement.getBoundingClientRect();

                return {
                    lines: range.getClientRects().length,
                    inside: own.left >= tile.left + 4 && own.right <= tile.right - 4,
                    large: parseFloat(getComputedStyle(node).fontSize) >= 22,
                };
            }));
            expect(seen, size).toEqual([{ lines: 1, inside: true, large: true }, { lines: 1, inside: true, large: true }]);
        });
    });

    test('the key that confirms looks off until a digit stands in the field', async ({ page }) => {
        await open(page, { size: [390, 844] });
        await until(page, '#ma-answer');
        await page.clock.runFor(60);
        const ok = page.locator('.ma-key[data-key="ok"]');
        const ground = () => ok.evaluate((node) => {
            node.getAnimations().forEach((animation) => animation.finish());

            return getComputedStyle(node).backgroundColor;
        });
        const off = await ground();

        await expect(ok).toHaveAttribute('aria-disabled', 'true');
        await ok.focus();
        await expect(ok).toBeFocused();
        await ok.click({ force: true });
        expect(await screen(page)).toBe('ma-answer');
        await page.locator('.ma-key[data-key="7"]').click();
        await expect(ok).toHaveAttribute('aria-disabled', 'false');
        expect(await ground()).not.toBe(off);
        await page.locator('.ma-key[data-key="del"]').click();
        await expect(ok).toHaveAttribute('aria-disabled', 'true');
        await expect.poll(ground).toBe(off);
    });

    test('a right answer needs no button and goes on by itself', async ({ page }) => {
        await open(page, { settings: { ...OWN, digits: 2 }, locale: 'es' });
        await answer(page, 0);
        await expect(page.locator('#ma-feedback-next')).toBeHidden();
        await eachSize(page, SIZES, async (size) => {
            await expect.poll(() => layout(page, ['#ma-feedback-title', '#ma-feedback-abacus svg'], { text: '#ma-feedback-title, .ma-abacus__digit' }), size).toEqual([]);
            await page.clock.runFor(1);
        });
        await until(page, '#ma-flash');
    });

    test('the class answer waits for the teacher and stands beside its abacus', async ({ page }) => {
        await open(page, { settings: CLASS, locale: 'de' });
        await until(page, '#ma-ask');
        const total = await flashed(page);
        await expect(page.locator('#ma-reveal-value')).toHaveText('');
        await expect(page.locator('#ma-reveal-chain')).toHaveText('');
        await eachSize(page, SIZES, async (size) => {
            await expect.poll(() => layout(page, ['.ma-ask__mark', '#ma-ask-btn'], { text: '#ma-ask-btn span' }), size).toEqual([]);
            const icon = await page.locator('#ma-ask-btn').evaluate((node) => node.querySelector('svg').getBoundingClientRect().height / parseFloat(getComputedStyle(node).fontSize));
            expect(icon, `${size}: the eye beside its words`).toBeCloseTo(1.1, 1);
        });

        await page.clock.runFor(300);
        await page.locator('#ma-ask-btn').click();
        await expect(page.locator('#ma-reveal-value')).toHaveText(String(total));
        await expect(page.locator('#ma-reveal-chain')).toContainText(`= ${total}`);
        await page.evaluate((chain) => {
            document.getElementById('ma-reveal-chain').textContent = chain;
        }, LONGEST_CHAIN);
        await eachSize(page, SIZES, async (size) => {
            const parts = ['#ma-reveal-value', '#ma-reveal-abacus svg', '#ma-reveal-chain', '#ma-reveal-next'];
            await expect.poll(() => layout(page, parts, { text: '#ma-reveal-value, #ma-reveal-chain, #ma-reveal-next-label, .ma-abacus__digit' }), size).toEqual([]);
            const apart = await page.evaluate((selectors) => {
                const [value, abacus, chain, next] = selectors.map((selector) => document.querySelector(selector).getBoundingClientRect());

                return (abacus.right <= value.left || abacus.bottom <= value.top) && Math.max(abacus.bottom, value.bottom) <= chain.top && chain.bottom <= next.top;
            }, parts);
            expect(apart, `${size}: something overlaps`).toBe(true);
        });

        await page.clock.runFor(300);
        await page.locator('#ma-reveal-next').click();
        await until(page, '#ma-ask');
        await expect(page.locator('#ma-reveal-value')).toHaveText('');
        await expect(page.locator('#ma-reveal-chain')).toHaveText('');
    });

    test('size goes from 50 to 100 percent of the fit and is absent on a small board', async ({ page }) => {
        await open(page, { settings: { ...FIRST_STAGE, zoomPercent: 150 } });
        await until(page, '#ma-flash');
        const label = page.locator('#ma-zoom-label');
        const measure = () => page.evaluate(() => ({
            font: parseFloat(getComputedStyle(document.getElementById('ma-term')).fontSize),
            abacus: document.querySelector('#ma-flash-abacus svg').getBoundingClientRect().height,
            counter: document.getElementById('ma-progress').getBoundingClientRect().left,
        }));

        await page.locator('#ma-view-settings').click();
        await expect(label, 'an older value above 100').toHaveText('100%');
        await expect(page.locator('#ma-zoom-in')).toBeDisabled();
        const full = await measure();

        for (const step of ['90%', '80%', '70%', '60%', '50%']) {
            await page.locator('#ma-zoom-out').click();
            await expect(label).toHaveText(step);
        }

        await expect(page.locator('#ma-zoom-out')).toBeDisabled();
        const half = await measure();
        expect(half.font / full.font).toBeCloseTo(0.5, 2);
        expect(half.abacus / full.abacus).toBeCloseTo(0.5, 2);
        expect(half.counter).toBe(full.counter);
        expect(await page.evaluate((key) => JSON.parse(localStorage.getItem(key)).zoomPercent, STORE)).toBe(50);

        for (const [size, shown] of [[[844, 390], false], [[390, 844], false], [[820, 1180], true], [[1366, 641], true]]) {
            await page.setViewportSize({ width: size[0], height: size[1] });
            await expect(page.locator('#ma-size-row'), size.join('x')).toBeVisible({ visible: shown });
            await expect.poll(() => page.evaluate(() => document.getElementById('ma-stage').style.getPropertyValue('--ma-size')), size.join('x')).toBe(shown ? '0.5' : '1');
        }

        await label.dblclick();
        await expect(label).toHaveText('100%');
    });

    test('at half size no word falls under 16 px and no key under 44', async ({ page }) => {
        await open(page, { settings: { ...LONG, zoomPercent: 50 }, locale: 'ru' });
        await until(page, '#ma-answer');
        const sizes = SIZES.filter(([width, height]) => Math.min(width, height) > 540);
        await eachSize(page, sizes, async (size) => {
            await expect.poll(() => layout(page, ['.ma-key', '#ma-answer-input'], { text: '.ma-key, #ma-answer-prompt' }), size).toEqual([]);
            const least = await page.locator('.ma-key').evaluateAll((keys) => Math.min(...keys.flatMap((key) => [key.offsetWidth, key.offsetHeight])));
            expect(least, size).toBeGreaterThanOrEqual(44);
        });
        await answer(page, 1);
        await eachSize(page, sizes, async (size) => {
            await expect.poll(() => layout(page, ['#ma-feedback-next', '#ma-feedback-abacus svg'], { text: '.ma-answer-tile__label, #ma-feedback-chain, .ma-abacus__digit' }), size).toEqual([]);
        });
    });

    for (const [size, name] of [[[1366, 641], 'a laptop'], [[390, 844], 'a phone']]) {
        test(`numbers, dots and words are readable over every background on ${name}`, async ({ page }) => {
            await open(page, { settings: LONG, size, locale: 'ru' });
            await expectReadable(page, [['#ma-countdown-num', 'text']]);
            await until(page, '#ma-flash');
            await expectReadable(page, [['#ma-term', 'text'], ['.ma-dot', 'ring']]);
            await page.evaluate(() => document.getElementById('ma-term').classList.toggle('is-negative'));
            await expectReadable(page, [['#ma-term', 'text']]);
            await until(page, '#ma-answer');
            await expectReadable(page, [['#ma-answer-prompt', 'text'], ['#ma-answer-input', 'ring'], ['.ma-key[data-key="5"]', 'text'], ['.ma-key--del svg', 'icon'], ['.ma-key--ok svg', 'icon']]);
            await answer(page, 1);
            await expectReadable(page, [['#ma-feedback-title', 'text'], ['#ma-feedback-icon svg', 'icon'], ['.ma-answer-tile__label', 'text'], ['.ma-answer-tile__value', 'text'], ['#ma-feedback-chain', 'text'], ['#ma-feedback-next-label', 'text']]);
        });
    }

    test('the class answer is readable over every background', async ({ page }) => {
        await open(page, { settings: CLASS, size: [1366, 641] });
        await until(page, '#ma-ask');
        await expectReadable(page, [['.ma-ask__mark', 'text']]);
        await page.clock.runFor(300);
        await page.locator('#ma-ask-btn').click();
        await expectReadable(page, [['#ma-reveal-value', 'text'], ['#ma-reveal-chain', 'text'], ['#ma-reveal-next-label', 'text']]);
    });

    test('a press in the first 250 ms and a held Enter do not leave the mistake', async ({ page }) => {
        await open(page);
        await answer(page, 1, 'enter');
        await page.clock.runFor(100);
        await page.locator('#ma-feedback-next').click();
        expect(await screen(page), 'a press at 100 ms').toBe('ma-feedback');

        await page.keyboard.down('Enter');
        await page.clock.runFor(400);
        await page.keyboard.down('Enter');
        expect(await screen(page), 'a held Enter').toBe('ma-feedback');
        await page.keyboard.up('Enter');
        await page.clock.runFor(50);
        await page.keyboard.press('Enter');
        await expect(page.locator('#ma-feedback')).toBeHidden();
    });

    test('a held Enter does not skip the class answer', async ({ page }) => {
        await open(page, { settings: { ...OWN, method: 'group' } });
        await until(page, '#ma-ask');
        await page.clock.runFor(300);
        await page.keyboard.down('Enter');
        await expect(page.locator('#ma-reveal')).toBeVisible();
        await page.clock.runFor(400);
        await page.keyboard.down('Enter');
        await page.keyboard.down('Enter');
        expect(await screen(page)).toBe('ma-reveal');
    });
});
