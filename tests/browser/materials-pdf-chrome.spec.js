import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const PDF_SCRIPT = path.resolve(HERE, '../../resources/js/materials/pdf.js');
const UTILS_SCRIPT = path.resolve(HERE, '../../resources/js/materials/utils.js');
const ASSET_BASE_SCRIPT = path.resolve(HERE, '../../resources/js/lib/asset-base.js');

const ORIGIN = 'https://materials-pdf-chrome-harness.test';
const HARNESS_HTML = [
    '<!doctype html><meta charset="utf-8"><title>materials pdf chrome harness</title>',
    '<script type="module">import * as api from "/pdf.js"; window.materialsPdf = api;<',
    '/script>',
].join('');

const PAGE_WIDTH = 210;
const PAGE_HEIGHT = 297;
const MARGIN = 16;

// The rainbow blocks this chrome replaced, so they cannot quietly come back.
const LEGACY_BAND_COLORS = [
    [0, 162, 232],
    [153, 217, 234],
    [255, 242, 0],
    [255, 127, 39],
    [237, 28, 36],
    [195, 33, 72],
];

async function setupHarness(page) {
    await page.context().route(`${ORIGIN}/**`, (route) => {
        const { pathname } = new URL(route.request().url());

        if (pathname === '/') {
            return route.fulfill({ contentType: 'text/html', body: HARNESS_HTML });
        }

        if (pathname === '/pdf.js') {
            return route.fulfill({ contentType: 'text/javascript', path: PDF_SCRIPT });
        }

        if (pathname === '/utils') {
            return route.fulfill({ contentType: 'text/javascript', path: UTILS_SCRIPT });
        }

        if (pathname === '/lib/asset-base') {
            return route.fulfill({ contentType: 'text/javascript', path: ASSET_BASE_SCRIPT });
        }

        if (pathname === '/pdf-lazy') {
            return route.fulfill({
                contentType: 'text/javascript',
                body: 'export const loadJsPdfModule = async () => ({});',
            });
        }

        return route.abort();
    });

    await page.goto(ORIGIN);
    await page.waitForFunction(() => Boolean(window.materialsPdf));
}

function record(page, call) {
    return page.evaluate(([metrics, action]) => {
        const state = { rects: [], texts: [], lines: [], page: 1 };
        let fill = null;
        let stroke = null;
        let color = null;
        let fontSize = 0;
        const doc = {
            internal: {
                getNumberOfPages: () => 2,
                pageSize: { getWidth: () => metrics.width, getHeight: () => metrics.height },
            },
            setPage: (page) => { state.page = page; },
            setFont: () => {},
            setFontSize: (size) => { fontSize = size; },
            setTextColor: (...values) => { color = values; },
            setFillColor: (...values) => { fill = values; },
            setDrawColor: (...values) => { stroke = values; },
            setLineWidth: () => {},
            rect: (x, y, w, h) => state.rects.push({ x, y, w, h, color: fill, page: state.page }),
            line: (x1, y1, x2, y2) => state.lines.push({
                x: Math.min(x1, x2),
                y: Math.min(y1, y2),
                w: Math.abs(x2 - x1),
                h: Math.abs(y2 - y1),
                color: stroke,
                page: state.page,
            }),
            text: (text, x, y, options) => state.texts.push({
                text: String(text),
                x,
                y,
                align: options?.align || 'left',
                fontSize,
                color,
                page: state.page,
            }),
            getTextWidth: (text) => String(text).length * 2,
            splitTextToSize: (text) => [String(text)],
        };

        if (action === 'frame') {
            window.materialsPdf.drawPdfSheetFrame(doc, metrics.width, metrics.height, { margin: metrics.margin });
        }

        if (action === 'footer') {
            window.materialsPdf.appendPdfFooters(doc, "EduGames.uz platformasida tayyorlangan o'quv materiali.", {
                margin: metrics.margin,
                showPageNumbers: true,
            });
        }

        return state;
    }, [{ width: PAGE_WIDTH, height: PAGE_HEIGHT, margin: MARGIN }, call]);
}

test('the sheet frame is a restrained rule, not blocks of colour around the page', async ({ page }) => {
    await setupHarness(page);

    const state = await record(page, 'frame');
    const marks = [...state.rects, ...state.lines];

    expect(marks.length, 'the frame paints something').toBeGreaterThan(0);
    expect(marks.length, 'the frame stays a small number of marks').toBeLessThanOrEqual(3);

    for (const mark of marks) {
        expect(mark.h, `no mark may be a band down the page (${JSON.stringify(mark)})`).toBeLessThanOrEqual(3);
        expect(mark.y, 'the frame belongs to the header band, not the page edge').toBeLessThanOrEqual(20);
        expect(mark.x, 'the frame respects the left margin').toBeGreaterThanOrEqual(MARGIN - 0.1);
        expect(mark.x + mark.w, 'the frame respects the right margin').toBeLessThanOrEqual(PAGE_WIDTH - MARGIN + 0.1);
    }

    const used = marks.map((mark) => (mark.color || []).join(','));

    for (const legacy of LEGACY_BAND_COLORS) {
        expect(used, `the retired ${legacy.join(',')} band must not come back`).not.toContain(legacy.join(','));
    }
});

test('the footer prints at a readable size above a separating rule', async ({ page }) => {
    await setupHarness(page);

    const state = await record(page, 'footer');
    const footers = state.texts.filter((call) => call.text.startsWith('EduGames.uz'));
    const numbers = state.texts.filter((call) => /^\d+\s*\/\s*\d+$/.test(call.text));
    const rules = [...state.rects, ...state.lines].filter((mark) => mark.y > PAGE_HEIGHT - 25);

    expect(footers.length, 'every page carries the footer').toBe(2);
    expect(numbers.map((call) => call.text), 'the page number says where the reader is').toEqual(['1 / 2', '2 / 2']);

    for (const call of [...footers, ...numbers]) {
        expect(call.fontSize, `footer type must be readable in print (${call.text})`).toBeGreaterThanOrEqual(9.5);
        expect(call.y, 'the footer stays on the bottom edge').toBeGreaterThanOrEqual(PAGE_HEIGHT - 20);
        expect(call.y, 'the footer stays inside the page').toBeLessThanOrEqual(PAGE_HEIGHT - 4);
    }

    expect(rules.length, 'a rule separates the footer from the sheet on every page').toBeGreaterThanOrEqual(2);
    expect(
        Math.min(...rules.map((mark) => mark.y)),
        'the rule sits above the footer text',
    ).toBeLessThan(Math.min(...footers.map((call) => call.y)));
});
