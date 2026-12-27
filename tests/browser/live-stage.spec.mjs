import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import zlib from 'node:zlib';
import { expect, test } from '@playwright/test';
import { crc16 } from '../../realtime/live/stage/frame-code.js';
import { ANIMALS, LOCALES, SCENES } from '../../realtime/live/stage/state.js';

const STAGE = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../realtime/live/stage');
const CSP = "default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; font-src 'self'; connect-src 'self'";
const TYPES = {
    '.html': 'text/html; charset=utf-8',
    '.js': 'text/javascript; charset=utf-8',
    '.css': 'text/css; charset=utf-8',
    '.json': 'application/json; charset=utf-8',
    '.svg': 'image/svg+xml',
    '.webp': 'image/webp',
    '.woff2': 'font/woff2',
};
const GOLD = [255, 194, 26];

test.use({ viewport: { width: 1920, height: 1080 }, deviceScaleFactor: 1 });
test.describe.configure({ timeout: 90000 });

let server;
let origin;
let answer;
let faults;

test.beforeAll(async () => {
    server = http.createServer((request, response) => {
        const { pathname } = new URL(request.url, 'http://stage.test');
        response.setHeader('Content-Security-Policy', CSP);
        response.setHeader('Cache-Control', 'no-store');
        if (pathname === '/state') {
            answer(response);
            return;
        }
        const file = path.join(STAGE, pathname === '/' ? 'index.html' : path.normalize(pathname));
        if (!file.startsWith(STAGE + path.sep) || !fs.existsSync(file)) {
            response.writeHead(404).end();
            return;
        }
        response.writeHead(200, { 'Content-Type': TYPES[path.extname(file)] });
        fs.createReadStream(file).pipe(response);
    });
    await new Promise((resolve) => { server.listen(0, '127.0.0.1', resolve); });
    origin = `http://127.0.0.1:${server.address().port}`;
});

test.afterAll(async () => {
    server.closeAllConnections();
    await new Promise((resolve) => { server.close(resolve); });
});

test.beforeEach(async ({ page }) => {
    faults = [];
    page.on('console', (message) => faults.push(`console: ${message.text()}`));
    page.on('pageerror', (error) => faults.push(`error: ${error.message}`));
    page.on('request', (request) => {
        if (!request.url().startsWith(`${origin}/`)) {
            faults.push(`outside request: ${request.url()}`);
        }
    });
    await page.addInitScript(() => {
        window.violations = [];
        document.addEventListener('securitypolicyviolation', (event) => window.violations.push(event.violatedDirective));
        const cells = new Array(120).fill(0);
        const { fillRect } = CanvasRenderingContext2D.prototype;
        CanvasRenderingContext2D.prototype.fillRect = function record(x, y, width, height) {
            cells[x / 16] = this.fillStyle === '#ffffff' ? 1 : 0;
            return fillRect.call(this, x, y, width, height);
        };
        window.paintedTick = () => cells.slice(32, 64).reduce((tick, bit) => tick * 2 + bit, 0);
    });
});

const json = (body) => (response) => {
    response.writeHead(200, { 'Content-Type': 'application/json' }).end(JSON.stringify(body));
};

function side(key, n, score, text, options, verdict = null, picked = undefined) {
    const question = text === null ? null : { seq: 1, text, options, answered: verdict !== null, isCorrect: verdict, picked };
    return { alias: { key, n }, bot: true, score, question };
}

function stateOf(scene, overrides = {}, match = {}) {
    const played = scene === 'match' || scene === 'result';
    return {
        v: 1,
        generation: 7,
        tick: 1234567890,
        revision: 3,
        scene,
        locale: 'uz',
        match: played ? {
            id: 'm-4f2a',
            operations: ['+', '-'],
            difficulty: 1,
            limitSec: 60,
            remainingMs: 41200,
            rope: { position: -100, limit: 300 },
            sides: {
                left: side('fox', 12, 7, '7 + 5 = ?', ['11', '12', '13', '14']),
                right: side('owl', 47, 6, '9 - 4 = ?', ['5', '6', '4', '3'], true),
            },
            winner: scene === 'result' ? 'left' : null,
            ...match,
        } : null,
        nextInMs: scene === 'result' || scene === 'break' ? 12000 : null,
        ...overrides,
    };
}

function decodePng(buffer) {
    const width = buffer.readUInt32BE(16);
    const height = buffer.readUInt32BE(20);
    const channels = { 2: 3, 6: 4 }[buffer[25]];
    const parts = [];
    for (let offset = 8; offset < buffer.length;) {
        const length = buffer.readUInt32BE(offset);
        if (buffer.toString('latin1', offset + 4, offset + 8) === 'IDAT') {
            parts.push(buffer.subarray(offset + 8, offset + 8 + length));
        }
        offset += length + 12;
    }
    const raw = zlib.inflateSync(Buffer.concat(parts));
    const stride = width * channels;
    const pixels = Buffer.alloc(stride * height);
    for (let y = 0; y < height; y += 1) {
        const filter = raw[y * (stride + 1)];
        for (let x = 0; x < stride; x += 1) {
            const at = y * stride + x;
            const left = x >= channels ? pixels[at - channels] : 0;
            const up = y > 0 ? pixels[at - stride] : 0;
            const corner = x >= channels && y > 0 ? pixels[at - stride - channels] : 0;
            const guess = left + up - corner;
            const [byLeft, byUp, byCorner] = [Math.abs(guess - left), Math.abs(guess - up), Math.abs(guess - corner)];
            const paeth = byLeft <= byUp && byLeft <= byCorner ? left : byUp <= byCorner ? up : corner;
            const base = [0, left, up, (left + up) >> 1, paeth][filter];
            pixels[at] = raw[y * (stride + 1) + 1 + x] + base;
        }
    }
    const pixel = (x, y) => [...pixels.subarray(y * stride + x * channels, y * stride + x * channels + 3)];
    return { width, height, pixel };
}

function readStrip(image) {
    const bytes = Buffer.alloc(15);
    let impure = 0;
    for (let cell = 0; cell < 120; cell += 1) {
        const first = image.pixel(cell * 16, 1064);
        for (let y = 1064; y < 1080; y += 1) {
            for (let x = cell * 16; x < cell * 16 + 16; x += 1) {
                const colour = image.pixel(x, y);
                if (colour.some((value) => value !== first[0]) || (first[0] !== 0 && first[0] !== 255)) {
                    impure += 1;
                }
            }
        }
        if (first[0] === 255) {
            bytes[cell >> 3] |= 1 << (7 - (cell & 7));
        }
    }
    return {
        impure,
        valid: bytes.readUInt16BE(0) === 0xed6a && bytes.readUInt16BE(13) === 0xaaaa
            && bytes.readUInt16BE(11) === crc16(bytes.subarray(0, 11)),
        generation: bytes.readUInt16BE(2),
        tick: bytes.readUInt32BE(4),
        scene: SCENES[bytes[8]],
        revision: bytes.readUInt16BE(9),
    };
}

const shoot = async (page) => decodePng(await page.screenshot());
const waitForTick = (page, tick) => page.waitForFunction((wanted) => window.paintedTick() === wanted, tick);

async function show(page, state) {
    answer = json(state);
    if (page.url() === 'about:blank') {
        await page.goto(`${origin}/`);
    }
    await waitForTick(page, state.tick);
}

async function expectClean(page) {
    expect(faults).toEqual([]);
    expect(await page.evaluate(() => window.violations)).toEqual([]);
}

test('the strip in the picture carries the served state in every scene', async ({ page }) => {
    const wanted = [
        ['idle', 7, 1234567890, 3],
        ['match', 7, 1234567990, 4],
        ['result', 65535, 1234568090, 65535],
        ['break', 1, 1234568190, 0],
        ['end', 40000, 4294967295, 65539],
    ];
    for (const [scene, generation, tick, revision] of wanted) {
        await show(page, stateOf(scene, { generation, tick, revision }));
        const image = await shoot(page);
        expect([image.width, image.height]).toEqual([1920, 1080]);
        expect(readStrip(image)).toEqual({ impure: 0, valid: true, generation, tick, scene, revision: revision % 65536 });
    }
    await expectClean(page);
});

test('nothing valid is on the strip before the first good state', async ({ page }) => {
    answer = (response) => response.writeHead(503).end();
    await page.goto(`${origin}/`);
    await page.waitForTimeout(1000);
    expect(readStrip(await shoot(page)).valid).toBe(false);
});

test('the strip and the picture always belong to the same state', async ({ page }) => {
    let tick = 2000000000;
    answer = (response) => {
        tick += 1;
        const position = tick % 2 === 0 ? -300 : 300;
        json(stateOf('match', { tick }, { rope: { position, limit: 300 } }))(response);
    };
    await page.goto(`${origin}/`);
    await page.waitForFunction(() => window.paintedTick() > 2000000000);
    const isGold = (colour) => colour.every((value, index) => Math.abs(value - GOLD[index]) < 6);
    const count = (image, from) => {
        let gold = 0;
        for (let x = from; x < from + 330; x += 1) {
            gold += isGold(image.pixel(x, 666)) ? 1 : 0;
        }
        return gold;
    };
    const seen = new Set();
    for (let index = 0; index < 24; index += 1) {
        const image = await shoot(page);
        const strip = readStrip(image);
        const parity = strip.tick % 2;
        expect(strip.valid).toBe(true);
        expect([count(image, 622) > 60, count(image, 968) > 60], `tick ${strip.tick}`).toEqual([parity === 0, parity === 1]);
        seen.add(parity);
        await page.waitForTimeout(37 + index * 3);
    }
    expect(seen.size).toBe(2);
    await expectClean(page);
});

const FAILURES = {
    'an error answer': (response) => response.writeHead(500, { 'Content-Type': 'application/json' }).end(JSON.stringify(stateOf('end', { tick: 1234569999 }))),
    'a closed connection': (response) => response.destroy(),
    'no answer': () => {},
    'a body that never ends': (response) => { response.writeHead(200, { 'Content-Type': 'application/json' }); response.write('{"v":1,'); },
    'text that is not JSON': (response) => response.writeHead(200).end('<!doctype html>'),
    'a redirect': (response) => response.writeHead(302, { Location: '/locales/en.json' }).end(),
    'an unknown scene': json(stateOf('match', { tick: 1234569999, scene: 'lobby' })),
    'an unknown alias': json(stateOf('match', { tick: 1234569999 }, { sides: { left: side('dragon', 12, 55, null), right: side('owl', 47, 66, null) } })),
    'an unsupported locale': json(stateOf('match', { tick: 1234569999, locale: 'fr' })),
    'a missing side': json(stateOf('match', { tick: 1234569999 }, { sides: { left: side('bear', 12, 55, null) } })),
    'a score as text': json(stateOf('match', { tick: 1234569999 }, { sides: { left: side('bear', 12, '55', null), right: side('owl', 47, 66, null) } })),
    'a chosen option that does not exist': json(stateOf('match', { tick: 1234569999 }, { sides: { left: side('bear', 12, 55, '7 + 5 = ?', ['11', '12', '13', '14'], true, 4), right: side('owl', 47, 66, null) } })),
    'words in a question': json(stateOf('match', { tick: 1234569999 }, { sides: { left: side('bear', 12, 55, 'Salom', ['1', '2', '3', '4']), right: side('owl', 47, 66, null) } })),
};

for (const [name, failure] of Object.entries(FAILURES)) {
    test(`the old picture and the old code stay after ${name}`, async ({ page }) => {
        const good = stateOf('match');
        await show(page, good);
        const before = await page.locator('#stage').innerText();
        const strip = readStrip(await shoot(page));
        expect(strip).toMatchObject({ valid: true, tick: good.tick, scene: 'match' });

        answer = failure;
        await page.waitForTimeout(1200);
        expect(readStrip(await shoot(page))).toEqual(strip);
        expect(await page.locator('#stage').innerText()).toBe(before);
        await expect(page.locator('html')).toHaveAttribute('lang', 'uz');
        expect(faults.filter((fault) => fault.startsWith('error:') || fault.startsWith('outside'))).toEqual([]);

        await show(page, stateOf('match', { tick: good.tick + 5000 }));
    });
}

test('an answer that arrives late never takes the picture back', async ({ page }) => {
    let tick = 3000000000;
    answer = (response) => {
        tick += 100;
        const body = json(stateOf('match', { tick }));
        setTimeout(() => body(response), tick % 300 === 0 ? 260 : 0);
    };
    await page.goto(`${origin}/`);
    await page.waitForFunction(() => window.paintedTick() > 3000000000);
    const ticks = await page.evaluate(() => new Promise((resolve) => {
        const seen = [];
        const end = performance.now() + 2500;
        const look = () => {
            seen.push(window.paintedTick());
            if (performance.now() > end) {
                resolve(seen);
            } else {
                requestAnimationFrame(look);
            }
        };
        look();
    }));
    expect(new Set(ticks).size).toBeGreaterThan(8);
    expect(ticks).toEqual([...ticks].sort((a, b) => a - b));
});

test('fields the contract does not name are never shown', async ({ page }) => {
    const state = stateOf('match', { note: 'secret-note' });
    state.match.sides.left.name = 'secret-name';
    state.match.sides.left.question.hint = 'secret-hint';
    await show(page, state);
    expect(await page.content()).not.toContain('secret');
});

test('the page is exactly the size of the picture and nothing covers the strip', async ({ page }) => {
    for (const scene of SCENES) {
        await show(page, stateOf(scene, { tick: 1234567890 + SCENES.indexOf(scene) }));
        const page1 = await page.evaluate(() => ({
            scroll: [document.documentElement.scrollWidth, document.documentElement.scrollHeight],
            inner: [document.documentElement.clientWidth, document.documentElement.clientHeight],
            covered: Array.from({ length: 120 }, (_, cell) => document.elementFromPoint(cell * 16 + 8, 1072)?.id).filter((id) => id !== 'frame-code').length,
            lowest: Math.max(...[...document.querySelectorAll('#stage *')].filter((node) => node.checkVisibility({ visibilityProperty: true })).map((node) => node.getBoundingClientRect().bottom)),
        }));
        expect(page1).toMatchObject({ scroll: [1920, 1080], inner: [1920, 1080], covered: 0 });
        expect(page1.lowest).toBeLessThanOrEqual(1040);
    }
});

function textFaults() {
    const found = [];
    const boxes = [];
    const walker = document.createTreeWalker(document.getElementById('stage'), NodeFilter.SHOW_TEXT);
    while (walker.nextNode()) {
        const node = walker.currentNode;
        const holder = node.parentElement;
        const text = node.textContent.trim();
        if (text === '' || !holder.checkVisibility({ visibilityProperty: true })) {
            continue;
        }
        const range = document.createRange();
        range.selectNodeContents(node);
        const box = range.getBoundingClientRect();
        const drawn = holder.getBoundingClientRect().width / (holder.offsetWidth || 1);
        const size = parseFloat(getComputedStyle(holder).fontSize) * Math.min(1, drawn + 0.01);
        const floor = holder.closest('.topic') ? 54 : 48;
        const middle = (box.top + box.bottom) / 2;
        const ink = { text, left: box.left, right: box.right, top: middle - size * 0.42, bottom: middle + size * 0.42 };
        if (size < floor) {
            found.push(`${text}: ${size}px is under ${floor}px`);
        }
        if (range.getClientRects().length !== 1) {
            found.push(`${text}: broken over lines`);
        }
        if (ink.left < 95 || ink.right > 1825 || ink.top < 53 || ink.bottom > 1027) {
            found.push(`${text}: outside the safe area`);
        }
        for (let frame = holder; frame.id !== 'stage'; frame = frame.parentElement) {
            const outer = frame.getBoundingClientRect();
            const style = getComputedStyle(frame);
            const isBox = style.overflowX !== 'visible' || style.backgroundColor !== 'rgba(0, 0, 0, 0)';
            if (isBox && (ink.left < outer.left - 0.5 || ink.right > outer.right + 0.5 || ink.top < outer.top || ink.bottom > outer.bottom)) {
                found.push(`${text}: outside its box ${frame.className || frame.tagName}`);
            }
        }
        const rope = document.querySelector('.field').getBoundingClientRect();
        if (document.getElementById('stage').dataset.scene === 'match' && ink.top < rope.bottom && ink.bottom > rope.top) {
            found.push(`${text}: over the rope`);
        }
        for (const other of boxes) {
            if (ink.left < other.right && other.left < ink.right && ink.top < other.bottom && other.top < ink.bottom) {
                found.push(`${text}: over ${other.text}`);
            }
        }
        boxes.push(ink);
    }
    for (const option of document.querySelectorAll('.options li:is([data-pick="right"], [data-pick="wrong"])')) {
        const mark = option.querySelector('.pick').getBoundingClientRect();
        const label = option.querySelector('span').getBoundingClientRect();
        const bottom = (label.top + label.bottom) / 2 + parseFloat(getComputedStyle(option).fontSize) * 0.36;
        if (option.checkVisibility({ visibilityProperty: true }) && label.right > mark.left && bottom > mark.top) {
            found.push(`${label.right}:${mark.left} the mark covers the option`);
        }
    }
    for (const badge of document.querySelectorAll('.verdict')) {
        const mark = badge.getBoundingClientRect();
        const question = badge.parentElement.querySelector('.question span').getBoundingClientRect();
        if (badge.checkVisibility({ visibilityProperty: true }) && question.right > mark.left) {
            found.push('the question runs under the verdict');
        }
    }
    return found;
}

for (const locale of LOCALES) {
    test(`every text fits in ${locale}`, async ({ page }) => {
        let tick = 1000000000;
        const check = async (label, scene, overrides, match) => {
            tick += 1;
            await show(page, stateOf(scene, { locale, tick, ...overrides }, match));
            await page.waitForFunction(() => document.getAnimations().every((animation) => !(animation.effect.getTiming().duration === 420)));
            expect(await page.evaluate(textFaults), `${locale} ${label}`).toEqual([]);
        };
        const digits = [
            [10, 99, '999 + 999 = ?', ['1998', '1988', '2008', '1898']],
            [100, 188, '999 x 9 = ?', ['8991', '8981', '9001', '8891']],
            [888, 888, '888 / 8 = ?', ['111', '121', '101', '110']],
            [0, 0, '888 ? 888', ['<', '=', '>']],
            [7, 7, '99999 + 9 = ?', ['100008', '888888', '100018', '99998']],
        ];
        for (const [left, right, text, options] of digits) {
            for (const verdict of [null, true, false]) {
                await check(`${text} ${left}:${right} ${verdict}`, 'match', {}, {
                    difficulty: 3,
                    limitSec: 600,
                    remainingMs: 600000,
                    operations: ['+', '-', '*', '/', 'compare'],
                    sides: { left: side('squirrel', 88, left, text, options, verdict), right: side('turtle', 88, right, text, options, verdict) },
                });
            }
            for (const picked of options.keys()) {
                await check(`${text} picked ${picked}`, 'match', {}, {
                    difficulty: 3,
                    sides: { left: side('squirrel', 88, left, text, options, true, picked), right: side('turtle', 88, right, text, options, false, picked) },
                });
            }
        }
        for (const operations of [['+'], ['*', '/'], ['+', '-', '*'], ['+', '-', '*', '/']]) {
            await check(operations.join(''), 'match', {}, { operations, difficulty: 2, sides: { left: side('camel', 88, 5, null), right: side('hawk', 88, 5, null) } });
        }
        const half = ANIMALS.length / 2;
        for (let index = 0; index < half; index += 1) {
            const sides = { left: side(ANIMALS[index], 88, 888, null), right: side(ANIMALS[index + half], 88, 888, null) };
            await check(ANIMALS[index], 'match', {}, { sides });
            await check(`${ANIMALS[index]} wins`, 'result', { nextInMs: 600000 }, { sides, winner: 'left' });
            await check(`${ANIMALS[index + half]} wins`, 'result', { nextInMs: 600000 }, { sides, winner: 'right' });
        }
        await check('draw', 'result', {}, { winner: 'draw' });
        await check('idle', 'idle');
        await check('break', 'break', { nextInMs: 600000 });
        await check('end', 'end');
        await expectClean(page);
    });
}

test('less motion keeps the content', async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await show(page, stateOf('match'));
    await show(page, stateOf('match', { tick: 1234567990 }, { rope: { position: 200, limit: 300 } }));
    expect(await page.evaluate(() => document.getAnimations().length)).toBe(0);
    await expect(page.locator('[data-text="left.name"]')).toHaveText('Tulki 12');
    await expect(page.locator('.tug-flag--right')).toBeVisible();
    await expect(page.locator('.tug-flag--left')).toBeHidden();
});

test('the winner cheers, the other team claps, and a draw has no cup', async ({ page }) => {
    const cheers = { left: [true, false], right: [false, true], draw: [false, false] };
    let tick = 1234567890;
    for (const [winner, [left, right]] of Object.entries(cheers)) {
        tick += 100;
        await show(page, stateOf('result', { tick }, { winner }));
        await expect(page.locator('[data-pose="left-cheer"]')).toBeVisible({ visible: left });
        await expect(page.locator('[data-pose="right-cheer"]')).toBeVisible({ visible: right });
        await expect(page.locator('[data-pose="left-clap"]')).toBeVisible({ visible: !left });
        await expect(page.locator('.cup')).toBeVisible({ visible: winner !== 'draw' });
        await expect(page.locator('[data-text="result.name"]')).toHaveText({ left: 'Tulki 12', right: 'Boyqush 47', draw: 'Durang' }[winner]);
    }
});

test('the chosen option is marked right or wrong, and the correct one is not given away', async ({ page }) => {
    const sides = {
        left: side('fox', 12, 7, '7 + 5 = ?', ['11', '12', '13', '14'], true, 1),
        right: side('owl', 47, 6, '9 - 4 = ?', ['5', '6', '4', '3'], false, 2),
    };
    await show(page, stateOf('match', {}, { sides }));
    const read = (name) => page.locator(`[data-options="${name}"] li`).evaluateAll((nodes) => nodes.map((node) => ({
        text: node.textContent.trim(),
        pick: node.dataset.pick,
        opacity: getComputedStyle(node).opacity,
        tick: getComputedStyle(node.querySelector('.pick-right')).display !== 'none',
        cross: getComputedStyle(node.querySelector('.pick-wrong')).display !== 'none',
    })));
    const other = (text) => ({ text, pick: 'none', opacity: '0.7', tick: false, cross: false });
    expect(await read('left')).toEqual([other('11'), { text: '12', pick: 'right', opacity: '1', tick: true, cross: false }, other('13'), other('14')]);
    expect(await read('right')).toEqual([other('5'), other('6'), { text: '4', pick: 'wrong', opacity: '1', tick: false, cross: true }, other('3')]);

    const image = await shoot(page);
    const ground = async (name, index) => {
        const box = await page.locator(`[data-options="${name}"] li`).nth(index).boundingBox();
        return image.pixel(Math.round(box.x + 14), Math.round(box.y + box.height / 2));
    };
    expect(await ground('left', 1)).toEqual([24, 138, 78]);
    expect(await ground('right', 2)).toEqual([255, 255, 255]);
    expect(await ground('right', 0)).toEqual(await ground('right', 3));

    await show(page, stateOf('match', { tick: 1234567990 }, { sides: { left: side('fox', 12, 7, '7 + 5 = ?', ['11', '12', '13', '14'], true), right: side('owl', 47, 6, '1 + 1 = ?', ['1', '2', '3', '4']) } }));
    expect((await read('left')).map(({ pick }) => pick)).toEqual(['none', 'none', 'none', 'none']);
    expect((await read('right')).map(({ pick, opacity }) => [pick, opacity])).toEqual(Array(4).fill(['none', '1']));
});

test('the bot mark, the topic, the verdict and the next game stay readable at 360 pixels', async ({ page }) => {
    const inkHeight = async (image, locator, dark) => {
        const box = await locator.boundingBox();
        const rows = [];
        for (let y = Math.ceil(box.y); y < box.y + box.height; y += 1) {
            for (let x = Math.ceil(box.x); x < box.x + box.width; x += 1) {
                const [red, green, blue] = image.pixel(x, y);
                if (dark ? red + green + blue < 300 : red + green + blue > 560) {
                    rows.push(y);
                    break;
                }
            }
        }
        return rows.length === 0 ? 0 : rows.at(-1) - rows[0] + 1;
    };
    let tick = 1234567890;
    for (const locale of LOCALES) {
        for (const verdict of [true, false]) {
            tick += 1;
            const sides = {
                left: side('squirrel', 88, 888, '999 + 999 = ?', ['1998', '1988', '2008', '1898'], verdict, 1),
                right: side('turtle', 88, 888, '864 / 4 = ?', ['216', '226', '206', '215']),
            };
            await show(page, stateOf('match', { locale, tick }, { sides, operations: ['+', '-', '*', '/', 'compare'], difficulty: 3 }));
            const image = await shoot(page);
            for (const name of ['left', 'right']) {
                expect(await inkHeight(image, page.locator(`.board [data-bot="${name}"] span`), true), `${locale} bot ${name}`).toBeGreaterThanOrEqual(34);
            }
            expect(await inkHeight(image, page.locator('.topic'), false), `${locale} topic`).toBeGreaterThanOrEqual(38);
            const word = page.locator(`[data-panel="left"] .verdict--${verdict ? 'right' : 'wrong'} span`);
            expect(await inkHeight(image, word, false), `${locale} verdict`).toBeGreaterThanOrEqual(34);
        }
        tick += 1;
        await show(page, stateOf('result', { locale, tick }));
        const image = await shoot(page);
        for (const name of ['left', 'right']) {
            expect(await inkHeight(image, page.locator(`.plate [data-bot="${name}"] span`), true), `${locale} result bot ${name}`).toBeGreaterThanOrEqual(34);
        }
        expect(await inkHeight(image, page.locator('[data-text="result.next"]'), false), `${locale} next game`).toBeGreaterThanOrEqual(43);
    }
});

test('the letters of a name keep clear of the bot mark under them', async ({ page }) => {
    const clearRows = async (name, mark) => {
        const text = await name.boundingBox();
        const label = await mark.boundingBox();
        const clip = { x: Math.floor(text.x), y: Math.floor(label.y) - 30, width: Math.floor(text.width), height: 30 };
        const image = decodePng(await page.screenshot({ clip }));
        const plate = image.pixel(clip.width - 1, 29);
        for (let row = 0; row < 30; row += 1) {
            for (let x = 0; x < clip.width; x += 1) {
                if (image.pixel(x, 29 - row).some((value, index) => Math.abs(value - plate[index]) > 24)) {
                    return row;
                }
            }
        }
        return 30;
    };
    let tick = 1234567890;
    for (const locale of LOCALES) {
        const { animals } = JSON.parse(fs.readFileSync(path.join(STAGE, 'locales', `${locale}.json`), 'utf8'));
        const deep = ANIMALS.filter((key) => /[gjpqyруфцщд]/u.test(animals[key]));
        expect(deep.length, locale).toBeGreaterThan(1);
        for (let index = 0; index < deep.length; index += 2) {
            const sides = { left: side(deep[index], 47, 6, null), right: side(deep[(index + 1) % deep.length], 47, 6, null) };
            tick += 1;
            await show(page, stateOf('match', { locale, tick }, { sides }));
            for (const name of ['left', 'right']) {
                const rows = await clearRows(page.locator(`[data-text="${name}.name"]`), page.locator(`.board [data-bot="${name}"]`));
                expect(rows, `${locale} ${animals[sides[name].alias.key]} match`).toBeGreaterThanOrEqual(4);
            }
            tick += 1;
            await show(page, stateOf('result', { locale, tick }, { sides }));
            for (const name of ['left', 'right']) {
                const rows = await clearRows(page.locator(`[data-text="result.${name}Name"]`), page.locator(`.plate [data-bot="${name}"]`));
                expect(rows, `${locale} ${animals[sides[name].alias.key]} result`).toBeGreaterThanOrEqual(4);
            }
        }
    }
});

test('the bot mark is shown only for a bot', async ({ page }) => {
    const sides = { left: { ...side('fox', 12, 7, null), bot: false }, right: side('owl', 47, 6, null) };
    await show(page, stateOf('match', {}, { sides }));
    await expect(page.locator('.board [data-bot="left"]')).toBeHidden();
    await expect(page.locator('.board [data-bot="right"]')).toBeVisible();
});
