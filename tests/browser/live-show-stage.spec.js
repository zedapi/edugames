import { createRequire } from 'node:module';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';
import { isValidState, LOCALES, SCENES } from '../../realtime/live/stage/show/show-state.js';
import * as states from './support/live-show-states.mjs';

const require = createRequire(import.meta.url);
const jsQR = require('jsqr');
const { createStateServer } = require('../../realtime/live/state-server.cjs');
const { decodeCode, readStrip } = require('../../realtime/live/frame-code.cjs');

const STAGE = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../realtime/live/stage');
const { TEXTS, CHARACTERS } = states;
const words = Object.fromEntries(LOCALES.map((locale) => [locale, JSON.parse(fs.readFileSync(path.join(STAGE, `show/words/${locale}.json`), 'utf8'))]));

test.use({ viewport: { width: 1920, height: 1080 }, deviceScaleFactor: 1 });
test.describe.configure({ timeout: 120000 });

let server;
let origin;
let served;
let faults;
let requested;

test.beforeAll(async () => {
    server = createStateServer({ stageDir: STAGE, state: () => (typeof served === 'function' ? served() : served) });
    await new Promise((resolve) => { server.listen(0, '127.0.0.1', resolve); });
    origin = `http://127.0.0.1:${server.address().port}`;
});

test.afterAll(async () => {
    server.closeAllConnections();
    await new Promise((resolve) => { server.close(resolve); });
});

test.beforeEach(async ({ page }) => {
    faults = [];
    requested = [];
    page.on('console', (message) => faults.push(`console: ${message.text()}`));
    page.on('pageerror', (error) => faults.push(`error: ${error.message}`));
    page.on('request', (request) => {
        requested.push(new URL(request.url()).pathname);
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

test.afterEach(async ({ page }) => {
    expect(faults).toEqual([]);
    if (page.url() !== 'about:blank') {
        expect(await page.evaluate(() => window.violations)).toEqual([]);
    }
});

async function show(page, state) {
    served = state;
    if (page.url() === 'about:blank') {
        await page.goto(`${origin}/show/index.html`);
    }
    await page.waitForFunction((tick) => window.paintedTick() === tick, state.tick);
}

async function settle(page) {
    await page.evaluate(() => document.getAnimations()
        .filter((animation) => animation.effect.getTiming().iterations === 1)
        .forEach((animation) => animation.finish()));
}

async function pixels(page, options = {}) {
    const picture = (await page.screenshot(options)).toString('base64');
    const image = await page.context().newPage();
    const result = await image.evaluate(async ({ source, width, height }) => {
        const bitmap = await createImageBitmap(await (await fetch(`data:image/png;base64,${source}`)).blob());
        const canvas = new OffscreenCanvas(width || bitmap.width, height || bitmap.height);
        const context = canvas.getContext('2d');
        context.imageSmoothingQuality = 'medium';
        context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
        const { data } = context.getImageData(0, 0, canvas.width, canvas.height);
        let text = '';
        for (let at = 0; at < data.length; at += 32768) {
            text += String.fromCharCode(...data.subarray(at, at + 32768));
        }
        return { width: canvas.width, height: canvas.height, data: btoa(text) };
    }, { source: picture, ...options.scaled });
    await image.close();
    return { ...result, data: Buffer.from(result.data, 'base64') };
}

async function frameCode(page) {
    const image = await pixels(page);
    const luma = Buffer.alloc(1920 * 1080);
    for (let at = 0; at < luma.length; at += 1) {
        luma[at] = image.data[at * 4];
    }
    return decodeCode(readStrip(luma));
}

function textFaults() {
    const found = [];
    const boxes = [];
    const stage = document.getElementById('stage');
    const isSeen = (node) => node.checkVisibility({ visibilityProperty: true });
    const walker = document.createTreeWalker(stage, NodeFilter.SHOW_TEXT);
    while (walker.nextNode()) {
        const node = walker.currentNode;
        const holder = node.parentElement;
        const text = node.textContent.trim();
        if (text === '' || !isSeen(holder)) {
            continue;
        }
        const size = parseFloat(getComputedStyle(holder).fontSize);
        const range = document.createRange();
        range.selectNodeContents(node);
        const lines = [...range.getClientRects()].filter((box) => box.width > 0);
        const inks = lines.map((box) => {
            const middle = (box.top + box.bottom) / 2;
            const tail = /[gjpqyQруфцщДЦЩ,;]/.test(text) ? 0.5 : 0.36;
            return { text, left: box.left, right: box.right, top: middle - size * 0.36, bottom: middle + size * 0.36, tail: middle + size * tail };
        });
        if (size < 28) {
            found.push(`${text}: ${size}px is under 28px`);
        }
        const area = { left: 28, right: 1892, top: 30, bottom: 1044 };
        const clips = [area];
        for (let frame = holder; frame !== stage; frame = frame.parentElement) {
            const style = getComputedStyle(frame);
            if (style.overflowX !== 'visible' || style.backgroundColor !== 'rgba(0, 0, 0, 0)') {
                const box = frame.getBoundingClientRect();
                clips.push(box);
                if (style.overflowY !== 'visible' && inks.some((ink) => ink.tail > box.bottom + 1)) {
                    found.push(`${text}: its foot is cut`);
                }
            }
        }
        for (const ink of inks) {
            for (const clip of clips) {
                if (ink.left < clip.left - 1 || ink.right > clip.right + 1 || ink.top < clip.top - 1 || ink.bottom > clip.bottom + 1) {
                    found.push(`${text}: cut or outside its box`);
                }
            }
            for (const other of boxes) {
                if (other.node !== node && ink.left < other.right - 1 && other.left < ink.right - 1 && ink.top < other.bottom && other.top < ink.bottom) {
                    found.push(`${text}: over ${other.text}`);
                }
            }
        }
        boxes.push(...inks.map((ink) => ({ ...ink, node })));
    }
    for (const face of document.querySelectorAll('.answer .face, .answer-mark')) {
        const box = face.getBoundingClientRect();
        const covered = boxes.find((ink) => isSeen(face) && ink.left < box.right && box.left < ink.right && ink.top < box.bottom && box.top < ink.bottom && !ink.node.parentElement.matches('.answer-letter'));
        if (covered) {
            found.push(`${covered.text}: under a picture`);
        }
    }
    return found;
}

function markFaults(names) {
    const stage = document.getElementById('stage');
    const isSeen = (node) => node.checkVisibility({ visibilityProperty: true });
    const found = [];
    let seen = 0;
    const walker = document.createTreeWalker(stage, NodeFilter.SHOW_TEXT);
    while (walker.nextNode()) {
        const holder = walker.currentNode.parentElement;
        if (!isSeen(holder) || !names.includes(walker.currentNode.textContent.trim())) {
            continue;
        }
        seen += 1;
        const badge = holder.parentElement.querySelector('.bot');
        const name = holder.getBoundingClientRect();
        const box = badge?.getBoundingClientRect();
        if (!badge || !isSeen(badge) || badge.textContent !== 'BOT' || box.height < 28 || parseFloat(getComputedStyle(badge).fontSize) < 28) {
            found.push(`${holder.textContent}: no mark`);
        } else if (Math.max(box.left - name.right, name.left - box.right, box.top - name.bottom, name.top - box.bottom) > 24) {
            found.push(`${holder.textContent}: mark too far`);
        }
    }
    return { seen, found };
}

function everyScene(locale) {
    const o = { locale };
    const long = TEXTS[locale];
    const list = [];
    const add = (label, state) => list.push([label, state]);
    add('opening', states.opening(6000, o));
    CHARACTERS.forEach((key, index) => add(`opening ${key}`, states.opening(12000 + index * 6000 + 3000, o)));
    add('opening pair', states.opening(75000, o));
    add('opening without matches', states.opening(80000, { ...o, table: states.TABLES.empty }));
    CHARACTERS.forEach((key, index) => {
        const keys = [key, CHARACTERS[(index + 3) % 8]];
        add(`pair ${key}`, states.pair(...keys, { ...o, match: states.matchOf({ stage: ['a', 'b', 'q', 's', 'f'][index % 5], number: 15, round: 0 }) }));
        for (const step of ['reading', 'half']) {
            add(`question ${step} ${key}`, states.question(long, step, o, [88, 60], keys));
        }
        add(`answer both ${key}`, states.answer(long, 'both', o, [86, 60], keys));
        add(`answer one ${key}`, states.answer(long, index % 2 ? 'left' : 'right', o, [8, 9], keys));
        add(`result ${key}`, states.result(index % 2 ? 'left' : 'right', index % 2 ? [88, 60] : [60, 88], { stage: ['a', 'q', 's', 'f'][index % 4] }, o, keys));
    });
    for (const text of [TEXTS.calculation, TEXTS.word, TEXTS.three]) {
        for (const outcome of ['both', 'left', 'right', 'none', 'same']) {
            add(`answer ${outcome} ${text.text}`, states.answer(text, outcome, o));
        }
        add(`question ${text.text}`, states.question(text, 'thinking', o));
    }
    add('extra question', states.question(TEXTS.calculation, 'answered', { ...o, match: states.matchOf({ stage: 'q', number: 13, round: 16, extra: true }) }, [18, 18]));
    add('draw', states.result('draw', [18, 18], {}, o));
    add('level final', states.result('left', [18, 18], { stage: 'f', number: 15 }, o, ['watcher', 'steady']));
    Object.keys(states.TABLES).filter((name) => name !== 'empty').forEach((name) => add(`table ${name}`, states.table(name, o)));
    add('table without a next match', states.table('final', { ...o, table: { ...states.TABLES.final, next: null } }));
    CHARACTERS.forEach((key, index) => add(`closing ${key}`, states.closing({
        ...o,
        closing: { ...states.closing().closing, champion: key, finalist: CHARACTERS[(index + 1) % 8], half: index % 2 ? [CHARACTERS[(index + 2) % 8], CHARACTERS[(index + 3) % 8]] : [] },
    })));
    add('farewell', states.farewell({ ...o, ending: true }));
    return list;
}

for (const locale of LOCALES) {
    test(`nothing is cut, covered or too small and every name has its mark in ${locale}`, async ({ page }) => {
        const names = Object.values(words[locale].characters).map((character) => character.name);
        const found = {};
        for (const [label, state] of everyScene(locale)) {
            expect(isValidState(state), `${label} is a valid state`).toBe(true);
            await show(page, state);
            await settle(page);
            const marks = await page.evaluate(markFaults, names);
            const wrong = [...await page.evaluate(textFaults), ...marks.found];
            if (wrong.length > 0) {
                found[label] = wrong;
            }
            if (label !== 'opening' && label !== 'opening without matches') {
                expect(marks.seen, `${locale} ${label}`).toBeGreaterThan(0);
            }
        }
        expect(found).toEqual({});
        await expect(page.locator('html')).toHaveAttribute('lang', locale);
    });
}

test('the strip carries scene 1, and 4 while the broadcast is ending', async ({ page }) => {
    const list = [
        states.opening(3000, { revision: 65539, generation: 65535 }), states.pair(), states.question(TEXTS.word, 'half'), states.answer(TEXTS.word, 'both'),
        states.result('left', [9, 7]), states.table('groups'), states.closing(), states.farewell({ ending: true, revision: 12 }),
    ];
    for (const state of list) {
        await show(page, state);
        expect(await frameCode(page), state.scene).toMatchObject({
            generation: state.generation,
            tick: state.tick,
            revision: state.revision % 65536,
            scene: state.ending ? 4 : 1,
        });
    }
});

test('the page has the size of the picture and nothing lies on the strip', async ({ page }) => {
    for (const state of [states.opening(1000), states.pair(), states.answer(TEXTS.word, 'both'), states.result('left', [9, 7]), states.table('eight'), states.closing()]) {
        await show(page, state);
        expect(await page.evaluate(() => ({
            scroll: [document.documentElement.scrollWidth, document.documentElement.scrollHeight],
            covered: Array.from({ length: 120 }, (_, cell) => document.elementFromPoint(cell * 16 + 8, 1072)?.id).filter((id) => id !== 'frame-code').length,
        }))).toEqual({ scroll: [1920, 1080], covered: 0 });
    }
});

const change = (state, edit) => {
    const copy = structuredClone(state);
    edit(copy);
    return copy;
};

const REFUSED = {
    'another version': change(states.pair(), (state) => { state.v = 1; }),
    'an unknown scene': change(states.pair(), (state) => { state.scene = 'match'; }),
    'an unknown language': change(states.pair(), (state) => { state.locale = 'fr'; }),
    'an unknown character': change(states.pair(), (state) => { state.left.key = 'dragon'; }),
    'a character against itself': change(states.pair(), (state) => { state.left.key = state.right.key; }),
    'a missing side': change(states.question(TEXTS.word, 'half'), (state) => { state.right = null; }),
    'a score as text': change(states.pair(), (state) => { state.left.score = '3'; }),
    'the right answer while the question is open': change(states.question(TEXTS.word, 'half'), (state) => { state.question.correct = 2; }),
    'a choice while the question is open': change(states.question(TEXTS.word, 'half'), (state) => { state.right.pick = 2; }),
    'points while the question is open': change(states.question(TEXTS.word, 'half'), (state) => { state.right.gained = 2; }),
    'a verdict while the question is open': change(states.question(TEXTS.word, 'half'), (state) => { state.right.right = true; }),
    'an answer without the right one': change(states.answer(TEXTS.word, 'both'), (state) => { state.question.correct = null; }),
    'a wrong choice called right': change(states.answer(TEXTS.word, 'left'), (state) => { Object.assign(state.right, { right: true, gained: 2 }); }),
    'a right choice called wrong': change(states.answer(TEXTS.word, 'left'), (state) => { Object.assign(state.left, { right: false, gained: 0 }); }),
    'points for a wrong choice': change(states.answer(TEXTS.word, 'left'), (state) => { state.right.gained = 2; }),
    'a question of 81 characters': change(states.question(TEXTS.word, 'half'), (state) => { state.question.text = 'a'.repeat(81); }),
    'an answer of 25 characters': change(states.question(TEXTS.word, 'half'), (state) => { state.question.options[1] = 'a'.repeat(25); }),
    'two options': change(states.question(TEXTS.word, 'half'), (state) => { state.question.options.length = 2; }),
    'no reading time': change(states.question(TEXTS.word, 'reading'), (state) => { delete state.question.readingMs; }),
    'a reading time as text': change(states.question(TEXTS.word, 'reading'), (state) => { state.question.readingMs = '4000'; }),
    'a reading time in fractions': change(states.question(TEXTS.word, 'reading'), (state) => { state.question.readingMs = 4000.5; }),
    'a reading time longer than the question': change(states.question(TEXTS.word, 'reading'), (state) => { state.question.readingMs = state.length + 1; }),
    'a question still being read after its time': change(states.question(TEXTS.word, 'reading'), (state) => { state.moment = state.question.readingMs; }),
    'a question read before its time is over': change(states.question(TEXTS.word, 'half'), (state) => { state.moment = state.question.readingMs - 1; }),
    'an answer that is still being read': change(states.answer(TEXTS.word, 'both'), (state) => { state.question.reading = true; }),
    'an answer without a reading time': change(states.answer(TEXTS.word, 'both'), (state) => { state.question.readingMs = null; }),
    'a result without a winner': change(states.result('left', [9, 7]), (state) => { state.winner = null; }),
    'a table without rows': change(states.table('groups'), (state) => { state.table.groups[0].rows = []; }),
    'a character in both groups': change(states.table('groups'), (state) => { state.table.groups[1].rows[0].key = 'sage'; }),
    'two finals': change(states.table('final'), (state) => { state.table.games.push(state.table.games[2]); }),
    'a month of seven': change(states.closing(), (state) => { state.closing.month.pop(); }),
    'a champion who is also second': change(states.closing(), (state) => { state.closing.finalist = state.closing.champion; }),
    'an ending outside the closing': change(states.pair(), (state) => { state.ending = true; }),
    'a moment below zero': change(states.pair(), (state) => { state.moment = -1; }),
};

test('a wrong state is refused and the last good picture stays', async ({ page }) => {
    const good = states.question(TEXTS.word, 'reading', { tick: 3000000000 });
    await show(page, good);
    await settle(page);
    const before = await page.locator('#stage').innerText();
    for (const [name, wrong] of Object.entries(REFUSED)) {
        expect(isValidState(wrong), name).toBe(false);
        let answers = 0;
        served = () => {
            answers += 1;
            return { ...wrong, tick: good.tick + 500 };
        };
        await expect.poll(() => answers).toBeGreaterThan(2);
        expect(await page.evaluate(() => window.paintedTick()), name).toBe(good.tick);
        expect(await page.locator('#stage').innerText(), name).toBe(before);
    }
});

test('the right answer is not in the page before it is shown', async ({ page }) => {
    const source = TEXTS.word;
    const marks = () => page.evaluate(() => ({
        shown: [...document.querySelectorAll('.answer')].filter((node) => !node.hidden).map((node) => [node.dataset.result, node.dataset.faces, [...node.querySelectorAll('.face')].map((face) => face.hidden)]),
        gains: [...document.querySelectorAll('.desk-gain, .answer-mark')].filter((node) => node.checkVisibility({ visibilityProperty: true })).length,
        styles: new Set([...document.querySelectorAll('.answer')].map((node) => getComputedStyle(node).backgroundColor)).size,
    }));
    const open = { shown: source.options.map(() => ['open', '0', [true, true]]), gains: 0, styles: 1 };
    await show(page, states.answer(TEXTS.calculation, 'both'));
    for (const step of ['reading', 'thinking', 'half', 'answered']) {
        await show(page, states.question(source, step));
        expect(await marks(), step).toEqual(open);
    }
    await show(page, states.answer(source, 'left'));
    const shown = await marks();
    expect(shown.shown.map(([result]) => result)).toEqual(['other', 'other', 'right', 'wrong']);
    expect(shown.shown.map(([, faces]) => faces)).toEqual(['0', '0', '1', '1']);
    expect(shown.gains).toBe(3);
});

test('fields the contract does not name are never shown', async ({ page }) => {
    const state = states.question(TEXTS.word, 'half', { note: 'secret-note' });
    state.left.name = 'secret-name';
    state.question.answer = 'secret-answer';
    await show(page, state);
    expect(await page.content()).not.toContain('secret');
});

test('the desks tell who reads, who thinks and who has answered', async ({ page }) => {
    const status = (side) => page.locator(`[data-text="${side}.status"]`);
    const { isReading, thinking, answered } = words.uz;
    for (const [step, left, right] of [['reading', isReading, isReading], ['thinking', thinking, thinking], ['half', thinking, answered], ['answered', answered, answered]]) {
        await show(page, states.question(TEXTS.word, step));
        await expect(status('left')).toHaveText(left);
        await expect(status('right')).toHaveText(right);
    }
    expect(await page.evaluate(() => document.getAnimations().filter((animation) => animation.effect.getTiming().iterations === Infinity).length)).toBe(0);
});

test('the points of an answer are explained at each desk', async ({ page }) => {
    const desk = (side) => page.locator(`[data-desk="${side}"]`);
    await show(page, states.answer(TEXTS.word, 'both'));
    await expect(desk('left').locator('.desk-gain:visible')).toHaveText([/To'g'ri\+2/]);
    await expect(desk('right').locator('.desk-gain:visible')).toHaveText([/To'g'ri\+2/, /Tezroq\+1/]);
    await expect(page.locator('[data-text="note"]')).toHaveText("Ikkalasi ham topdi. Shoshqaloq tezroq edi: +1 ball");
    await show(page, states.answer(TEXTS.word, 'left'));
    await expect(desk('right').locator('.desk-gain:visible')).toHaveText([/Xato0/]);
});

test('the rope stands where the score says', async ({ page }) => {
    const place = () => page.evaluate(() => new DOMMatrix(getComputedStyle(document.querySelector('[data-part="run"]')).transform).e);
    for (const [scores, wanted] of [[[5, 5], 0], [[14, 0], -560], [[3, 10], 280], [[0, 30], 560]]) {
        await show(page, states.pair());
        await show(page, states.question(TEXTS.word, 'reading', {}, scores));
        await expect.poll(place).toBeCloseTo(wanted, 0);
    }
});

test('a page opened in the middle of a scene looks right at once', async ({ page, browser }) => {
    const share = (target, name) => target.evaluate((node) => new DOMMatrix(getComputedStyle(document.querySelector(`[data-fill="${node}"]`)).transform).a, name);
    const cases = [
        ['reading', states.question(TEXTS.word, 'reading', { moment: 1800 }), 1 - 1800 / states.READING_MS],
        ['pair', states.pair('sage', 'hasty', { moment: 6000 }), 0.25],
        ['table', states.table('final', { moment: 30000, length: 40000 }), 0.25],
    ];
    for (const [name, state, wanted] of cases) {
        served = state;
        const context = await browser.newContext({ viewport: { width: 1920, height: 1080 } });
        const fresh = await context.newPage();
        await fresh.goto(`${origin}/show/index.html`);
        await fresh.waitForFunction((scene) => document.getElementById('stage').dataset.scene === scene, state.scene);
        const first = await share({ evaluate: (task, value) => fresh.evaluate(task, value) }, name);
        expect(first, name).toBeCloseTo(wanted, 2);
        expect(await fresh.evaluate(() => document.getAnimations().filter((animation) => animation.effect.getTiming().iterations === 1).length), name).toBe(0);
        await context.close();
    }
    for (const [moment, phase] of [[0, 'intro'], [40000, 'meet'], [61000, 'first']]) {
        await show(page, states.opening(moment));
        await expect(page.locator('#stage')).toHaveAttribute('data-phase', phase);
    }
});

test('the opening presents all eight and always says that robots play', async ({ page }) => {
    const seen = [];
    for (let moment = 0; moment < 90000; moment += 3000) {
        await show(page, states.opening(moment));
        await expect(page.locator('[data-text="opening.robots"]')).toBeVisible();
        await expect(page.locator('[data-text="opening.robots"]')).toHaveText(words.uz.robots);
        if (await page.locator('.meet').isVisible()) {
            seen.push(await page.locator('.meet .who-name').innerText());
        }
    }
    expect([...new Set(seen)]).toEqual(Object.values(words.uz.characters).map(({ name }) => name));
    await expect(page.locator('[data-text="opening.clock"]')).toHaveText('0:03');
    await show(page, states.opening(20000, { length: 40000 }));
    await expect(page.locator('.meet')).toBeVisible();
});

test('changing the picture asks the server for nothing but the state', async ({ page }) => {
    await show(page, states.opening(0));
    requested = [];
    for (const [, state] of everyScene('uz').concat(everyScene('ru')).filter((_, index) => index % 5 === 0)) {
        await show(page, state);
    }
    expect([...new Set(requested)]).toEqual(['/state']);
});

for (const locale of LOCALES) {
    test(`the code can be read from a picture of 1280x720 in ${locale}`, async ({ page }) => {
        for (const state of [states.pair('sage', 'hasty', { locale }), states.table('groups', { locale }), states.table('eight', { locale }), states.closing({ locale }), states.farewell({ locale })]) {
            await show(page, state);
            await settle(page);
            const code = page.locator('.invite-code:visible');
            const box = await code.boundingBox();
            expect(Math.min(box.width, box.height)).toBeGreaterThanOrEqual(260);
            await expect(page.locator('.invite-site:visible')).toHaveText('edugames.uz');
            await expect(page.locator('.invite-ask:visible')).toHaveText(words[locale].invite);
            const image = await pixels(page, { scaled: { width: 1280, height: 720 } });
            const read = jsQR(new Uint8ClampedArray(image.data), image.width, image.height);
            expect(read?.data, `${locale} ${state.scene}`).toBe(`https://edugames.uz/${locale}/games/online?utm_source=youtube&utm_medium=live&utm_campaign=bot-show`);
        }
    });
}

test('less motion keeps the content', async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await show(page, states.question(TEXTS.word, 'half'));
    await show(page, states.answer(TEXTS.word, 'both'));
    await show(page, states.result('left', [9, 7]));
    expect(await page.evaluate(() => document.getAnimations().length)).toBe(0);
    await expect(page.locator('[data-who="winner"] .who-name')).toHaveText('Donishmand');
});

test('the words of all languages have the same keys and hold only what a teacher may read', () => {
    const paths = (value, prefix = '') => (typeof value === 'object' ? Object.entries(value).flatMap(([key, inner]) => paths(inner, `${prefix}.${key}`)) : [prefix]);
    for (const locale of LOCALES) {
        expect(paths(words[locale]).sort()).toEqual(paths(words.uz).sort());
        expect(Object.keys(words[locale].characters)).toEqual(CHARACTERS);
        expect([...words[locale].letters]).toHaveLength(4);
        expect(words[locale].bot).toBe('BOT');
    }
    expect(SCENES).toHaveLength(7);
    expect(fs.readFileSync(path.join(STAGE, 'show/words/uz.json'), 'utf8')).not.toMatch(/[ʻʼ‘’`]/);
});
