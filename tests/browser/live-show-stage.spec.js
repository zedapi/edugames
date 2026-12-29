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
const MARKS = { uz: 'BOT', en: 'BOT', ru: 'БОТ', de: 'BOT', es: 'BOT' };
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

function markFaults({ names, mark }) {
    const stage = document.getElementById('stage');
    const isSeen = (node) => node.checkVisibility({ visibilityProperty: true });
    const anyName = new RegExp(`(?<!\\p{L})(${names.join('|')})(?!\\p{L})`, 'u');
    const found = [];
    let seen = 0;
    const walker = document.createTreeWalker(stage, NodeFilter.SHOW_TEXT);
    while (walker.nextNode()) {
        const holder = walker.currentNode.parentElement;
        const text = walker.currentNode.textContent.trim();
        if (!isSeen(holder) || !anyName.test(text)) {
            continue;
        }
        seen += 1;
        const badge = holder.nextElementSibling;
        if (!names.includes(text) || !badge?.matches('.bot') || !isSeen(badge) || badge.textContent !== mark) {
            found.push(`${text}: no mark`);
            continue;
        }
        const name = holder.getBoundingClientRect();
        const box = badge.getBoundingClientRect();
        if (box.height < 28 || parseFloat(getComputedStyle(badge).fontSize) < 28) {
            found.push(`${text}: mark too small`);
        } else if (Math.max(box.left - name.right, name.left - box.right, box.top - name.bottom, name.top - box.bottom) > 24) {
            found.push(`${text}: mark too far`);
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
    add('last question', states.question(TEXTS.word, 'half', { ...o, match: states.matchOf({ stage: 'q', number: 13, round: 15 }) }, [18, 17], ['watcher', 'steady']));
    CHARACTERS.forEach((key, index) => add(`early end ${key}`, states.result(index % 2 ? 'left' : 'right', index % 2 ? [23, 7] : [7, 23], { stage: ['a', 'q', 's', 'f'][index % 4], round: 11 }, o, [key, CHARACTERS[(index + 3) % 8]])));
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
            const marks = await page.evaluate(markFaults, { names, mark: MARKS[locale] });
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
    'a reading time in place of a yes or no': change(states.question(TEXTS.word, 'reading'), (state) => { state.question.reading = 4000; }),
    'a robot that answers while the question is read': change(states.question(TEXTS.word, 'half'), (state) => { state.question.reading = true; state.left.thinking = false; }),
    'a robot that thinks while the question is read': change(states.question(TEXTS.word, 'thinking'), (state) => { state.question.reading = true; }),
    'an answer that is still being read': change(states.answer(TEXTS.word, 'both'), (state) => { state.question.reading = true; }),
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
        shown: [...document.querySelectorAll('.answer')].filter((node) => !node.hidden).map((node) => [node.dataset.result, [...node.querySelectorAll('.face')].map((face) => face.hidden)]),
        gains: [...document.querySelectorAll('.desk-gain, .answer-mark')].filter((node) => node.checkVisibility({ visibilityProperty: true })).length,
        styles: new Set([...document.querySelectorAll('.answer')].map((node) => getComputedStyle(node).backgroundColor)).size,
    }));
    const open = { shown: source.options.map(() => ['open', [true, true]]), gains: 0, styles: 1 };
    await show(page, states.answer(TEXTS.calculation, 'both'));
    for (const step of ['reading', 'thinking', 'half', 'answered']) {
        await show(page, states.question(source, step));
        expect(await marks(), step).toEqual(open);
    }
    await show(page, states.answer(source, 'left'));
    const shown = await marks();
    expect(shown.shown.map(([result]) => result)).toEqual(['other', 'other', 'right', 'wrong']);
    expect(shown.shown.map(([, hidden]) => hidden)).toEqual([[true, true], [true, true], [false, true], [true, false]]);
    expect(shown.gains).toBe(3);
});

function readPage() {
    const isSeen = (node) => node.checkVisibility({ visibilityProperty: true });
    const all = (selector, area = document) => [...area.querySelectorAll(selector)].filter(isSeen);
    const box = (node) => node.getBoundingClientRect();
    const byPlace = (nodes) => nodes.sort((one, two) => box(one).left - box(two).left);
    const file = (address) => address.match(/([a-z]+)(-head)?\.webp/)?.[1] ?? null;
    const face = (node) => file(getComputedStyle(node).backgroundImage);
    const text = (selector, area) => all(selector, area).map((node) => node.textContent).join('|');
    const colors = { 'rgb(20, 131, 74)': 'green', 'rgb(255, 241, 196)': 'cream', 'rgb(43, 89, 240)': 'left', 'rgb(217, 54, 29)': 'right' };
    const color = (node) => colors[getComputedStyle(node).backgroundColor] ?? 'plain';
    const robots = byPlace(all('[data-robot] img'));
    const widest = Math.max(...robots.map((image) => box(image).width));
    const line = (node) => ({ face: face(node.querySelector('.face')), name: text('.who-name', node), color: color(node) });
    return {
        robots: robots.map((image) => file(image.src)),
        large: robots.filter((image) => box(image).width === widest).map((image) => file(image.src)),
        plates: byPlace(all('.plate')).map((node) => text('.who-name', node)),
        hero: text('.meet .who-name'),
        desks: byPlace(all('.desk')).map((node) => ({ name: text('.who-name', node), score: text('.desk-score', node), gains: all('.desk-gain', node).map((gain) => gain.textContent) })),
        question: text('[data-text="question"]'),
        note: text('[data-text="note"]'),
        answers: all('.answer').map((node) => ({ text: text('.answer-text', node), color: color(node), tick: all('.answer-mark', node).length, faces: byPlace(all('.face', node)).map(face) })),
        chips: byPlace(all('.chip')).map((node) => [node.textContent, color(node)]),
        winner: text('.who--winner .who-name'),
        groups: all('.group').map((group) => ({ name: text('.group-name', group), rows: all('.group-row', group).map((node) => ({ ...line(node), place: text('.group-place', node), values: byPlace(all('.group-value', node)).map((value) => value.textContent) })) })),
        tree: all('.tree-column').map((column) => ({ name: text('.tree-name', column), games: all('.game', column).map((game) => ({ now: getComputedStyle(game).boxShadow !== 'none', rows: all('.game-row', game).map((node) => ({ ...line(node), score: text('.game-score', node) })) })) })),
        next: all('.next-row').map(line),
        champion: text('[data-who="champion"] .who-name'),
        places: byPlace(all('.place')).map((node) => ({ ...line(node), label: text('.place-label', node) })),
        month: all('.month-row').map((node) => ({ ...line(node), place: text('.month-place', node), points: text('.month-points', node) })),
    };
}

function wantedPage(state) {
    const own = words[state.locale];
    const { scene, left, right, question, winner, table, closing } = state;
    const name = (key) => own.characters[key].name;
    const line = (key, color = 'plain') => ({ face: key, name: name(key), color });
    const page = { robots: [], large: [], plates: [], hero: '', desks: [], question: '', note: '', answers: [], chips: [], winner: '', groups: [], tree: [], next: [], champion: '', places: [], month: [] };
    const sides = left ? [left, right] : [];
    page.robots = sides.map(({ key }) => key);
    page.large = page.robots;
    if (scene === 'pair' || scene === 'result') {
        page.plates = sides.map(({ key }) => name(key));
    }
    if (scene === 'result') {
        page.chips = [[String(left.score), 'left'], [String(right.score), 'right']];
        if (winner !== 'draw') {
            page.winner = name(state[winner].key);
            page.large = [state[winner].key];
        }
    }
    if (question) {
        const isShown = scene === 'answer';
        const gains = (side) => (side.right ? [`${own.right}+2`, ...(side.gained === 3 ? [`${own.faster}+1`] : [])] : [`${own.wrong}0`]);
        page.desks = sides.map((side) => ({ name: name(side.key), score: String(side.score), gains: isShown ? gains(side) : [] }));
        page.question = question.text;
        page.answers = question.options.map((text, index) => {
            const isRight = isShown && question.correct === index;
            return { text, color: isRight ? 'green' : 'plain', tick: Number(isRight), faces: isShown ? sides.filter((side) => side.pick === index).map(({ key }) => key) : [] };
        });
        const about = (sentence, side) => sentence.replace(':name', name(side.key) + own.bot);
        const waiting = sides.filter((side) => !side.answered);
        const best = sides.filter((side) => side.right);
        const faster = best.find((side) => side.gained === 3);
        page.note = !isShown
            ? [() => '', () => about(own.stillThinks, waiting[0]), () => own.reading][waiting.length]()
            : [() => own.noneRight, () => about(own.oneRight, best[0]), () => (faster ? about(own.bothRightFaster, faster) : own.bothRight)][best.length]();
    }
    if (scene === 'table') {
        page.groups = table.groups.map((group) => ({
            name: own.stages[group.name],
            rows: group.rows.map((row, index) => ({ ...line(row.key, row.through ? 'cream' : 'plain'), place: String(index + 1), values: [`${row.difference > 0 ? '+' : row.difference < 0 ? '−' : ''}${Math.abs(row.difference)}`, String(row.points)] })),
        }));
        const stages = table.games.some((game) => game.stage === 'q') ? { q: 4, s: 2, f: 1 } : { s: 2, f: 1 };
        page.tree = table.games.length === 0 ? [] : Object.entries(stages).map(([stage, count]) => {
            const games = table.games.filter((game) => game.stage === stage);
            return {
                name: own.stages[stage],
                games: Array.from({ length: count }, (_, index) => {
                    const game = games[index];
                    return {
                        now: Boolean(game) && game.scores === null && game.left === table.next.left && game.right === table.next.right,
                        rows: ['left', 'right'].map((side, place) => (game
                            ? { ...line(game[side], game.winner === side ? 'cream' : 'plain'), score: game.scores ? String(game.scores[place]) : '' }
                            : { face: null, name: '', color: 'plain', score: '' })),
                    };
                }),
            };
        });
        page.next = [line(table.next.left, 'left'), line(table.next.right, 'right')];
    }
    if (closing) {
        page.robots = closing.champion ? [closing.champion] : [];
        page.large = page.robots;
        page.champion = closing.champion ? name(closing.champion) : '';
        page.places = [...(closing.finalist ? [[closing.finalist, own.second]] : []), ...closing.half.map((key) => [key, own.third])].map(([key, label]) => ({ ...line(key), label }));
        page.month = closing.month.map(({ key, points }) => ({ ...line(key, key === closing.champion ? 'cream' : 'plain'), place: String(1 + closing.month.filter((other) => other.points > points).length), points: String(points) }));
    }
    return page;
}

function tellingScenes(shift, locale) {
    const o = { locale };
    const turned = (value) => JSON.parse(JSON.stringify(value), (_, own) => (CHARACTERS.includes(own) ? CHARACTERS[(CHARACTERS.indexOf(own) + shift) % 8] : own));
    const keys = turned(['sage', 'hasty']);
    const list = [states.pair(...keys, o)];
    const calculation = { ...TEXTS.calculation, correct: shift % 4 };
    for (const step of ['reading', 'half']) {
        list.push(states.question(calculation, step, o, [12 + shift, 3], keys));
    }
    for (const outcome of ['both', 'left', 'right', 'none', 'same']) {
        list.push(states.answer(calculation, outcome, o, [4, 11 + shift], keys), states.answer(TEXTS.three, outcome, o, [21, 8], keys));
    }
    const left = states.answer(calculation, 'both', o, [10, 7], keys);
    Object.assign(left.left, { gained: 3, score: 13, faster: true });
    Object.assign(left.right, { gained: 2, score: 9, faster: false });
    const even = { ...structuredClone(left), tick: left.tick + 50 };
    Object.assign(even.left, { gained: 2, score: 12, faster: false });
    list.push(left, even);
    list.push(states.result('left', [20 + shift, 9], {}, o, keys), states.result('right', [9, 20 + shift], {}, o, keys), states.result('draw', [18, 18], {}, o, keys));
    for (const winner of ['left', 'right']) {
        list.push(states.result(winner, [21, 21], { stage: 's', number: 13, round: 20, extra: true }, o, keys));
    }
    for (const name of ['start', 'groups', 'halves', 'final', 'eight', 'eightStart', 'four', 'level']) {
        list.push(states.table(name, { ...o, table: turned(states.TABLES[name]) }));
    }
    const odd = turned(states.TABLES.final);
    odd.groups.forEach(({ rows }) => rows.forEach((row, index) => { row.through = index % 2 === 1; }));
    Object.assign(odd.games[0], { scores: [18, 18], winner: 'right' });
    Object.assign(odd.games[1], { scores: [18, 18], winner: 'left' });
    list.push(states.table('final', { ...o, table: odd }));
    const { closing } = turned(states.closing());
    const others = CHARACTERS.filter((key) => key !== closing.champion);
    list.push(states.closing({ ...o, closing }), states.closing({ ...o, closing: { ...closing, champion: others[shift % 7], finalist: closing.champion, half: [] } }), states.farewell({ ...o, closing: { ...closing, champion: null, finalist: null, half: [] } }));
    return list;
}

for (const locale of LOCALES) {
    test(`the page shows the names, choices, scores and tables of its state in ${locale}`, async ({ page }) => {
        for (const shift of [...CHARACTERS.keys()].filter((index) => index % LOCALES.length === LOCALES.indexOf(locale))) {
            for (const [index, state] of tellingScenes(shift, locale).entries()) {
                expect(isValidState(state)).toBe(true);
                await show(page, state);
                await page.evaluate(() => document.getAnimations().forEach((animation) => animation.effect.getTiming().iterations === 1 && animation.finish()));
                expect(await page.evaluate(readPage), `${shift} ${index} ${state.scene}`).toEqual(wantedPage(state));
            }
        }
    });
}

test('the first pair and each robot of the opening are those of the state', async ({ page }) => {
    for (const [index, key] of CHARACTERS.entries()) {
        await show(page, states.opening(12000 + index * 6000 + 3000));
        await settle(page);
        expect(await page.evaluate(readPage)).toMatchObject({ robots: [key], hero: words.uz.characters[key].name });
        const next = { left: key, right: CHARACTERS[(index + 3) % 8], stage: 'a' };
        await show(page, states.opening(75000, { table: { ...states.TABLES.start, next } }));
        await settle(page);
        expect(await page.evaluate(readPage)).toMatchObject({ robots: [next.left, next.right], plates: [next.left, next.right].map((own) => words.uz.characters[own].name) });
    }
});

test('a state that comes late never takes the picture back', async ({ page }) => {
    await page.addInitScript(() => {
        const ask = window.requestAnimationFrame.bind(window);
        const kept = [];
        window.holdFrames = false;
        window.requestAnimationFrame = (task) => (window.holdFrames ? kept.push(task) : ask(task));
        window.releaseFrames = () => {
            window.holdFrames = false;
            kept.splice(0).forEach((task) => ask(task));
        };
    });
    const at = (tick, overrides = {}) => states.pair('sage', 'hasty', { tick, ...overrides });
    const asked = async (state) => {
        let answers = 0;
        served = () => {
            answers += 1;
            return state;
        };
        await expect.poll(() => answers).toBeGreaterThan(3);
    };
    const painted = () => page.evaluate(() => window.paintedTick());

    await show(page, at(2000000000));
    await asked(at(1999999500));
    expect(await painted()).toBe(2000000000);

    await page.evaluate(() => { window.holdFrames = true; });
    await asked(at(2000001000));
    await asked(at(2000000500));
    await page.evaluate(() => window.releaseFrames());
    await expect.poll(painted).toBeGreaterThan(2000000000);
    expect(await painted()).toBe(2000001000);

    let held = null;
    await page.route('**/state', async (route) => {
        if (held === null) {
            held = route;
            return;
        }
        await route.fulfill({ json: at(5000, { generation: 8 }) });
    });
    await expect.poll(painted).toBe(5000);
    await held.fulfill({ json: at(2000009000) });
    await new Promise((resolve) => { setTimeout(resolve, 60); });
    expect(await painted()).toBe(5000);
    await page.unrouteAll({ behavior: 'ignoreErrors' });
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

test('the green tick stands only at a right answer', async ({ page }) => {
    const ticks = () => page.evaluate(() => [...document.querySelectorAll('#stage use[href="#right"]')].filter((node) => node.parentElement.checkVisibility({ visibilityProperty: true })).map((node) => node.closest('[data-desk], .answer').dataset.desk || 'answer'));
    for (const step of ['reading', 'thinking', 'half', 'answered']) {
        await show(page, states.question(TEXTS.word, step));
        expect(await ticks(), step).toEqual([]);
    }
    await expect(page.locator('.desk-said:visible')).toHaveCount(2);
    for (const [outcome, wanted] of [['none', ['answer']], ['left', ['left', 'answer']], ['both', ['left', 'right', 'answer']]]) {
        await show(page, states.answer(TEXTS.word, outcome));
        expect(await ticks(), outcome).toEqual(wanted);
        await expect(page.locator('.desk-said:visible')).toHaveCount(0);
    }
});

test('the time to think runs over the whole question in a bar that can be seen', async ({ page }) => {
    const luminance = (color) => {
        const [red, green, blue] = color.match(/\d+/g).map((part) => Number(part) / 255).map((part) => (part <= 0.03928 ? part / 12.92 : ((part + 0.055) / 1.055) ** 2.4));
        return 0.2126 * red + 0.7152 * green + 0.0722 * blue;
    };
    const bar = () => page.evaluate(() => {
        const fill = document.querySelector('[data-fill="question"]');
        const colors = [fill, fill.parentElement].map((node) => getComputedStyle(node).backgroundColor);
        return { share: new DOMMatrix(fill.style.transform).a, height: fill.parentElement.getBoundingClientRect().height, colors };
    });
    for (const [step, moment, wanted] of [['reading', 900, 0.9], ['thinking', 4500, 0.5], ['half', 8100, 0.1]]) {
        await show(page, states.question(TEXTS.word, step, { moment }));
        const { share, height, colors } = await bar();
        expect(share, step).toBeCloseTo(wanted, 3);
        expect(height).toBeGreaterThanOrEqual(28);
        const [dark, light] = colors.map(luminance).sort((one, two) => one - two);
        expect((light + 0.05) / (dark + 0.05)).toBeGreaterThan(4.5);
    }
});

test('the viewer is invited to think until the first robot has answered', async ({ page }) => {
    const note = page.locator('[data-text="note"]');
    for (const [step, wanted] of [['reading', words.uz.reading], ['thinking', words.uz.reading], ['half', "DonishmandBOT hali o'ylayapti"], ['answered', '']]) {
        await show(page, states.question(TEXTS.word, step));
        await expect(note).toHaveText(wanted);
    }
});

test('an answer keeps its size and place when the faces come', async ({ page }) => {
    const looks = () => page.locator('.answer:visible').evaluateAll((nodes) => nodes.map((node) => {
        const { top, height } = node.getBoundingClientRect();
        return [getComputedStyle(node.querySelector('.answer-text')).fontSize, Math.round(top), Math.round(height)].join(' ');
    }));
    const animals = { text: 'Was passt nicht?', options: ['der Vogel', 'der Fisch', 'das Pferd', 'das Schaf'], correct: 1 };
    const times = { text: 'Wie spät ist es?', options: ['Viertel nach drei', 'zwölf Uhr', 'halb drei', 'drei Uhr'], correct: 0 };
    for (const text of [animals, times, ...Object.values(TEXTS)]) {
        await show(page, states.question(text, 'thinking'));
        await settle(page);
        const before = await looks();
        expect(new Set(before.map((look) => look.split(' ')[2])).size, text.options.join()).toBe(1);
        for (const outcome of ['both', 'left', 'right', 'none', 'same']) {
            await show(page, states.answer(text, outcome));
            await expect(page.locator('.answer .face:visible')).toHaveCount(2);
            expect(await looks(), `${text.options.join()} ${outcome}`).toEqual(before);
        }
        if (text === animals) {
            expect(new Set(before.map((look) => look.split(' ')[0])).size).toBe(1);
        }
    }
});

test('no letter of an answer of three lines is cut', async ({ page }) => {
    const sources = [
        { text: 'По каким сосудам кровь течёт от сердца к органам?', options: ['По венам', 'По артериям', 'По нервам', 'По лимфатическим сосудам'], correct: 1 },
        { text: 'Какую информацию нужно держать в тайне?', options: ['Сегодняшнюю погоду', 'Свой домашний адрес', 'Свой любимый цвет', 'Название любимого фильма'], correct: 1 },
        { text: 'Какую энергию солнечные панели превращают в электричество?', options: ['Энергию солнечного света', 'Энергию ветра', 'Энергию падающей воды', 'Энергию топлива'], correct: 0 },
    ];
    for (const source of sources) {
        for (const state of [states.question(source, 'half', { locale: 'ru' }), states.answer(source, 'both', { locale: 'ru' })]) {
            await show(page, state);
            await settle(page);
            expect(await page.evaluate(textFaults), `${state.scene} ${source.text}`).toEqual([]);
            const spill = await page.locator('.answer:visible .answer-box').evaluateAll((boxes) => boxes.map((box) => box.firstChild.getBoundingClientRect().height - box.clientHeight));
            expect(Math.max(...spill), `${state.scene} ${source.text}`).toBeLessThanOrEqual(0);
        }
    }
});

test('the green tick keeps clear of the faces on other answers', async ({ page }) => {
    const distances = () => page.evaluate(() => {
        const ticks = [...document.querySelectorAll('.answer-mark')].filter((node) => node.checkVisibility({ visibilityProperty: true }));
        const faces = [...document.querySelectorAll('.answer .face')].filter((node) => node.checkVisibility({ visibilityProperty: true }));
        const gap = (one, two) => Math.hypot(Math.max(0, two.left - one.right, one.left - two.right), Math.max(0, two.top - one.bottom, one.top - two.bottom));
        return {
            ticks: ticks.map((tick) => tick.closest('.answer').querySelector('.answer-text').textContent),
            faces: faces.length,
            gaps: ticks.flatMap((tick) => faces.filter((face) => face.closest('.answer') !== tick.closest('.answer')).map((face) => gap(tick.getBoundingClientRect(), face.getBoundingClientRect()))),
        };
    });
    for (const { text, options } of [TEXTS.calculation, TEXTS.three]) {
        for (let correct = 0; correct < options.length; correct += 1) {
            for (let pick = 0; pick < options.length ** 2; pick += 1) {
                const picks = [pick % options.length, Math.floor(pick / options.length)];
                const state = states.answer({ text, options, correct }, 'none');
                ['left', 'right'].forEach((name, index) => {
                    const right = picks[index] === correct;
                    const gained = right ? 2 + Number(index === 1 && picks[0] === correct) : 0;
                    state[name] = { ...state[name], pick: picks[index], right, gained, score: 9 + gained };
                });
                expect(isValidState(state)).toBe(true);
                await show(page, state);
                const { ticks, faces, gaps } = await distances();
                const label = `right ${correct}, chosen ${picks}`;
                expect(ticks, label).toEqual([options[correct]]);
                expect(faces, label).toBe(2);
                expect(gaps, label).toHaveLength(picks.filter((own) => own !== correct).length);
                expect(Math.min(Infinity, ...gaps), label).toBeGreaterThanOrEqual(16);
            }
        }
    }
});

test('a face lies on the answer its robot chose and on no other', async ({ page }) => {
    const touched = () => page.evaluate(() => {
        const seen = (node) => node.getBoundingClientRect();
        const tiles = [...document.querySelectorAll('.answer')].filter((node) => !node.hidden);
        return [...document.querySelectorAll('.answer .face')].filter((node) => !node.hidden).flatMap((face) => tiles
            .filter((tile) => !tile.contains(face) && seen(face).left < seen(tile).right && seen(tile).left < seen(face).right && seen(face).top < seen(tile).bottom && seen(tile).top < seen(face).bottom)
            .map((tile) => tile.textContent));
    });
    for (const text of [TEXTS.calculation, TEXTS.word, TEXTS.three]) {
        for (const outcome of ['both', 'left', 'right', 'none', 'same']) {
            await show(page, states.answer(text, outcome));
            expect(await touched(), `${text.text} ${outcome}`).toEqual([]);
        }
    }
});

test('all names of a table have one size', async ({ page }) => {
    const sizes = (area) => page.locator(`${area} .who-name`).evaluateAll((nodes) => [...new Set(nodes.map((node) => getComputedStyle(node).fontSize))]);
    for (const locale of LOCALES) {
        for (const name of ['groups', 'final', 'eight', 'four']) {
            await show(page, states.table(name, { locale }));
            for (const area of ['.groups', '.tree']) {
                if (await page.locator(area).count()) {
                    expect(await sizes(area), `${locale} ${name} ${area}`).toHaveLength(1);
                }
            }
        }
        await show(page, states.table('groups', { locale }));
        expect(await sizes('.groups'), locale).toEqual(['42px']);
        await show(page, states.closing({ locale }));
        expect(await sizes('.month'), locale).toHaveLength(1);
    }
});

test('a match tells why it ended and when its last question comes', async ({ page }) => {
    const reason = page.locator('[data-text="result.reason"]');
    const { earlyNote, tieNote, lastQuestion, extraQuestion } = words.uz;
    for (const [scores, match, wanted] of [
        [[21, 7], { round: 11 }, earlyNote.replace(':points', 14)],
        [[7, 23], { round: 9 }, earlyNote.replace(':points', 16)],
        [[24, 10], { round: 15 }, ''],
        [[24, 17], { round: 15 }, ''],
        [[18, 18], { round: 20, stage: 'f', extra: true }, tieNote],
    ]) {
        await show(page, states.result(scores[0] >= scores[1] ? 'left' : 'right', scores, match));
        await expect(reason).toHaveText(wanted);
        const room = await page.locator('.card--result').evaluate((card) => {
            const box = card.getBoundingClientRect();
            const seen = [...card.children].map((node) => node.getBoundingClientRect()).filter((inner) => inner.height > 0);
            return Math.min(Math.min(...seen.map((inner) => inner.top)) - box.top, box.bottom - Math.max(...seen.map((inner) => inner.bottom)));
        });
        expect(room, scores.join(':')).toBeGreaterThanOrEqual(20);
    }
    for (const [match, wanted] of [[{ round: 14 }, 'Savol 14/15'], [{ round: 15 }, lastQuestion], [{ round: 9, rounds: 9 }, lastQuestion], [{ round: 16, extra: true }, extraQuestion]]) {
        for (const state of [states.question(TEXTS.word, 'reading', { match: states.matchOf(match) }), states.answer(TEXTS.word, 'both', { match: states.matchOf(match) })]) {
            await show(page, state);
            await expect(page.locator('[data-text="bar.title"]')).toHaveText(wanted);
        }
    }
});

test('a finished group tells how equal places were decided', async ({ page }) => {
    const notes = page.locator('.group-note');
    for (const [name, wanted] of [['level', [words.uz.levelNote, '']], ['levelFirst', [words.uz.levelNote, '']], ['start', []], ['groups', []], ['halves', []], ['final', []]]) {
        await show(page, states.table(name));
        await expect(notes, name).toHaveText(wanted);
    }
    const open = structuredClone(states.TABLES.level);
    open.groups[0].rows.forEach((row) => { row.played = 2; });
    await show(page, states.table('level', { table: open }));
    await expect(notes).toHaveText([]);
});

test('the closing sets off the row of the champion, whoever leads the month', async ({ page }) => {
    const marked = () => page.locator('.month-row').evaluateAll((rows) => rows.filter((row) => getComputedStyle(row).backgroundColor !== 'rgba(0, 0, 0, 0)').map((row) => row.querySelector('.who-name').textContent));
    for (const [champion, finalist] of [['swift', 'sage'], ['stubborn', 'swift'], ['lucky', 'sage']]) {
        await show(page, states.closing({ closing: { ...states.closing().closing, champion, finalist, half: [] } }));
        expect(await marked()).toEqual([words.uz.characters[champion].name]);
    }
    await show(page, states.farewell());
    expect(await marked()).toEqual([]);
});

test('the points of an answer are explained at each desk', async ({ page }) => {
    const desk = (side) => page.locator(`[data-desk="${side}"]`);
    await show(page, states.answer(TEXTS.word, 'both'));
    await expect(desk('left').locator('.desk-gain:visible')).toHaveText([/To'g'ri\+2/]);
    await expect(desk('right').locator('.desk-gain:visible')).toHaveText([/To'g'ri\+2/, /Tezroq\+1/]);
    await expect(page.locator('[data-text="note"]')).toHaveText("Ikkalasi ham topdi. ShoshqaloqBOT tezroq edi (+1 ball)");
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
        ['question', states.question(TEXTS.word, 'thinking', { moment: 6300 }), 0.3],
        ['pair', states.pair('sage', 'hasty', { moment: 6000 }), 0.25],
        ['table', states.table('final', { moment: 15000, length: 20000 }), 0.25],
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
    await expect(page.locator('.rule:visible')).toHaveText([/\+2$/, /\+1$/]);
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
        expect(words[locale].bot).toBe(MARKS[locale]);
    }
    expect(SCENES).toHaveLength(7);
    expect(fs.readFileSync(path.join(STAGE, 'show/words/uz.json'), 'utf8')).not.toMatch(/[ʻʼ‘’`]/);
});
