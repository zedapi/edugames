import { readFileSync } from 'node:fs';
import { inflateSync } from 'node:zlib';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const ROOT = path.resolve(HERE, '../..');
const BUILD_DIR = path.join(ROOT, 'public/build');
const ALPINE_SCRIPT = path.join(ROOT, 'node_modules/alpinejs/dist/cdn.js');
const BOARDS = JSON.parse(readFileSync(path.join(HERE, 'fixtures/crossword-wide-boards.json'), 'utf8'));
const ORIGIN = 'https://crossword-board-reach.test';

const PLAYERS = {
    math: {
        factory: 'mathCrosswordMaterial',
        script: path.join(ROOT, 'resources/js/materials/math-crossword.js'),
        view: path.join(ROOT, 'resources/views/pages/materials/math-crossword.blade.php'),
    },
    letter: {
        factory: 'crosswordMaterial',
        script: path.join(ROOT, 'resources/js/materials/crossword.js'),
        view: path.join(ROOT, 'resources/views/pages/materials/crossword.blade.php'),
    },
};

const PDF_HELPERS_STUB = ['appendPdfFooters', 'createPdfDoc', 'drawPdfCenteredTitle', 'drawPdfSheetFrame', 'ensurePdfSupport', 'setPdfFont']
    .map((name) => `export const ${name} = () => {};`)
    .join('\n');

function manifestAsset(entry) {
    const manifest = JSON.parse(readFileSync(path.join(BUILD_DIR, 'manifest.json'), 'utf8'));
    const { file, css = [] } = manifest[entry];

    return `/build/${file.endsWith('.css') ? file : css[0]}`;
}

function stripBalancedJs(source) {
    let out = '';
    let index = 0;

    while (index < source.length) {
        const start = source.indexOf('@js(', index);

        if (start < 0) {
            out += source.slice(index);
            break;
        }

        out += source.slice(index, start) + "'x'";
        let depth = 0;
        let cursor = start + 3;

        for (; cursor < source.length; cursor += 1) {
            if (source[cursor] === '(') depth += 1;
            if (source[cursor] === ')') depth -= 1;
            if (depth === 0) break;
        }

        index = cursor + 1;
    }

    return out;
}

function workspaceMarkup(view) {
    const blade = readFileSync(view, 'utf8');
    const start = blade.indexOf('<div class="material-workspace"');
    const end = blade.indexOf("@if ($mode === 'view')", start);

    if (start < 0 || end < 0) {
        throw new Error(`workspace markup not found in ${path.basename(view)}`);
    }

    return stripBalancedJs(blade.slice(start, end))
        .replace(/\{\{[\s\S]*?\}\}/g, 'x')
        .replace(/<x-[\s\S]*?\/>/g, '');
}

function harnessHtml(kind, payload) {
    const player = PLAYERS[kind];
    const config = { mode: 'view', savedMaterial: { uuid: 'harness', payload }, labels: {}, routes: {} };

    return `<!doctype html>
<html lang="uz"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>crossword board reach harness</title>
<link rel="stylesheet" href="${manifestAsset('resources/css/app.css')}">
<link rel="stylesheet" href="${manifestAsset('resources/css/materials.css')}">
</head><body>
<div class="app-shell min-h-screen"><div class="app-shell-main"><div id="main-content" class="app-shell-content">
<section x-data="${player.factory}(window.__config)" class="material-page space-y-4">${workspaceMarkup(player.view)}</section>
</div></div></div>
<script>window.__config = ${JSON.stringify(config)};</script>
<script type="module" src="/js/player.js"></script>
<script defer src="/alpine.js"></script>
</body></html>`;
}

async function openBoard(page, kind, payload = BOARDS[kind]) {
    await page.context().route(`${ORIGIN}/**`, (route) => {
        const { pathname } = new URL(route.request().url());

        if (pathname === '/') return route.fulfill({ contentType: 'text/html', body: harnessHtml(kind, payload) });
        if (pathname === '/js/player.js') return route.fulfill({ contentType: 'text/javascript', path: PLAYERS[kind].script });
        if (pathname === '/js/utils') return route.fulfill({ contentType: 'text/javascript', path: path.join(ROOT, 'resources/js/materials/utils.js') });
        if (pathname === '/js/attempt') return route.fulfill({ contentType: 'text/javascript', path: path.join(ROOT, 'resources/js/materials/attempt.js') });
        if (pathname === '/js/pdf-helpers') return route.fulfill({ contentType: 'text/javascript', body: PDF_HELPERS_STUB });
        if (pathname === '/alpine.js') return route.fulfill({ contentType: 'text/javascript', path: ALPINE_SCRIPT });
        if (pathname.startsWith('/build/')) return route.fulfill({ path: path.join(BUILD_DIR, pathname.replace('/build/', '')) });

        return route.abort();
    });

    await page.goto(`${ORIGIN}/`);
    await expect(page.locator('input[data-cw-cell]').first()).toBeVisible();
    await page.evaluate(() => Promise.all(Array.from(document.fonts, (face) => face.load())));
    await page.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))));
}

async function unreachableCells(page, { touch, perRow = false }) {
    const geometry = await page.evaluate((sampleEveryRow) => {
        const inputs = Array.from(document.querySelectorAll('input[data-cw-cell]'));
        const missed = [];

        for (const input of inputs) {
            input.scrollIntoView({ block: 'nearest', inline: 'nearest' });
            const box = input.getBoundingClientRect();
            const x = box.left + box.width / 2;
            const y = box.top + box.height / 2;
            const hit = x >= 0 && y >= 0 && x < window.innerWidth && y < window.innerHeight ? document.elementFromPoint(x, y) : null;

            if (!(hit === input || input.contains(hit))) missed.push(input.dataset.cwCell);
        }

        const cells = inputs.map((input) => input.dataset.cwCell.split(':').map(Number));
        const pick = new Set();
        const byRow = new Map();
        cells.forEach(([row, col]) => { if (!byRow.has(row)) byRow.set(row, `${row}:${col}`); });
        if (sampleEveryRow) byRow.forEach((key) => pick.add(key));
        const rank = (score) => cells.reduce((best, cell) => (score(cell) > score(best) ? cell : best), cells[0]).join(':');
        pick.add(rank(([r, c]) => -r - c));
        pick.add(rank(([r, c]) => -r + c));
        pick.add(rank(([r, c]) => r - c));
        pick.add(rank(([r, c]) => r + c));
        pick.add(inputs[Math.floor(inputs.length / 2)].dataset.cwCell);

        return { total: inputs.length, missed, sample: Array.from(pick) };
    }, perRow);

    for (const key of geometry.sample) {
        const point = await page.evaluate((cellKey) => {
            const input = document.querySelector(`input[data-cw-cell="${cellKey}"]`);
            input.scrollIntoView({ block: 'nearest', inline: 'nearest' });
            const box = input.getBoundingClientRect();

            return { x: box.left + box.width / 2, y: box.top + box.height / 2 };
        }, key);

        await (touch ? page.touchscreen.tap(point.x, point.y) : page.mouse.click(point.x, point.y));
        const reached = await page.evaluate((cellKey) => document.activeElement?.dataset?.cwCell === cellKey, key);

        if (!reached && !geometry.missed.includes(key)) geometry.missed.push(key);
    }

    return geometry;
}

const pageOverflow = (page) => page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);

const activeCellOnScreen = (page) => page.evaluate(() => {
    const input = document.activeElement;

    if (!input?.dataset?.cwCell) return null;

    const box = input.getBoundingClientRect();
    const board = document.querySelector('.crossword-board').getBoundingClientRect();
    const stage = document.querySelector('.crossword-stage-board').getBoundingClientRect();
    const viewport = window.visualViewport || { width: window.innerWidth, height: window.innerHeight };
    const left = Math.max(board.left, stage.left, 0);
    const right = Math.min(board.right, stage.right, viewport.width);
    const bottom = Math.min(board.bottom, viewport.height);

    return box.left >= left - 1 && box.right <= right + 1 && box.top >= Math.max(board.top, 0) - 1 && box.bottom <= bottom + 1
        ? 'visible'
        : input.dataset.cwCell;
});

for (const width of [320, 360, 390]) {
    test.describe(`phone ${width}px`, () => {
        test.use({ viewport: { width, height: 800 }, deviceScaleFactor: 3, isMobile: true, hasTouch: true });

        for (const kind of ['math', 'letter']) {
            test(`every hidden cell of the widest generated ${kind} board can be tapped`, async ({ page }) => {
                await openBoard(page, kind);

                const result = await unreachableCells(page, { touch: true, perRow: width === 360 });

                expect(result.total).toBeGreaterThan(0);
                expect(result.missed).toEqual([]);
                expect(await pageOverflow(page)).toBeLessThanOrEqual(0);
            });
        }
    });
}

function withSixDigitGiven(payload) {
    const data = JSON.parse(JSON.stringify(payload.data));
    const [first] = data.grid.words;
    const word = '517260/30=17242';

    data.grid.words[0] = { ...first, word };
    data.clues.down = data.clues.down.map((clue) => (clue.number === first.number ? { ...clue, word } : clue));

    return { data };
}

const mathGlyphs = (page) => page.evaluate(() => Array.from(document.querySelectorAll('.math-crossword-cell-token, input.crossword-cell-input--math'), (glyph) => {
    const cell = glyph.closest('.crossword-cell').getBoundingClientRect();
    const range = document.createRange();
    range.selectNodeContents(glyph);

    return {
        text: glyph.tagName === 'INPUT' ? glyph.value || glyph.placeholder : glyph.textContent,
        cell: cell.width,
        font: parseFloat(getComputedStyle(glyph).fontSize),
        clipped: glyph.scrollWidth > glyph.clientWidth || (glyph.tagName !== 'INPUT' && range.getBoundingClientRect().width > cell.width - 2),
    };
}));

const SHORT_TOKEN_MATH = {
    data: {
        metadata: { topic: 'x' },
        grid: {
            width: 25,
            height: 1,
            cells: [['2', '+', '3', '=', '5', ...Array.from({ length: 15 }, () => null), '1', '+', '1', '=', '2']],
            words: [
                { word: '2+3=5', clue: '2 + 3 = __', operation: 'addition', x: 0, y: 0, direction: 'across', length: 5, number: 1 },
                { word: '1+1=2', clue: '1 + 1 = __', operation: 'addition', x: 20, y: 0, direction: 'across', length: 5, number: 2 },
            ],
            unplacedWords: [],
            hiddenCells: ['0:4', '0:24'],
        },
        clues: { across: [], down: [] },
    },
};

const GIVENS = [['single-digit', SHORT_TOKEN_MATH, '3'], ['four-digit', BOARDS.math, '3936'], ['six-digit', withSixDigitGiven(BOARDS.math), '517260']];

for (const width of [320, 360, 390, 768, 1024]) {
    test.describe(`${width}px math cells`, () => {
        test.use({ viewport: { width, height: 800 }, deviceScaleFactor: 2, isMobile: true, hasTouch: true });

        for (const [label, payload, given] of GIVENS) {
            test(`every cell is at least 24 px and shows a ${label} given in full at 11 px or more`, async ({ page }) => {
                await openBoard(page, 'math', payload);

                const glyphs = await mathGlyphs(page);

                expect(glyphs.map(({ text }) => text)).toContain(given);
                expect(glyphs.filter(({ cell }) => cell < 24)).toEqual([]);
                expect(glyphs.filter(({ font }) => font < 11)).toEqual([]);
                expect(glyphs.filter(({ clipped }) => clipped).map(({ text }) => text)).toEqual([]);
            });
        }
    });
}

test.describe('phone 360px with the on-screen keyboard open', () => {
    test.use({ viewport: { width: 360, height: 800 }, deviceScaleFactor: 3, isMobile: true, hasTouch: true });

    for (const kind of ['math', 'letter']) {
        test(`the active ${kind} cell stays on screen while moving through every word`, async ({ page }) => {
            await openBoard(page, kind);
            await page.locator('input[data-cw-cell]').first().tap();
            await page.setViewportSize({ width: 360, height: 420 });
            await page.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))));

            const offscreen = [];
            const words = BOARDS[kind].data.grid.words.length;

            for (let step = 0; step < words * 2; step += 1) {
                await page.keyboard.press('Tab');
                const state = await activeCellOnScreen(page);

                if (state !== 'visible') offscreen.push(state);
            }

            expect(offscreen).toEqual([]);
        });
    }
});

test.describe('tablet 768px', () => {
    test.use({ viewport: { width: 768, height: 1024 }, deviceScaleFactor: 2, isMobile: true, hasTouch: true });

    for (const kind of ['math', 'letter']) {
        test(`every hidden cell of the widest generated ${kind} board can be tapped`, async ({ page }) => {
            await openBoard(page, kind);

            const result = await unreachableCells(page, { touch: true });

            expect(result.total).toBeGreaterThan(0);
            expect(result.missed).toEqual([]);
            expect(await pageOverflow(page)).toBeLessThanOrEqual(0);
        });
    }
});

for (const [width, height] of [[480, 900], [1280, 800]]) {
    test.describe(`${width}px`, () => {
        test.use({ viewport: { width, height } });

        test('every cell of the widest generated letter board stays reachable inside its scroll area', async ({ page }) => {
            await openBoard(page, 'letter');

            const result = await unreachableCells(page, { touch: false });

            expect(result.missed).toEqual([]);
            expect(await pageOverflow(page)).toBeLessThanOrEqual(0);
        });
    });
}

test.describe('1920px math board', () => {
    test.use({ viewport: { width: 1920, height: 1080 } });

    test('the widest generated math board fits its box without a scrollbar when the stage is wider than it', async ({ page }) => {
        await openBoard(page, 'math');

        const overflow = await page.evaluate(() => {
            const board = document.querySelector('.crossword-board');

            return board.scrollWidth - board.clientWidth;
        });

        expect(overflow).toBeLessThanOrEqual(0);
    });
});

const LONG_TITLE = 'Hujayra tuzilishi va organoidlar vazifasi '.repeat(5).slice(0, 180);

function withTitle(payload, topic) {
    return { data: { ...payload.data, metadata: { ...payload.data.metadata, topic } } };
}

const longClue = (length) => 'Hujayra ichida oqsil sintezi uchun javob beradigan va endoplazmatik turda joylashgan organoid nomi qanday ataladi '.repeat(2).slice(0, length);

function withClues(payload, clue) {
    const { data } = payload;
    const long = (entry) => ({ ...entry, clue });

    return {
        data: {
            ...data,
            grid: { ...data.grid, words: data.grid.words.map(long) },
            clues: { across: data.clues.across.map(long), down: data.clues.down.map(long) },
        },
    };
}

const LONG_CLUE_LETTER = withClues(BOARDS.letter, longClue(120));

function contentStreams(pdf) {
    const raw = pdf.toString('latin1');
    const bodies = [];

    for (const match of raw.matchAll(/stream\r?\n/g)) {
        const start = match.index + match[0].length;

        try {
            bodies.push(inflateSync(pdf.subarray(start, raw.indexOf('endstream', start))).toString('latin1'));
        } catch {
            continue;
        }
    }

    return bodies;
}

function printScale(pdf) {
    const scales = [];

    for (const body of contentStreams(pdf)) {
        for (const [, a, b, c, d] of body.matchAll(/([-\d.]+) ([-\d.]+) ([-\d.]+) ([-\d.]+) [-\d.]+ [-\d.]+ cm/g)) {
            if (Number(a) > 0 && Number(a) === Number(d) && Number(b) === 0 && Number(c) === 0) scales.push(Number(a));
        }
    }

    return Math.max(...scales);
}

const textRuns = (pdf) => contentStreams(pdf).reduce((total, body) => total + (body.match(/\bT[Jj]\b/g) || []).length, 0);

const printedPages = async (page) => {
    const pdf = await page.pdf({ preferCSSPageSize: true });

    return (pdf.toString('latin1').match(/\/Type\s*\/Page(?![s\w])/g) || []).length;
};

const PRINT_CASES = [
    ['letter', 'the widest generated letter board with its 15 clues', BOARDS.letter],
    ['letter', 'the widest generated letter board under a 180-character title', withTitle(BOARDS.letter, LONG_TITLE)],
    ['math', 'the widest generated math board', BOARDS.math],
    ['math', 'the widest generated math board under a 180-character title', withTitle(BOARDS.math, LONG_TITLE)],
];

for (const [label, windowOptions] of [['phone', { viewport: { width: 360, height: 800 }, deviceScaleFactor: 3, isMobile: true, hasTouch: true }], ['desktop', { viewport: { width: 1280, height: 800 } }]]) {
    test.describe(`printed from a ${label} window`, () => {
        test.use(windowOptions);

        for (const [kind, title, payload] of PRINT_CASES) {
            test(`${title} prints on one A4 page with the clues`, async ({ page }) => {
                await openBoard(page, kind, payload);

                expect(await printedPages(page)).toBe(1);
            });
        }
    });
}

const MM = 96 / 25.4;

test.describe('printed grid size', () => {
    test.use({ viewport: { width: Math.round(190 * MM), height: Math.round(277 * MM) } });

    for (const [kind, title, payload] of [PRINT_CASES[0], PRINT_CASES[2]]) {
        test(`${title} fills the printable width when the clues leave room`, async ({ page }) => {
            await openBoard(page, kind, payload);
            await page.emulateMedia({ media: 'print' });

            const grid = await page.evaluate(() => document.querySelector('.crossword-grid').getBoundingClientRect().width);

            expect(grid).toBeGreaterThanOrEqual(180 * MM - 1);
        });
    }

    for (const [kind, title, payload] of [...PRINT_CASES, ['letter', 'the widest generated letter board whose 120-character clues run past the page', LONG_CLUE_LETTER]]) {
        test(`${title} prints cells no smaller than 4 mm inside the printable width`, async ({ page }) => {
            await openBoard(page, kind, payload);
            await page.emulateMedia({ media: 'print' });

            const size = await page.evaluate(() => ({
                grid: document.querySelector('.crossword-grid').getBoundingClientRect().width,
                cell: document.querySelector('.crossword-cell').getBoundingClientRect().width,
            }));

            expect(size.cell).toBeGreaterThanOrEqual(4 * MM - 0.5);
            expect(size.grid).toBeLessThanOrEqual(180 * MM + 1);
        });
    }
});

for (const length of [120, 180]) {
    test(`a letter sheet whose ${length}-character clues run past the page prints at the same scale as the fixture sheet`, async ({ page }) => {
        await openBoard(page, 'letter');
        const fixtureScale = printScale(await page.pdf({ preferCSSPageSize: true }));

        await page.context().unrouteAll();
        await openBoard(page, 'letter', withClues(BOARDS.letter, longClue(length)));
        const longClueScale = printScale(await page.pdf({ preferCSSPageSize: true }));

        expect(fixtureScale).toBeGreaterThan(0);
        expect(longClueScale).toBeCloseTo(fixtureScale, 3);
    });
}

test('a letter sheet whose 120-character clues run past the page starts its clues on page 1', async ({ page }) => {
    const firstPage = { preferCSSPageSize: true, pageRanges: '1' };

    await openBoard(page, 'letter', withClues(BOARDS.letter, ''));
    const withoutClues = textRuns(await page.pdf(firstPage));

    await page.context().unrouteAll();
    await openBoard(page, 'letter', LONG_CLUE_LETTER);
    const withLongClues = textRuns(await page.pdf(firstPage));

    expect(withoutClues).toBeGreaterThan(0);
    expect(withLongClues).toBeGreaterThan(withoutClues);
});

test.describe('printed six-digit given', () => {
    test.use({ viewport: { width: Math.round(190 * MM), height: Math.round(277 * MM) } });

    test('a printed math sheet shows every given in full at 7 pt or more and clear of the cell border, a six-digit one included', async ({ page, browserName }) => {
        await openBoard(page, 'math', withSixDigitGiven(BOARDS.math));
        await page.emulateMedia({ media: 'print' });

        const givens = await page.evaluate(() => Array.from(document.querySelectorAll('.math-crossword-cell-token'), (token) => {
            const range = document.createRange();
            range.selectNodeContents(token);

            return { text: token.textContent, width: range.getBoundingClientRect().width, cell: token.closest('.crossword-cell').getBoundingClientRect().width - 3.5, font: parseFloat(getComputedStyle(token).fontSize) };
        }));

        expect(givens.map(({ text }) => text)).toContain('517260');
        expect(givens.filter(({ font }) => font < 7 * 96 / 72 - 0.01)).toEqual([]);
        expect(givens.filter(({ width, cell }) => width > cell)).toEqual([]);
        if (browserName === 'chromium') {
            expect(await printedPages(page)).toBe(1);
        }
    });
});

test.describe('printed sheet', () => {
    for (const kind of ['math', 'letter']) {
        test(`the printed ${kind} sheet is the same from a phone and a desktop window`, async ({ browser }) => {
            const sheets = [];

            for (const options of [{ viewport: { width: 360, height: 800 }, deviceScaleFactor: 3, isMobile: true, hasTouch: true }, { viewport: { width: 1280, height: 800 } }]) {
                const context = await browser.newContext(options);
                const page = await context.newPage();
                await openBoard(page, kind);
                const pdf = await page.pdf({ preferCSSPageSize: true });
                sheets.push(pdf.toString('latin1').replace(/\/(CreationDate|ModDate) \(D:[^)]*\)/g, ''));
                await context.close();
            }

            expect(sheets[1] === sheets[0]).toBe(true);
        });
    }
});
