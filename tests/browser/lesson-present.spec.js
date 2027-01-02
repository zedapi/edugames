import { existsSync, readFileSync, statSync } from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import { gzipSync } from 'node:zlib';
import { expect, test } from '@playwright/test';
import { SIZES, measureLesson } from '../../scripts/check-lesson.mjs';
import { BUILD_DIR, ROOT, viteTags } from './support/play-page.mjs';

const FIXTURE = JSON.parse(readFileSync(new URL('./support/lesson-present.fixture.json', import.meta.url), 'utf8'));
const TYPES = { '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.webp': 'image/webp', '.woff2': 'font/woff2', '.mp3': 'audio/mpeg' };
const LOW = [[667, 331], [740, 360], [844, 340]];
const LIGHT_BLUE = 'rgb(207, 230, 255)';

const html = (name, { scripts = true, head = '' } = {}) => `<!doctype html><html lang="uz" class="lesson-page"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
${viteTags(FIXTURE.entries, { scripts })}${head}</head><body>${FIXTURE[name]}${FIXTURE.notice}</body></html>`;

const idsOf = (name) => [...FIXTURE[name].matchAll(/data-slide="(\d+)" data-kind="(\w+)"/g)].map(([, number, kind]) => `zq-${kind}-${number}`);
const measured = (name, head = '') => ({ full: html(name, { head }), slides: idsOf(name) });

let sent = [];
let posted = [];
let blocked = null;
let late = null;
let origin = '';

const server = http.createServer((request, response) => {
    const url = new URL(request.url, 'http://lesson.test');

    if (request.method === 'POST') {
        let body = '';
        request.on('data', (part) => {
            body += part;
        });
        request.on('end', () => {
            posted.push([url.pathname.split('/').at(-1), JSON.parse(body)]);
            response.writeHead(200, { 'Content-Type': 'application/json' }).end('{}');
        });

        return;
    }

    const lesson = /^\/uz\/lessons\/(\w+)\/present$/.exec(url.pathname)?.[1];
    const file = url.pathname.startsWith('/build/') ? path.join(BUILD_DIR, url.pathname.slice('/build/'.length)) : path.join(ROOT, 'public', url.pathname);
    const found = lesson !== undefined || (existsSync(file) && statSync(file).isFile());

    if (!found || (blocked !== null && url.pathname.includes(blocked))) {
        response.writeHead(404).end();

        return;
    }

    const type = lesson ? 'text/html; charset=utf-8' : TYPES[path.extname(file)] ?? 'application/octet-stream';
    const body = lesson ? html(lesson, { scripts: !url.searchParams.has('plain') }) : readFileSync(file);
    const packed = /html|javascript|css|svg/.test(type) ? gzipSync(body, { level: 5 }) : body;
    sent.push({ file: url.pathname, bytes: packed.length });
    response.writeHead(200, {
        'Content-Type': type,
        'Content-Length': packed.length,
        'Cache-Control': lesson ? 'no-cache, private' : 'public, max-age=86400',
        ...(packed === body ? {} : { 'Content-Encoding': 'gzip' }),
    });
    setTimeout(() => response.end(packed), late !== null && url.pathname.includes(late) ? 400 : 0);
});

test.beforeAll(async () => {
    await new Promise((resolve) => {
        server.listen(0, '127.0.0.1', resolve);
    });
    origin = `http://127.0.0.1:${server.address().port}`;
});
test.afterAll(() => {
    server.closeAllConnections();
    server.close();
});
test.beforeEach(() => {
    sent = [];
    posted = [];
    blocked = null;
    late = null;
});

const addressOf = (name, query = '') => `${origin}/uz/lessons/${name}/present${query}`;

async function open(page, name = 'sums', { size = [1600, 900], hash = '', scripts = true, consent = true, motion = 'reduce' } = {}) {
    await page.setViewportSize({ width: size[0], height: size[1] });
    await page.emulateMedia({ reducedMotion: motion });

    if (consent) {
        await page.addInitScript(() => localStorage.setItem('edugames:cookie-consent', JSON.stringify({ version: '9999', analytics: false })));
    }

    await page.goto('about:blank');
    await page.goto(`${addressOf(name, scripts ? '' : '?plain')}${hash}`);

    if (scripts) {
        await page.waitForSelector('.lesson-ready', { state: 'attached' });
    }
}

const at = (page) => page.locator('[data-part="count"]').textContent();
const press = async (page, ...keys) => {
    for (const key of keys) {
        await page.keyboard.press(key);
    }
};
const current = (page, selector = '') => page.locator(`.ls-on ${selector}`.trim());
const go = (page, number) => page.evaluate((target) => {
    location.hash = `#s=${target}`;
}, number).then(() => page.waitForSelector(`.ls-on[data-slide="${number}"]`));

test('every slide of both invented lessons fits at every size', async ({ browser }) => {
    expect(await measureLesson(browser, { ...measured('sums'), cut: html('cut') })).toEqual([]);
    expect((await measureLesson(browser, measured('words'))).map((problem) => Object.values(problem).join(' '))).toEqual([]);
});

test('one line too much is refused with the number of the slide', async ({ browser }) => {
    const problems = await measureLesson(browser, measured('crowded'), SIZES.slice(0, 4));

    expect([...new Set(problems.map(({ slide }) => slide))]).toEqual(['zq-rule-5']);
    expect(new Set(problems.map(({ size }) => size)).size).toBe(4);
    expect(problems[0].text).toMatch(/^the card is \d+ units taller than its free box$/);
});

for (const [name, style, size, message] of [
    ['small text', '.ls-k-goals .ls-lines * { font-size: 17px !important }', [390, 844], /^text is smaller than 18 px/],
    ['a line that runs out sideways', '.ls-k-goals .ls-lines { width: 140% }', [390, 844], /^runs out of the card sideways/],
    ['a line that runs out sideways on a wide screen', '.ls-k-goals .ls-lines { width: 140% }', [1600, 900], /^runs out of the card sideways/],
]) {
    test(`the check refuses ${name}`, async ({ browser }) => {
        const problems = await measureLesson(browser, measured('sums', `<style>${style}</style>`), [size]);

        expect([...new Set(problems.map(({ slide }) => slide))]).toEqual(['zq-goals-3']);
        expect(problems[0].text).toMatch(message);
    });
}

test('the check refuses a picture that is not there', async ({ browser }) => {
    const lesson = measured('sums');
    lesson.full = lesson.full.replaceAll('orchard-think-v1.webp', 'orchard-gone-v1.webp');
    const problems = await measureLesson(browser, lesson, [[1600, 900]]);

    expect(problems.map(({ text }) => text)).toContain('there is no picture /images/lessons/orchard-gone-v1.webp');
});

test('the check refuses a page in another language than its lesson', async ({ browser }) => {
    const lesson = { full: html('cut'), slides: idsOf('cut') };

    expect(await measureLesson(browser, { ...lesson, language: 'uz' }, [[1600, 900]])).toEqual([]);
    expect((await measureLesson(browser, { ...lesson, language: 'de' }, [[1600, 900]])).map(({ text }) => text)).toContain('the page speaks uz and the lesson de');
});

test('steps open one at a time and going back shows everything', async ({ page }) => {
    await open(page);
    await press(page, 'ArrowRight');
    expect(await at(page)).toBe('2 / 16');
    await expect(current(page, '.ls-answer')).toHaveClass(/ls-later/);
    await expect(current(page, '.ls-answer')).not.toBeVisible();
    await press(page, ' ');
    await expect(current(page, '.ls-answer')).toBeVisible();
    await expect(page.locator('[data-part="said"]')).toContainText('3 ta guruh');
    await press(page, 'PageDown', 'ArrowRight', 'ArrowRight');
    expect(await at(page)).toBe('3 / 16');
    expect(await current(page, '.ls-later').count()).toBe(1);
    await press(page, 'ArrowLeft', 'ArrowLeft');
    expect(await at(page)).toBe('2 / 16');
    expect(await current(page, '.ls-later').count()).toBe(0);
    await press(page, 'End');
    expect(await at(page)).toBe('16 / 16');
    await press(page, 'Home', 'ArrowLeft', 'PageUp');
    expect(await at(page)).toBe('1 / 16');
});

test('the first press on a group slide moves the same things into their groups', async ({ page }) => {
    await open(page, 'sums', { hash: '#s=4' });
    const table = current(page, '.ls-table');
    await expect(table.locator('.ls-thing')).toHaveCount(14);
    await expect(table).toHaveClass(/ls-wait/);
    const loose = await table.locator('.ls-thing').first().boundingBox();
    await press(page, 'ArrowRight');
    await expect(table).not.toHaveClass(/ls-wait/);
    expect((await table.locator('.ls-thing').first().boundingBox()).x).not.toBe(loose.x);
    await expect(table.locator('.ls-tray')).toHaveCount(4);
});

test('the address keeps the slide and a reload returns to it', async ({ page }) => {
    await open(page, 'sums', { hash: '#s=6' });
    expect(await at(page)).toBe('6 / 16');
    await press(page, 'ArrowLeft');
    expect(new URL(page.url()).hash).toBe('#s=5');
    await page.reload();
    await page.waitForSelector('.lesson-ready', { state: 'attached' });
    expect(await at(page)).toBe('5 / 16');
    await page.goto('about:blank');
    await page.goto(`${addressOf('sums')}#s=900`);
    await expect(page.locator('[data-part="count"]')).toHaveText('16 / 16');
});

test('one lesson is one page view', async ({ page }) => {
    expect(FIXTURE.notice).toContain('replaceState');
    await page.addInitScript(() => {
        window.counted = 0;
        ['pushState', 'replaceState'].forEach((name) => {
            history[name] = function (...values) {
                window.counted += 1;

                return History.prototype[name].apply(this, values);
            };
        });
    });
    await open(page);
    await press(page, 'ArrowRight', 'ArrowRight', 'ArrowRight', 'End', 'ArrowLeft', 'Home');
    expect(await page.evaluate(() => window.counted)).toBe(0);
    expect(await page.evaluate(() => history.length)).toBeLessThanOrEqual(2);
});

test('a held key and a key with Ctrl, Alt or Meta do nothing', async ({ page }) => {
    await open(page);
    await page.keyboard.down('ArrowRight');
    await page.keyboard.down('ArrowRight');
    await page.keyboard.down('ArrowRight');
    await page.keyboard.up('ArrowRight');
    expect(await at(page)).toBe('2 / 16');
    await expect(current(page, '.ls-answer')).not.toBeVisible();

    for (const combination of ['Control+End', 'Alt+End', 'Meta+End']) {
        await press(page, combination);
        expect(await at(page), combination).toBe('2 / 16');
    }
});

test('space on a button and every key in a field belong to it, the other keys move the lesson', async ({ page }) => {
    await open(page, 'sums', { hash: '#s=9' });
    await current(page, '[data-option]').nth(0).focus();
    await press(page, ' ');
    expect(await at(page)).toBe('9 / 16');
    await expect(current(page, '[data-option]').nth(0)).toHaveClass(/ls-no/);
    await expect(current(page, '[data-right]')).not.toHaveClass(/ls-yes/);
    await press(page, 'ArrowRight');
    await expect(current(page, '[data-right]')).toHaveClass(/ls-yes/);
    await page.locator('[data-part="grid"]').focus();
    await press(page, 'Home');
    expect(await at(page)).toBe('1 / 16');
    await page.locator('[data-part="exit"]').focus();
    await press(page, 'End');
    expect(await at(page)).toBe('16 / 16');
    await page.locator('[data-part="grid"]').focus();
    await press(page, 'o');
    await expect(page.locator('[data-part="over"]')).toBeVisible();
    await press(page, 'ArrowRight', 'End');
    expect(await at(page)).toBe('16 / 16');
    await press(page, 'Escape');
    await go(page, 8);
    await page.evaluate(() => {
        const field = document.createElement('textarea');
        document.querySelector('[data-part="bar"]').append(field);
        field.focus();
    });
    await page.keyboard.type(' of');
    expect(await page.locator('textarea').inputValue()).toBe(' of');
    expect(await at(page)).toBe('8 / 16');
    await expect(page.locator('[data-part="over"]')).toBeHidden();
});

test('keys still move the lesson after a press with the mouse', async ({ page }) => {
    await open(page, 'sums', { hash: '#s=9' });
    await current(page, '[data-option]').nth(2).click();
    await page.locator('[data-part="sound"]').click();
    await press(page, ' ');
    await expect(current(page, '[data-right]')).toHaveClass(/ls-yes/);
    await press(page, ' ');
    expect(await at(page)).toBe('10 / 16');
});

test('a wrong answer leaves the others pressable and Next shows the right one', async ({ page }) => {
    await page.addInitScript(() => {
        window.played = [];
        HTMLMediaElement.prototype.play = function () {
            window.played.push(this.src.includes('true') ? 'true' : 'false');

            return Promise.resolve();
        };
    });
    await open(page, 'sums', { hash: '#s=8' });
    expect(sent.filter(({ file }) => file.endsWith('.mp3'))).toEqual([]);
    await go(page, 9);
    const options = current(page, '[data-option]');
    await expect(current(page, '.ls-why')).not.toBeVisible();
    await options.nth(0).click();
    await expect(options.nth(0)).toHaveClass(/ls-no/);
    await expect(options.nth(0).locator('.ls-sign, svg').first()).toBeVisible();
    await expect(current(page, '.ls-why')).toContainText('ortgani katta');
    await options.nth(2).click();
    await expect(current(page, '.ls-why')).toContainText('ortgani boshqa');
    await options.nth(1).click();
    await expect(options.nth(1)).toHaveClass(/ls-yes/);
    await expect(current(page, '.ls-why')).toContainText('7 · 8 + 2 = 58');
    await expect(page.locator('[data-part="said"]')).toContainText('7 · 8 + 2 = 58');
    expect(await page.evaluate(() => window.played)).toEqual(['false', 'false', 'true']);

    await go(page, 13);
    await page.locator('[data-part="forward"]').click();
    expect(await at(page)).toBe('13 / 16');
    await expect(current(page, '[data-right]')).toHaveClass(/ls-yes/);
    await expect(current(page, '.ls-why')).toContainText('Bu juft son');
});

test('the sound can be switched off and stays off', async ({ page }) => {
    await page.addInitScript(() => {
        window.played = 0;
        HTMLMediaElement.prototype.play = function () {
            window.played += 1;

            return Promise.resolve();
        };
    });
    await open(page, 'sums', { hash: '#s=9' });
    const sound = page.locator('[data-part="sound"]');
    await expect(sound).toHaveAttribute('aria-pressed', 'true');
    await press(page, 'm');
    await expect(sound).toHaveAttribute('aria-pressed', 'false');
    await current(page, '[data-option]').nth(0).click();
    expect(await page.evaluate(() => window.played)).toBe(0);
    await page.reload();
    await page.waitForSelector('.lesson-ready', { state: 'attached' });
    await expect(sound).toHaveAttribute('aria-pressed', 'false');
    await press(page, 'm');
    await current(page, '[data-option]').nth(0).click();
    expect(await page.evaluate(() => window.played)).toBe(1);
});

test('the proof names the sentence of the passage', async ({ page }) => {
    await open(page, 'words', { hash: '#s=11' });
    await expect(current(page, '[data-proof]')).not.toBeVisible();
    await current(page, '[data-option]').nth(0).click();
    await expect(current(page, '[data-proof]')).not.toBeVisible();
    await current(page, '[data-right]').click();
    await expect(current(page, '[data-proof]')).toContainText("Kulrang o'rdak ko'lmak yonida to'xtadi.");
});

test('the proof stays when the size is counted again after a right answer', async ({ page }) => {
    await open(page, 'words', { hash: '#s=11' });
    await current(page, '[data-right]').click();
    await expect(current(page, '[data-proof]')).toBeVisible();
    const { width, height } = page.viewportSize();
    await page.setViewportSize({ width: width - 180, height });
    await page.waitForTimeout(300);
    await expect(current(page, '[data-proof]')).toBeVisible();
});

test('equal jumps are drawn in a lesson without a live scene', async ({ page }) => {
    await open(page, 'sums', { hash: '#s=6' });
    const jumps = current(page, '[data-jump]');
    await expect(jumps).toHaveCount(5);

    for (const stands of [1, 4]) {
        await press(page, 'ArrowRight');
        await expect(current(page, '[data-jump].ls-jumped')).toHaveCount(stands);
    }

    while (await current(page, '.ls-later').count() > 0) {
        await press(page, 'ArrowRight');
    }

    await expect(current(page, '[data-jump].ls-jumped')).toHaveCount(await jumps.count());
    await expect(jumps.last()).toHaveCSS('opacity', '1');
});

test('the clock of a task counts on its own', async ({ page }) => {
    await page.clock.install();
    await open(page, 'sums', { hash: '#s=12' });
    const left = current(page, '[data-clock-left]');
    const run = current(page, '[data-clock="run"]');
    await expect(left).toHaveText('2:00');
    await run.click();
    await page.clock.runFor(30000);
    await expect(left).toHaveText('1:30');
    await expect(page.locator('[data-part="time"]')).toHaveText('0:00');
    await run.click();
    await page.clock.runFor(30000);
    await expect(left).toHaveText('1:30');
    await current(page, '[data-clock="more"]').click();
    await expect(left).toHaveText('2:30');
    await run.click();
    await page.clock.runFor(151000);
    await expect(left).toHaveText('Vaqt tugadi');
    await expect(current(page, '[data-clock-face]')).toHaveClass(/ls-end/);
    await expect(page.locator('[data-part="said"]')).toHaveText('Vaqt tugadi');
});

test('the time of the lesson counts from the first press', async ({ page }) => {
    await page.clock.install();
    await open(page);
    await page.clock.runFor(20000);
    await expect(page.locator('[data-part="time"]')).toHaveText('0:00');
    await press(page, 'ArrowRight');
    await page.clock.runFor(65000);
    await expect(page.locator('[data-part="time"]')).toHaveText('1:05');
});

test('controls hide when nothing moves, but not over a question, the overview or a focused control', async ({ page }) => {
    await page.clock.install();
    await open(page);
    const deck = page.locator('[data-lesson-deck]');
    await page.clock.runFor(3100);
    await expect(deck).toHaveClass(/is-idle/);
    await page.mouse.move(300, 300);
    await expect(deck).not.toHaveClass(/is-idle/);
    await press(page, 'o');
    await page.clock.runFor(5000);
    await expect(deck).not.toHaveClass(/is-idle/);
    await press(page, 'Escape');
    await go(page, 9);
    await page.clock.runFor(5000);
    await expect(deck).not.toHaveClass(/is-idle/);
    await current(page, '[data-right]').click();
    await page.clock.runFor(3100);
    await expect(deck).toHaveClass(/is-idle/);
    await go(page, 10);
    await page.locator('[data-part="grid"]').focus();
    await press(page, 'Shift');
    await page.clock.runFor(5000);
    await expect(deck).not.toHaveClass(/is-idle/);
});

test('the overview shows every slide and gives the focus back', async ({ page }) => {
    await open(page);
    await press(page, 'o');
    const tiles = page.locator('[data-tiles] button');
    await expect(tiles).toHaveCount(16);
    await expect(tiles.nth(0)).toBeFocused();
    await expect(tiles.nth(0)).toHaveAttribute('aria-current', 'true');
    await tiles.nth(5).click();
    expect(await at(page)).toBe('6 / 16');
    await expect(page.locator('[data-part="over"]')).toBeHidden();
    await press(page, 'ArrowRight');
    expect(await current(page, '.ls-later').count()).toBe(2);
    await press(page, 'o', 'Escape');
    await expect(page.locator('[data-part="over"]')).toBeHidden();
    await expect(page.locator('[data-lesson-deck]')).toBeFocused();
});

test('the closed part is one slide and one tile', async ({ page }) => {
    await open(page, 'cut');
    await press(page, 'o');
    await expect(page.locator('[data-tiles] button')).toHaveCount(5);
    await expect(page.locator('[data-tiles] button').last()).toContainText('Yana 12 ta slayd');
    await page.locator('[data-tiles] button').last().click();
    expect(await at(page)).toBe('5 / 16');
    await expect(page.locator('[data-part="forward"]')).toBeDisabled();
    await expect(current(page, 'a[href="/uz/pricing"]')).toBeVisible();
    await expect(current(page, 'a[href="/uz/login"]')).toBeVisible();
    await press(page, 'ArrowRight', 'End');
    expect(await at(page)).toBe('5 / 16');
    await expect(page.locator('[data-print="plan"]')).toHaveCount(0);
});

test('focus never falls to the body', async ({ page }) => {
    await open(page, 'words', { hash: '#s=9' });
    const held = () => page.evaluate(() => document.activeElement !== document.body);

    for (let step = 0; step < 3; step += 1) {
        await current(page, `.ls-screen-only [data-piece="${step}"]`).focus();
        await press(page, 'Enter');
        await current(page, `.ls-screen-only [data-place="${step}"]`).focus();
        await press(page, 'Enter');
        expect(await held(), `pair ${step}`).toBe(true);
    }

    await page.locator('[data-part="back"]').focus();

    for (let step = 0; step < 9; step += 1) {
        await press(page, 'Enter');
        expect(await held(), `back ${step}`).toBe(true);
    }

    expect(await at(page)).toBe('1 / 15');
    await go(page, 9);
    await press(page, 'ArrowRight', 'ArrowRight');
    expect(await held()).toBe(true);
});

test('baskets, pairs and an order are solved by pressing', async ({ page }) => {
    await open(page, 'words', { hash: '#s=8' });
    const piece = (text) => current(page, '.ls-screen-only [data-piece]').filter({ hasText: text });
    const place = (index) => current(page, `.ls-screen-only [data-place="${index}"]`);

    const pool = await current(page, '.ls-screen-only .ls-pool').boundingBox();
    expect((await current(page, '.ls-screen-only .ls-baskets').boundingBox()).y - pool.y - pool.height).toBeGreaterThan(8);
    await piece('iliq').click();
    await expect(piece('iliq')).toHaveAttribute('aria-pressed', 'true');
    await place(0).click();
    await expect(piece('iliq')).toHaveClass(/ls-bad/);
    await expect(piece('iliq')).not.toHaveClass(/ls-bad/, { timeout: 3000 });
    await place(1).click();
    await expect(current(page, '.ls-screen-only .ls-ok')).toHaveCount(1);
    await press(page, 'ArrowRight');
    await expect(current(page, '.ls-screen-only .ls-ok')).toHaveCount(5);
    expect(await at(page)).toBe('8 / 15');

    await go(page, 9);
    await piece('bulut').click();
    await place(1).click();
    await expect(piece('bulut')).toHaveClass(/ls-bad/);
    await piece('bulut').click();

    for (let index = 0; index < 3; index += 1) {
        await current(page, `.ls-screen-only [data-piece="${index}"]`).click();
        await place(index).click();
    }

    await expect(current(page, '.ls-screen-only .ls-ok')).toHaveCount(6);
    await expect(current(page, '.ls-why')).toBeVisible();

    await go(page, 10);
    await piece('It chopdi').click();
    await expect(piece('It chopdi')).toHaveClass(/ls-bad/);
    await expect(current(page, '.ls-why')).not.toBeVisible();

    for (const text of ['Shabada esdi', "Parranda to'xtadi", 'It chopdi']) {
        await piece(text).click();
    }

    await expect(current(page, '.ls-screen-only .ls-ok')).toHaveCount(3);
    await expect(current(page, '.ls-why')).toBeVisible();
    await press(page, 'ArrowRight');
    expect(await at(page)).toBe('11 / 15');
});

test('a swipe of 60 px moves the lesson and a shorter one does not', async ({ page }) => {
    await open(page, 'sums', { size: [390, 844] });
    const swipe = (from, till) => page.evaluate(([start, end]) => {
        const stage = document.querySelector('[data-part="stage"]');
        const touch = (x) => new Touch({ identifier: 1, target: stage, clientX: x, clientY: 300 });
        stage.dispatchEvent(new TouchEvent('touchstart', { touches: [touch(start)], changedTouches: [touch(start)], bubbles: true }));
        stage.dispatchEvent(new TouchEvent('touchend', { touches: [], changedTouches: [touch(end)], bubbles: true }));
    }, [from, till]);
    await swipe(300, 245);
    expect(await at(page)).toBe('1 / 16');
    await swipe(300, 235);
    expect(await at(page)).toBe('2 / 16');
    await swipe(100, 170);
    expect(await at(page)).toBe('1 / 16');
});

test.describe('with a finger', () => {
    test.use({ hasTouch: true });

    const middle = async (locator) => {
        const box = await locator.boundingBox();

        return [box.x + box.width / 2, box.y + box.height / 2];
    };
    const tap = async (page, locator) => page.touchscreen.tap(...await middle(locator));
    const drag = async (page, [x, y], across) => {
        const client = await page.context().newCDPSession(page);
        await client.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x, y }] });

        for (let step = 1; step <= 6; step += 1) {
            await client.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: x + (across * step) / 6, y }] });
        }

        await client.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
        await client.detach();
    };

    test('a drag of a card is not a swipe, a swipe beside the cards is', async ({ page }) => {
        await open(page, 'words', { hash: '#s=8' });

        for (const [number, across] of [[8, -200], [8, 200], [9, -200], [10, -200], [10, 200]]) {
            await go(page, number);
            await drag(page, await middle(current(page, '.ls-screen-only [data-piece]').last()), across);
            expect(await at(page), `${number} ${across}`).toBe(`${number} / 15`);
            await expect(current(page, '.ls-screen-only .ls-ok')).toHaveCount(0);
        }

        await drag(page, await middle(current(page, '.ls-strip')), 200);
        expect(await at(page)).toBe('9 / 15');
        await go(page, 8);
        await drag(page, await middle(current(page, '.ls-strip')), -200);
        await expect(current(page, '.ls-screen-only .ls-ok')).toHaveCount(5);
    });

    test('the first press on a hidden control only wakes the controls', async ({ page }) => {
        await page.route('**/uz/lessons/belgili-sonlar', (route) => route.fulfill({ contentType: 'text/html', body: '<title>lesson page</title>' }));
        await page.clock.install();
        await open(page, 'sums', { hash: '#s=12' });
        const deck = page.locator('[data-lesson-deck]');
        const hide = async () => {
            await page.clock.runFor(3100);
            await expect(deck).toHaveClass(/is-idle/);
            await expect(page.locator('[data-part="top"]')).toHaveCSS('opacity', '0');
            await expect(page.locator('[data-part="bar"]')).toHaveCSS('opacity', '0');
        };
        const shown = () => expect(page.locator('[data-part="top"]')).toHaveCSS('opacity', '1');

        await hide();
        await tap(page, page.locator('[data-part="forward"]'));
        await shown();
        expect(await at(page)).toBe('12 / 16');
        await tap(page, page.locator('[data-part="forward"]'));
        expect(await at(page)).toBe('13 / 16');

        await go(page, 12);
        await hide();
        await tap(page, current(page, '[data-clock="run"]'));
        await expect(current(page, '[data-clock="run"]')).toHaveText("To'xtatish");

        await hide();
        await tap(page, page.locator('[data-part="exit"]'));
        await shown();
        await expect(deck).toBeFocused();
        await page.locator('[data-part="forward"]').focus();
        await press(page, 'Enter');
        expect(await at(page)).toBe('13 / 16');
        await deck.focus();
        await go(page, 12);
        await hide();
        await tap(page, page.locator('[data-part="exit"]'));
        await shown();
        await tap(page, page.locator('[data-part="exit"]'));
        await expect(page).toHaveTitle('lesson page');
    });

    for (const still of [false, true]) {
        test(`a finger that arrives as a mouse only wakes the controls too${still ? ', without the fade' : ''}`, async ({ page }) => {
            await page.route('**/uz/lessons/belgili-sonlar', (route) => route.fulfill({ contentType: 'text/html', body: '<title>lesson page</title>' }));
            await page.clock.install();
            await open(page, 'sums', { hash: '#s=12' });
            await page.emulateMedia({ reducedMotion: still ? 'reduce' : 'no-preference' });
            const top = page.locator('[data-part="top"]');
            const { x, y, width, height } = await page.locator('[data-part="exit"]').boundingBox();
            const pressExit = () => page.mouse.click(x + width / 2, y + height / 2);
            await page.mouse.move(400, 300);
            await page.clock.runFor(3100);
            await expect(top).toHaveCSS('opacity', '0');

            await pressExit();
            await expect(top).toHaveCSS('opacity', '1');
            expect(await at(page)).toBe('12 / 16');

            await page.mouse.move(400, 300);
            await page.clock.runFor(3100);
            await expect(top).toHaveCSS('opacity', '0');
            await page.mouse.move(500, 300);
            await page.clock.runFor(500);
            await pressExit();
            await expect(page).toHaveTitle('lesson page');
        });
    }

    test('on a phone nothing is hidden, so the first press acts', async ({ page }) => {
        await page.clock.install();
        await open(page, 'sums', { size: [390, 844] });
        await page.clock.runFor(3100);
        await tap(page, page.locator('[data-part="forward"]'));
        expect(await at(page)).toBe('2 / 16');
    });
});

test('a phone on its side shows the whole slide and the whole bar', async ({ page }) => {
    for (const size of LOW) {
        for (const [name, count] of [['sums', 16], ['words', 15], ['cut', 5]]) {
            await open(page, name, { size });

            for (let number = 1; number <= count; number += 1) {
                await go(page, number);
                const seen = await page.evaluate(() => {
                    const frame = document.querySelector('.ls-on');
                    const box = (node) => node.getBoundingClientRect();
                    const picture = box(frame.querySelector('.ls-pic'));
                    const panel = box(frame.querySelector('.ls-panel'));
                    const table = frame.querySelector('.ls-table') !== null;

                    return {
                        scrolls: document.documentElement.scrollHeight > innerHeight || document.documentElement.scrollWidth > innerWidth,
                        next: [box(document.querySelector('[data-part="forward"]')).right <= innerWidth, box(document.querySelector('[data-part="forward"]')).bottom <= innerHeight],
                        top: box(frame).top,
                        bottom: box(frame).bottom <= box(document.querySelector('[data-part="bar"]')).top,
                        card: table ? 1 : panel.width / box(frame).width,
                        hero: table ? picture.width / box(frame).width : (box(frame).width - panel.width) / box(frame).width,
                        targets: [...frame.querySelectorAll('button')].filter((button) => button.getClientRects().length > 0).map((button) => box(button).height),
                    };
                });
                const where = `${size} ${name} ${number}`;
                expect(seen, where).toMatchObject({ scrolls: false, next: [true, true], top: 0, bottom: true });
                expect(seen.card, where).toBeGreaterThanOrEqual(0.45);
                expect(seen.hero, where).toBeGreaterThanOrEqual(0.29);
                expect(Math.min(40, ...seen.targets), where).toBe(40);
            }
        }
    }
});

test('the head of a slide stays in sight while its card scrolls on a phone held sideways', async ({ page }) => {
    await open(page, 'sums', { size: [667, 331], hash: '#s=6' });
    await press(page, 'PageDown', 'PageDown', 'PageDown');
    const seen = await current(page, '.ls-panel').evaluate((panel) => ({
        scrolled: panel.scrollTop,
        head: panel.querySelector('.ls-strip').getBoundingClientRect().top,
        step: panel.querySelector('[data-step="3"]').getBoundingClientRect().bottom <= panel.getBoundingClientRect().bottom,
    }));

    expect(seen.scrolled).toBeGreaterThan(0);
    expect(seen).toMatchObject({ head: 0, step: true });
});

test('a press anywhere in a basket counts, and without a card it says what to do', async ({ page }) => {
    await open(page, 'words', { hash: '#s=8' });
    const basket = (index) => current(page, '.ls-screen-only .ls-basket').nth(index);
    const press = async (index) => {
        const box = await basket(index).boundingBox();
        await page.mouse.click(box.x + box.width / 2, box.y + box.height - 6);
    };
    const hint = current(page, '.ls-hint');
    await expect(hint).toHaveText('Avval kartani, keyin savatni bosing.');
    await expect(hint).toBeVisible();
    await expect(hint).not.toHaveClass(/ls-now/);
    await press(1);
    await expect(hint).toHaveClass(/ls-now/);
    await expect(page.locator('[data-part="said"]')).toHaveText('Avval kartani, keyin savatni bosing.');
    await current(page, '.ls-screen-only [data-piece]').filter({ hasText: 'iliq' }).click();
    await expect(hint).not.toHaveClass(/ls-now/);
    await press(0);
    await expect(hint).toHaveClass(/ls-bad/);
    await expect(hint).toHaveText("Mos kelmadi. Yana bir o'ylab ko'ring.");
    await press(1);
    await expect(basket(1).locator('.ls-ok')).toHaveCount(1);
    await expect(hint).toHaveText('Avval kartani, keyin savatni bosing.');
    expect(await page.locator('button button').count()).toBe(0);
    await page.keyboard.press('ArrowRight');
    await expect(hint).toBeHidden();
    await expect(current(page, '.ls-why')).toBeVisible();

    await go(page, 9);
    await expect(hint).toHaveText("Avval chapdagi kartani, keyin o'ngdagi juftini bosing.");
    await current(page, '.ls-screen-only [data-place="0"]').click();
    await expect(hint).toHaveClass(/ls-now/);
    await go(page, 10);
    await expect(hint).toHaveText("Kartalarni to'g'ri tartibda bosing.");
});

test('the clock of a task runs on while an earlier slide is shown and pauses on the way forward', async ({ page }) => {
    await page.clock.install();
    await open(page, 'sums', { hash: '#s=12' });
    const task = page.locator('[data-slide="12"]');
    const left = task.locator('[data-clock-left]');
    const run = task.locator('[data-clock="run"]');
    await expect(run).toHaveText('Boshlash');
    await run.click();
    await page.clock.runFor(30000);
    await run.click();
    await expect(run).toHaveText('Davom ettirish');
    await run.click();
    await press(page, 'ArrowLeft', 'ArrowLeft', 'ArrowRight');
    expect(await at(page)).toBe('11 / 16');
    await page.clock.runFor(30000);
    await expect(left).toHaveText('1:00');
    await press(page, 'ArrowRight');
    await expect(run).toHaveText("To'xtatish");
    await press(page, 'ArrowRight');
    expect(await at(page)).toBe('13 / 16');
    await page.clock.runFor(30000);
    await expect(left).toHaveText('1:00');
    await expect(run).toHaveText('Davom ettirish');
    await press(page, 'ArrowLeft');
    await run.click();
    await go(page, 5);
    await go(page, 14);
    await page.clock.runFor(10000);
    await expect(left).toHaveText('1:00');
    await go(page, 12);
    await run.click();
    await go(page, 5);
    await page.clock.runFor(61000);
    expect(await at(page)).toBe('5 / 16');
    await expect(page.locator('[data-part="said"]')).toHaveText('Vaqt tugadi');
    await expect(run).toHaveText('Boshlash');
});

test('Back gives a sorting task back as far as the class had come', async ({ page }) => {
    await open(page, 'words');

    for (const number of [8, 9, 10]) {
        await go(page, number);
        const sort = current(page, '.ls-screen-only');
        await sort.locator('[data-piece="0"]').click();

        if (number < 10) {
            await sort.locator('[data-place="0"]').click();
        }

        await expect(sort.locator('.ls-ok')).toHaveCount(number === 9 ? 2 : 1);
        const before = await sort.evaluate((node) => node.innerHTML);
        await press(page, 'PageDown');
        await expect(sort.locator('[data-piece]')).toHaveCount(0);
        await press(page, 'PageUp');
        expect(await at(page)).toBe(`${number} / 15`);
        expect(await sort.evaluate((node) => node.innerHTML), `${number}`).toBe(before);
        await expect(current(page, '.ls-hint')).toBeVisible();
    }
});

test('Back takes back what Next has just opened, once and for five seconds', async ({ page }) => {
    await page.clock.install();
    await open(page, 'sums');
    const said = page.locator('[data-part="said"]');
    const back = page.locator('[data-part="back"]');
    const forward = page.locator('[data-part="forward"]');
    const markup = () => current(page, '.ls-panel').evaluate((node) => node.innerHTML);

    for (const number of [2, 4, 6, 8, 9, 13]) {
        await go(page, number);
        await expect(said).toContainText(`${number}-slayd`);
        const [before, words] = [await markup(), await said.textContent()];
        await forward.click();
        expect(await markup(), `${number}`).not.toBe(before);
        await back.click();
        expect(await at(page)).toBe(`${number} / 16`);
        expect(await markup(), `${number}`).toBe(before);
        await expect(said).toHaveText(words);
        await expect(forward).toHaveText('Keyingi');
        await back.click();
        expect(await at(page)).toBe(`${number - 1} / 16`);
    }

    await go(page, 9);
    await forward.click();
    await page.clock.runFor(5100);
    await press(page, 'ArrowLeft');
    expect(await at(page)).toBe('8 / 16');

    await go(page, 13);
    await current(page, '[data-option]').nth(0).click();
    await forward.click();
    await press(page, 'ArrowLeft');
    expect(await at(page)).toBe('13 / 16');
    await expect(current(page, '[data-option]').nth(0)).toHaveClass(/ls-no/);
    await expect(current(page, '[data-right]')).not.toHaveClass(/ls-yes/);
    await expect(current(page, '.ls-why')).toContainText('Bu toq son');
    await current(page, '[data-right]').click();
    await press(page, 'ArrowLeft');
    expect(await at(page)).toBe('12 / 16');
    await go(page, 13);
    await expect(current(page, '[data-right]')).toHaveClass(/ls-yes/);

    posted = [];
    await press(page, 'End', 'ArrowRight', 'ArrowLeft', 'ArrowRight');
    await expect.poll(() => posted.map(([, body]) => body.metric)).toEqual(['finish']);
});

test('the first Tab goes to the slide and the arrows work after an answer by keyboard', async ({ page }) => {
    await open(page, 'sums', { hash: '#s=9' });
    await press(page, 'Tab');
    await expect(current(page, '[data-option="0"]')).toBeFocused();
    await press(page, 'Tab', 'Enter');
    await expect(current(page, '[data-right]')).toHaveClass(/ls-yes/);
    await press(page, 'ArrowRight');
    expect(await at(page)).toBe('10 / 16');
    await press(page, 'ArrowLeft', 'Tab', 'Tab', 'Tab', 'Tab', 'Tab');
    await expect(page.locator('[data-part="exit"]')).toBeFocused();
    expect(await page.locator('[tabindex]:not([tabindex="-1"])').count()).toBe(0);
});

const withSentences = (page) => page.route('**/uz/lessons/words/present', (route) => route.fulfill({
    contentType: 'text/html; charset=utf-8',
    body: html('words').replaceAll('ls-pool ls-small', 'ls-pool').replaceAll('ls-baskets ls-small', 'ls-baskets'),
}));

test('cards are written large and their border can be seen', async ({ page }) => {
    await withSentences(page);
    await open(page, 'words', { hash: '#s=8' });
    const units = (selector) => current(page, selector).first().evaluate((node) => (parseFloat(getComputedStyle(node).fontSize) * 1600) / node.closest('.ls-frame').clientWidth);
    const contrast = (selector) => current(page, selector).first().evaluate((node) => {
        const [red, green, blue] = getComputedStyle(node).borderTopColor.match(/\d+/g).map((part) => part / 255).map((part) => (part <= 0.03928 ? part / 12.92 : ((part + 0.055) / 1.055) ** 2.4));

        return 1.05 / (0.2126 * red + 0.7152 * green + 0.0722 * blue + 0.05);
    });
    expect(Math.round(await units('.ls-pool .ls-piece'))).toBeGreaterThanOrEqual(34);
    expect(await contrast('.ls-pool .ls-piece')).toBeGreaterThanOrEqual(3);
    await press(page, 'ArrowRight');
    expect(Math.round(await units('.ls-screen-only .ls-ok'))).toBeGreaterThanOrEqual(34);
    await go(page, 11);
    expect(await contrast('[data-option]')).toBeGreaterThanOrEqual(3);
});

test('everything that is pressed on a small screen is 44 px high', async ({ page }) => {
    await withSentences(page);

    for (const size of [[768, 1024], [390, 844], [360, 740], ...LOW]) {
        for (const [name, numbers] of [['sums', [8, 9, 12, 13]], ['words', [8, 9, 10, 11, 14]]]) {
            await open(page, name, { size });

            for (const number of numbers) {
                await go(page, number);
                const heights = await current(page, 'button:visible').evaluateAll((nodes) => nodes.map((node) => Math.round(node.getBoundingClientRect().height * 10) / 10));
                expect(heights.length).toBeGreaterThan(1);
                expect(Math.min(...heights), `${size} ${name} ${number}`).toBeGreaterThanOrEqual(44);
            }
        }
    }
});

test('a press on a phone brings the baskets and the reason into view', async ({ page }) => {
    const hidden = (selector) => current(page, selector).evaluateAll((nodes) => Math.round(Math.max(...nodes.map((node) => node.getBoundingClientRect().bottom)) - document.querySelector('[data-part="bar"]').getBoundingClientRect().top));
    await open(page, 'words', { size: [360, 480], hash: '#s=8' });
    expect(await hidden('.ls-screen-only [data-place]')).toBeGreaterThan(0);
    await current(page, '.ls-screen-only [data-piece]').first().evaluate((node) => node.click());
    expect(await hidden('.ls-screen-only .ls-basket')).toBeLessThanOrEqual(0);

    for (const size of [[360, 520], [667, 331]]) {
        for (const option of [0, 1]) {
            await open(page, 'words', { size, hash: '#s=11' });
            await current(page, '[data-option]').nth(option).evaluate((node) => node.click());
            expect(await hidden('.ls-why'), `${size} ${option}`).toBeLessThanOrEqual(0);
        }
    }
});

test('a step is announced without its number and an answered option says how it was', async ({ page }) => {
    await open(page, 'sums', { hash: '#s=6' });
    await press(page, 'ArrowRight');
    await expect(page.locator('[data-part="said"]')).toHaveText(/^To'qqiztadan sakraymiz\./);
    await go(page, 9);
    const names = () => current(page, '.ls-options').ariaSnapshot();
    expect(await names()).not.toContain("o'g'ri");
    await current(page, '[data-option="0"]').click();
    await expect(current(page, '.ls-options').getByRole('button', { name: /^A.*Noto'g'ri$/ })).toHaveCount(1);
    await current(page, '[data-right]').click();
    await expect(current(page, '.ls-options').getByRole('button', { name: /^B.* To'g'ri$/ })).toHaveCount(1);
    await expect(current(page, '.ls-options').getByRole('button', { name: /^[CD].*o'g'ri/ })).toHaveCount(0);
});

test('the overview uses the whole height of an upright tablet', async ({ page }) => {
    await open(page, 'sums', { size: [768, 1024] });
    await press(page, 'o');
    const box = await page.locator('[data-part="over"]').boundingBox();
    expect(box.height).toBeGreaterThan(900);
    expect(box.y + box.height).toBeLessThanOrEqual((await page.locator('[data-part="bar"]').boundingBox()).y);
    await page.locator('[data-tiles] button').last().click();
    expect(await at(page)).toBe('16 / 16');
});

test('nothing moves by itself with reduced motion', async ({ page }) => {
    await open(page, 'sums', { hash: '#s=3' });
    await press(page, 'ArrowLeft', 'ArrowRight');
    const moving = () => page.evaluate(() => document.getAnimations().length);
    expect(await moving()).toBe(0);
    await go(page, 4);
    await press(page, 'ArrowRight');
    expect(await moving()).toBe(0);
    await page.emulateMedia({ reducedMotion: 'no-preference' });
    await press(page, 'End');
    expect(await moving()).toBeGreaterThan(0);
});

test('the controls stay inside the screen and can be pressed with a finger', async ({ page }) => {
    for (const size of [...SIZES, [844, 390], [700, 900]]) {
        await open(page, 'draft', { size, hash: '#s=9' });
        const boxes = await page.locator('.lesson-top > *:visible, .lesson-bar > *:visible').evaluateAll((nodes) => nodes.map((node) => {
            const { left, top, right, bottom } = node.getBoundingClientRect();

            return { name: node.dataset.part ?? node.className, button: node.matches('button, a'), left, top, right, bottom };
        }));

        for (const [index, box] of boxes.entries()) {
            expect(box.left >= 0 && box.right <= size[0] && box.bottom <= size[1], `${size}: ${box.name}`).toBe(true);
            expect(box.button && (box.bottom - box.top < 44 || box.right - box.left < 44), `${size}: ${box.name} is small`).toBe(false);
            boxes.slice(index + 1).forEach((other) => {
                const apart = box.right <= other.left || other.right <= box.left || box.bottom <= other.top || other.bottom <= box.top;
                expect(apart, `${size}: ${box.name} and ${other.name}`).toBe(true);
            });
        }
    }
});

test('the cookie notice never covers the button that moves the lesson', async ({ page }) => {
    for (const size of [[1366, 768], [390, 844], [360, 740], ...LOW]) {
        await open(page, 'sums', { size, consent: false });
        await page.evaluate(() => localStorage.clear());
        await expect(page.locator('#cookieConsentBanner')).toBeVisible();
        const notice = await page.locator('.edugames-cookie-consent__card').boundingBox();
        const bar = await page.locator('[data-part="bar"]').boundingBox();
        expect(bar.y + 44, `${size}`).toBeLessThanOrEqual(notice.y + 1);
        await page.locator('[data-part="forward"]').click({ timeout: 3000 });
        expect(await at(page)).toBe('2 / 16');
    }
});

test('without the script every slide stands open one under another', async ({ page }) => {
    await open(page, 'sums', { scripts: false });
    await page.waitForFunction(() => !document.documentElement.classList.contains('lesson-live'));
    const slides = page.locator('.lesson-slides > [data-slide]');
    await expect(slides).toHaveCount(16);

    for (let index = 0; index < 16; index += 1) {
        await expect(slides.nth(index)).toBeVisible();
    }

    await expect(page.locator('[data-slide="6"]')).toContainText("Son o'qida to'rtta teng sakrash");
    await expect(page.locator('[data-slide="2"] .ls-answer')).toBeVisible();
    await expect(page.locator('[data-part="bar"]')).toBeHidden();
    await expect(page.locator('[data-part="exit"]')).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
});

const printed = { width: 1047, height: 700 };
const smallest = (page, root) => page.locator(root).evaluate((node) => Math.min(...[...node.querySelectorAll('*')]
    .filter((child) => child.getClientRects().length > 0 && !child.closest('svg') && [...child.childNodes].some((text) => text.nodeType === 3 && text.data.trim() !== ''))
    .map((child) => parseFloat(getComputedStyle(child).fontSize) * 0.75)));
const pagesOf = async (page) => ((await page.pdf({ preferCSSPageSize: true, printBackground: true })).toString('latin1').match(/\/Type\s*\/Page\b(?!s)/g) ?? []).length;

for (const [name, count, answers] of [
    ['sums', 16, ['3 ta guruh, 2 ta ortadi', '46 : 5 = 9 (qold. 1)', '7 · 8 + 2 = 58', 'Bu juft son', 'Endi sonlar tartibda']],
    ['words', 15, ['Buni matndan bilamiz', 'U iliq edi', 'Uni gapdan bilamiz', 'Matnda:', 'Juftlar matndagidek']],
]) {
    test(`${name}: one slide a page without answers`, async ({ page }) => {
        await open(page, name, { hash: '#s=9' });
        await current(page, ':is([data-right], .ls-screen-only [data-piece="0"])').first().click();
        expect(await pagesOf(page)).toBe(count);
        await page.emulateMedia({ media: 'print', reducedMotion: 'reduce' });
        await page.setViewportSize(printed);
        const text = await page.locator('body').innerText();

        for (const answer of answers) {
            expect(text).not.toContain(answer);
        }

        expect(text).not.toContain('Eslatma');
        expect(text).not.toContain('Keyingi');
        expect(await page.locator('.ls-slide .ls-mark:visible').count()).toBe(count);
        const marked = await page.locator('.lesson-deck .ls-slide:not(.ls-k-mistake) :is(.ls-ok, .ls-yes):visible').evaluateAll((nodes) => nodes.map((node) => getComputedStyle(node).backgroundColor));
        expect(marked.filter((colour) => colour !== 'rgb(255, 255, 255)')).toEqual([]);
        expect(await page.locator('.ls-options em:visible, .ls-options svg:visible, .ls-k-quiz .ls-why:visible').count()).toBe(0);
        expect(await smallest(page, '.lesson-slides')).toBeGreaterThanOrEqual(9.5);

        const outside = await page.evaluate(() => [...document.querySelectorAll('.lesson-slides .ls-slide')].filter((slide) => {
            const box = slide.getBoundingClientRect();

            return [...slide.querySelectorAll('.ls-panel > *')].some((part) => part.getBoundingClientRect().bottom > box.bottom + 1 || part.getBoundingClientRect().right > box.right + 1);
        }).length);
        expect(outside).toBe(0);
    });
}

test('the lesson plan is a sheet of its own with notes and answers', async ({ page }) => {
    await page.addInitScript(() => {
        window.print = () => {
            window.asked = document.documentElement.dataset.print;
        };
    });
    await open(page);
    await press(page, 'o');
    await page.locator('[data-print="plan"]').click();
    expect(await page.evaluate(() => window.asked)).toBe('plan');
    const pages = await pagesOf(page);
    expect(pages).toBeGreaterThanOrEqual(1);
    expect(pages).toBeLessThanOrEqual(5);
    await page.evaluate(() => {
        document.documentElement.dataset.print = 'plan';
    });
    await page.emulateMedia({ media: 'print' });
    const text = await page.locator('body').innerText();

    for (const words of ['Eslatma', '46 : 5 = 9 (qold. 1)', '3 ta guruh, 2 ta ortadi']) {
        expect(text).toContain(words);
    }

    await expect(page.locator('.lesson-deck')).toBeHidden();
    expect(await smallest(page, '.lesson-plan')).toBeGreaterThanOrEqual(9.5);
});

const catchPrint = (page) => page.addInitScript(() => {
    window.printed = [];
    window.print = () => {
        window.printed.push(document.documentElement.dataset.print);
        window.dispatchEvent(new Event('afterprint'));
    };
});

test('the lesson page can ask for the plan on paper at once, but not when the plan is closed', async ({ page }) => {
    await catchPrint(page);
    await page.goto(addressOf('sums', '?print=plan'));
    await expect.poll(() => page.evaluate(() => window.printed)).toEqual(['plan']);
    expect(new URL(page.url()).search).toBe('');

    await page.goto(addressOf('cut', '?print=plan'));
    await page.waitForSelector('.lesson-ready', { state: 'attached' });
    await page.evaluate(() => document.fonts.ready);
    expect(await page.evaluate(() => window.printed)).toEqual([]);
});

test('the lesson counts its opening, printing, end, lock and doors, a draft nothing', async ({ page }) => {
    const metrics = () => posted.filter(([kind]) => kind === 'event').map(([, body]) => body.metric);

    await catchPrint(page);
    await open(page, 'sums');
    await expect.poll(metrics).toEqual(['present']);
    await press(page, 'End');
    await expect.poll(metrics).toEqual(['present', 'finish']);
    await press(page, 'Home', 'End', 'o');
    await page.locator('[data-print="slides"]').click();
    await expect.poll(metrics).toEqual(['present', 'finish', 'print']);

    posted = [];
    await open(page, 'cut');
    await press(page, 'End');
    await page.locator('.ls-on .ls-go').evaluate((door) => door.addEventListener('click', (event) => event.preventDefault()));
    await page.locator('.ls-on .ls-go').click();
    await expect.poll(metrics).toEqual(['present', 'lock', 'unlock']);

    posted = [];
    await open(page, 'draft');
    await press(page, 'End');
    await page.waitForTimeout(200);
    expect(metrics()).toEqual([]);
});

test('the end offers the rating once and then leaves for the lesson page', async ({ page }) => {
    await page.route('**/uz/lessons/belgili-sonlar', (route) => route.fulfill({ contentType: 'text/html', body: '<title>lesson page</title>' }));
    await open(page, 'rated');
    await press(page, 'End', 'ArrowRight', 'ArrowRight', 'ArrowRight', 'ArrowRight', 'ArrowRight');
    await expect(page.locator('[data-lesson-rating]')).toBeHidden();
    await page.locator('[data-part="forward"]').click();
    await expect(page.locator('[data-lesson-rating]')).toBeVisible();
    await expect(page.locator('[data-star="1"]')).toBeFocused();
    const last = await at(page);
    await press(page, 'PageUp', 'o', 'p');
    expect(await at(page)).toBe(last);
    await expect(page.locator('[data-lesson-deck]')).not.toHaveClass(/is-pen/);
    await page.waitForTimeout(300);
    await page.locator('[data-star="4"]').click();
    await page.locator('[data-rating-send]').click();
    await expect(page.locator('[data-rating-done]')).toBeVisible();
    expect(posted.filter(([kind]) => kind === 'rating')).toEqual([['rating', { stars: 4, comment: '' }]]);
    await page.waitForTimeout(300);
    await page.locator('[data-rating-done]').click();
    await expect(page).toHaveTitle('lesson page');

    await open(page, 'rated');
    await press(page, 'End', 'ArrowRight', 'ArrowRight', 'ArrowRight', 'ArrowRight', 'ArrowRight');
    await page.locator('[data-part="forward"]').click();
    await expect(page).toHaveTitle('lesson page');
});

test('the way out offers the rating after the last slide only', async ({ page }) => {
    await page.route('**/uz/lessons/belgili-sonlar', (route) => route.fulfill({ contentType: 'text/html', body: '<title>lesson page</title>' }));
    await open(page, 'rated');
    await page.locator('[data-part="exit"]').click();
    await expect(page).toHaveTitle('lesson page');

    await open(page, 'rated');
    await press(page, 'End', 'ArrowRight', 'ArrowRight', 'ArrowRight', 'ArrowRight', 'ArrowRight');
    await page.locator('[data-part="exit"]').click();
    await expect(page.locator('[data-lesson-rating]')).toBeVisible();
    await page.waitForTimeout(300);
    await page.locator('[data-rating-cross]').click();
    await expect(page).toHaveTitle('lesson page');
    expect(posted.filter(([kind]) => kind === 'rating')).toEqual([]);

    await open(page, 'rated');
    await press(page, 'End', 'ArrowRight', 'ArrowRight', 'ArrowRight', 'ArrowRight', 'ArrowRight');
    await page.locator('[data-part="exit"]').click();
    await expect(page).toHaveTitle('lesson page');
});

test('a print asked for from the panel waits for every picture', async ({ page }) => {
    await page.addInitScript(() => {
        window.print = () => {
            window.ready = [...document.querySelectorAll('.ls-pic > img')].every((image) => image.complete && image.naturalWidth > 0);
        };
    });
    await open(page);
    await press(page, 'o');
    await page.locator('[data-print="slides"]').click();
    await page.waitForFunction(() => window.ready !== undefined);
    expect(await page.evaluate(() => window.ready)).toBe(true);
});

test('a picture that does not load leaves a usable slide', async ({ page }) => {
    blocked = 'orchard-path';
    await open(page);
    await press(page, 'ArrowRight', 'ArrowRight', 'ArrowRight');
    expect(await at(page)).toBe('3 / 16');
    await expect(current(page, '.ls-pic > img')).toHaveClass(/ls-missing/);
    await expect(current(page, '.ls-pic > img')).toHaveCSS('opacity', '0');
    expect(await current(page, '.ls-slide').evaluate((node) => getComputedStyle(node).backgroundColor)).toBe(LIGHT_BLUE);
    await expect(current(page, '.ls-card')).toBeVisible();
    await press(page, 'ArrowRight', 'ArrowRight', 'ArrowRight', 'ArrowRight');
    expect(await at(page)).toBe('4 / 16');
});

test('a missing picture is noticed on the slide the address asks for', async ({ page }) => {
    blocked = 'orchard-stream';
    late = '/build/assets/present-';
    await open(page, 'sums', { hash: '#s=6' });
    await expect(current(page, '.ls-pic > img')).toHaveClass(/ls-missing/);
    await press(page, 'End');
    expect(await at(page)).toBe('16 / 16');
});

test('the pictures ahead wait for the first one on a slow line', async ({ page }) => {
    await slowly(page);
    await page.goto(addressOf('sums'), { waitUntil: 'commit' });
    await page.waitForSelector('.lesson-ready', { state: 'attached' });
    await page.waitForFunction(() => [...document.querySelectorAll('.ls-pic > img')].slice(0, 3).every((image) => image.complete && image.naturalWidth > 0));
    const [first, ...ahead] = await page.evaluate(() => [...document.querySelectorAll('.ls-pic > img')].slice(0, 3).map((image) => {
        const { requestStart, responseEnd } = performance.getEntriesByName(image.src)[0];

        return { requestStart, responseEnd };
    }));

    expect(first.responseEnd - first.requestStart).toBeGreaterThan(80);
    ahead.forEach(({ requestStart }) => expect(requestStart).toBeGreaterThanOrEqual(first.responseEnd));
});

const slowly = async (page) => {
    const client = await page.context().newCDPSession(page);
    await client.send('Network.enable');
    await client.send('Network.emulateNetworkConditions', { offline: false, latency: 40, downloadThroughput: (10 * 1024 * 1024) / 8, uploadThroughput: (10 * 1024 * 1024) / 8 });
};

test('a change of slide on a slow line never shows an empty or an enlarged picture', async ({ page }) => {
    await slowly(page);
    await open(page, 'sums', { motion: 'no-preference' });
    await page.waitForFunction(() => [...document.querySelectorAll('.ls-pic > img')].slice(0, 3).every((image) => image.complete && image.naturalWidth > 0));

    for (let number = 1; number < 16; number += 1) {
        const seen = await page.evaluate(async (target) => {
            const frames = [];
            const forward = document.querySelector('[data-part="forward"]');

            while (document.querySelector('.ls-on').dataset.slide !== String(target)) {
                forward.click();
            }

            const started = performance.now();

            while (performance.now() - started < 450) {
                const slide = document.querySelector('.ls-on .ls-slide');
                const image = slide.querySelector('.ls-pic > img');
                const box = image.getBoundingClientRect();
                const room = slide.getBoundingClientRect();
                frames.push({ ready: image.complete && image.naturalWidth > 0, wide: box.width / room.width, ground: getComputedStyle(slide).backgroundColor });
                await new Promise((resolve) => requestAnimationFrame(resolve));
            }

            return frames;
        }, number + 1);

        expect(seen.every(({ ready }) => ready), `slide ${number + 1}`).toBe(true);
        expect(Math.max(...seen.map(({ wide }) => wide))).toBeLessThanOrEqual(1.001);
        expect(new Set(seen.map(({ ground }) => ground))).toEqual(new Set([LIGHT_BLUE]));
        await page.waitForFunction((next) => [...document.querySelectorAll('.ls-pic > img')].slice(0, next).every((image) => image.complete), Math.min(16, number + 3));
    }
});

test('the weight of a lesson stays inside its budget', async ({ page }) => {
    const pictures = (count) => page.waitForFunction((until) => [...document.querySelectorAll('.ls-pic > img')].slice(0, until).every((image) => image.complete && image.naturalWidth > 0), count);
    const total = (list) => list.reduce((sum, { bytes }) => sum + bytes, 0);
    const files = () => sent.filter(({ file }) => !file.endsWith('.mp3'));
    await open(page);
    await pictures(3);
    await page.waitForLoadState('networkidle');
    const start = files();
    const first = start.filter(({ file }) => !/orchard-(table|path)/.test(file));

    for (let number = 2; number <= 16; number += 1) {
        await go(page, number);
        await pictures(number);
    }

    await page.waitForLoadState('networkidle');
    const whole = files();
    console.log(`until the first picture ${total(first)}, with two ahead ${total(start)}, whole lesson ${total(whole)} bytes in ${whole.length} requests`);
    expect(start.filter(({ file }) => file.includes('/lessons/orchard'))).toHaveLength(3);
    expect(whole.filter(({ file }) => file.includes('/lessons/orchard'))).toHaveLength(15);
    expect(whole.filter(({ file }) => /app-[\w-]+\.(js|css)$/.test(file))).toEqual([]);
    expect(whole.map(({ file }) => file).filter((file, index, all) => all.indexOf(file) !== index)).toEqual([]);
    expect(total(first)).toBeLessThanOrEqual(330 * 1024);
    expect(total(start)).toBeLessThanOrEqual(560 * 1024);
    expect(total(whole)).toBeLessThanOrEqual(2.2 * 1024 * 1024);
});
