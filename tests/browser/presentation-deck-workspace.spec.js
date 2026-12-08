import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const VIEWER = path.resolve(HERE, '../../public/presentation-edu/deck-viewer');

const ORIGIN = 'https://presentation-deck-harness.test';

const TEMPLATES = [
    { id: 'chalkboard', label: 'Bo\'r doska', preview: '/preview.svg' },
    { id: 'notebook', label: 'Daftar', preview: '/preview.svg' },
];

// The longest content the validators accept: 220-character titles, 240-character
// list items, the widest table and a full quiz. A print fit measured on a short
// fixture says nothing about the sheet a real deck prints.
const LONG = (length) => 'Fotosintez jarayoni '.repeat(40).slice(0, length).trim();

function slide(index) {
    const layouts = [
        () => ({ layout: 'goals', title: LONG(220), kicker: LONG(120), items: Array.from({ length: 6 }, () => LONG(220)) }),
        () => ({ layout: 'bullets', title: LONG(220), lead: LONG(320), items: Array.from({ length: 6 }, () => LONG(240)) }),
        () => ({
            layout: 'table',
            title: LONG(220),
            lead: LONG(320),
            columns: ['Nom', 'Qiymat', 'Izoh'],
            rows: Array.from({ length: 8 }, () => [LONG(180), LONG(180), LONG(180)]),
            note: LONG(260),
        }),
        () => ({
            layout: 'quiz',
            title: LONG(220),
            questions: Array.from({ length: 5 }, (ignored, q) => ({
                question: LONG(280),
                options: Array.from({ length: 4 }, (unused, o) => `${q}${o} ${LONG(120)}`),
                answer: `${q}0 ${LONG(120)}`,
                explanation: LONG(320),
            })),
        }),
        () => ({ layout: 'steps', title: LONG(220), steps: Array.from({ length: 6 }, () => LONG(250)), task: LONG(300), result: LONG(300) }),
        () => ({ layout: 'summary', title: LONG(220), points: Array.from({ length: 6 }, () => LONG(240)) }),
    ];

    return { ...layouts[index % layouts.length](), id: `s${index + 2}` };
}

function envelope(lang = 'ru') {
    const slides = [
        { layout: 'title', id: 's1', kicker: LONG(120), title: LONG(220), subtitle: LONG(320), note: LONG(500) },
        ...Array.from({ length: 13 }, (ignored, index) => slide(index)),
        { layout: 'closing', id: 's15', title: 'Спасибо за внимание!', subtitle: LONG(320), homework: [LONG(240), LONG(240), LONG(240)] },
    ];

    return {
        title: 'Фотосинтез',
        lang,
        slide_count: slides.length,
        deck: { meta: { id: 'd1', title: 'Фотосинтез', lang, theme: 'chalkboard' }, slides },
    };
}

function harnessHtml(payload) {
    return `<!doctype html>
<html lang="uz">
<head>
<meta charset="utf-8">
<title>deck harness</title>
<link rel="stylesheet" href="/deck.css">
<link rel="stylesheet" href="/themes.css">
</head>
<body>
<div id="app" class="app" data-locale="uz">
  <header class="topbar"><div><div class="ttl" id="title"></div><div class="sub" id="sub"></div></div><div class="sp"></div>
    <button class="btn" id="mode" type="button" hidden><span class="lbl" data-i18n="edit"></span></button></header>
  <div class="workspace">
    <aside class="filmstrip" id="filmstrip" hidden></aside>
    <main class="viewport" id="viewport"><div class="stage th-chalkboard" id="stage"></div></main>
    <label class="edit-row" id="edit-row"><span class="edit-label" data-i18n="editField"></span><textarea id="edit-sheet" hidden></textarea></label>
  </div>
  <div class="err app-alert" id="err" role="alert" hidden></div>
  <footer class="bar">
    <div class="progress" id="progress"></div>
    <button class="btn" id="prev" type="button"><span class="lbl" data-i18n="previous"></span></button>
    <button class="btn primary" id="next" type="button"><span class="lbl" data-i18n="next"></span></button>
    <div class="count" id="count"></div><div class="sp"></div>
    <select id="theme" aria-label="theme"></select>
    <button class="btn" id="print" type="button"><span class="lbl" data-i18n="print"></span></button>
    <button class="btn" id="fs" type="button">F</button>
  </footer>
</div>
<script type="application/json" id="deck-templates">${JSON.stringify(TEMPLATES)}</script>
<script type="application/json" id="deck-payload">${JSON.stringify(payload)}</script>
<script src="/deck.js"></script>
</body></html>`;
}

async function openDeck(page, payload = envelope()) {
    await page.context().route(`${ORIGIN}/**`, (route) => {
        const { pathname } = new URL(route.request().url());

        if (pathname === '/') return route.fulfill({ contentType: 'text/html', body: harnessHtml(payload) });
        if (pathname === '/deck.js') return route.fulfill({ contentType: 'text/javascript', path: path.join(VIEWER, 'deck.js') });
        if (pathname === '/deck.css') return route.fulfill({ contentType: 'text/css', path: path.join(VIEWER, 'deck.css') });
        if (pathname === '/themes.css') return route.fulfill({ contentType: 'text/css', path: path.join(VIEWER, 'themes.css') });
        if (pathname.endsWith('.woff2')) return route.fulfill({ status: 404, body: '' });

        return route.fulfill({ status: 404, body: '' });
    });

    await page.goto(ORIGIN);
    await page.waitForFunction(() => document.querySelectorAll('.slide').length > 0);
}

test('the bottom control row stays on screen in fullscreen while the top bar hides', async ({ page }) => {
    await openDeck(page);

    const bar = page.locator('.bar');
    const topbar = page.locator('.topbar');

    await expect(bar).toBeVisible();

    const before = await page.locator('#viewport').boundingBox();

    await page.evaluate(() => document.getElementById('app').classList.add('is-fs'));

    await expect(topbar).toBeHidden();
    await expect(bar).toBeVisible();
    await expect(page.locator('#next')).toBeEnabled();

    const barBox = await bar.boundingBox();
    const viewportBox = await page.locator('#viewport').boundingBox();

    // The slide area ends where the bar begins: the bar never covers the stage.
    expect(viewportBox.y + viewportBox.height).toBeLessThanOrEqual(barBox.y + 1);
    expect(viewportBox.height).toBeGreaterThan(before.height);
});

test('the stage carries the deck language while <html lang> stays the interface locale', async ({ page }) => {
    await openDeck(page);

    await expect(page.locator('#stage')).toHaveAttribute('lang', 'ru');
    expect(await page.evaluate(() => document.documentElement.lang)).toBe('uz');
});

test('the gallery and the viewer read one template registry', async ({ page }) => {
    await openDeck(page);

    const options = await page.locator('#theme option').allTextContents();

    expect(options).toEqual(TEMPLATES.map((template) => template.label));
});

test('printing a 15-slide deck of the longest accepted content gives 15 pages at a readable size', async ({ page }) => {
    await openDeck(page);

    const slides = await page.locator('.slide').count();
    expect(slides).toBe(15);

    const fits = await page.evaluate(() => [...document.querySelectorAll('.slide')]
        .map((slide) => Number(getComputedStyle(slide).getPropertyValue('--k'))));
    // 0.48 is the floor the fit loop can reach: it steps by 0.04 while k > 0.5.
    expect(fits.every((k) => k >= 0.48 && k <= 1)).toBe(true);

    await page.emulateMedia({ media: 'print' });

    const printed = await page.evaluate(() => {
        const slide = document.querySelector('.slide');
        const stage = document.getElementById('stage');
        const px = (value) => Number.parseFloat(value);

        return {
            chromeHidden: ['.topbar', '.bar', '.filmstrip', '.edit-row', '.app-alert']
                .every((selector) => getComputedStyle(document.querySelector(selector)).display === 'none'),
            stageTransform: getComputedStyle(stage).transform,
            slideVisibility: getComputedStyle(slide).visibility,
            slideOpacity: getComputedStyle(slide).opacity,
            breakAfter: getComputedStyle(slide).breakAfter,
            keptFit: Number(getComputedStyle(slide).getPropertyValue('--k')),
            answersRevealed: [...document.querySelectorAll('.q-ans')]
                .some((node) => getComputedStyle(node).display !== 'none'),
            footPx: px(getComputedStyle(document.querySelector('.s-foot')).fontSize),
            markPx: px(getComputedStyle(document.querySelector('.item-mark, .q-n')).fontSize),
        };
    });

    expect(printed.chromeHidden).toBe(true);
    expect(printed.stageTransform === 'none' || printed.stageTransform === 'matrix(1, 0, 0, 1, 0, 0)').toBe(true);
    expect(printed.slideVisibility).toBe('visible');
    expect(printed.slideOpacity).toBe('1');
    expect(printed.breakAfter).toBe('page');
    expect(printed.keptFit).toBeGreaterThanOrEqual(0.48);
    expect(printed.answersRevealed).toBe(false);

    // docs/ai/ui-rules.md: footer and page number at least 9.5pt, an index at least 9pt.
    // The page box is the 1600x900 stage, so 1pt here is 1.333 CSS px.
    expect(printed.footPx).toBeGreaterThanOrEqual(9.5 * 1.3333);
    expect(printed.markPx).toBeGreaterThanOrEqual(9 * 1.3333);

    await page.emulateMedia({ media: null });

    const pdf = await page.pdf({ preferCSSPageSize: true, printBackground: true });
    const pages = (pdf.toString('latin1').match(/\/Type\s*\/Page[^s]/g) || []).length;

    expect(pages).toBe(15);
});

test('a non-Latin deck prints in a declared face, not whatever the browser substitutes', async ({ page }) => {
    await openDeck(page);

    const stacks = await page.evaluate(() => {
        const title = document.querySelector('.c-title') || document.querySelector('.t-title');
        const body = document.querySelector('.item-text') || document.querySelector('.s-body');

        return {
            title: getComputedStyle(title).fontFamily,
            body: getComputedStyle(body).fontFamily,
        };
    });

    for (const stack of Object.values(stacks)) {
        expect(stack).toMatch(/Noto|DejaVu|Arial Unicode/);
        expect(stack.split(',').length).toBeGreaterThan(2);
    }

    // The declared stack is the requirement; this reads back what Chromium actually
    // painted the Cyrillic text with, so a stack nothing on the machine can satisfy
    // fails here instead of shipping a per-machine substitute.
    const cdp = await page.context().newCDPSession(page);
    await cdp.send('DOM.enable');
    await cdp.send('CSS.enable');

    const { root } = await cdp.send('DOM.getDocument');
    const { nodeId } = await cdp.send('DOM.querySelector', { nodeId: root.nodeId, selector: '.c-title' });
    const { fonts } = await cdp.send('CSS.getPlatformFontsForNode', { nodeId });
    const painted = fonts.map((font) => font.familyName);

    expect(painted.length).toBeGreaterThan(0);
    expect(painted.join(' ')).toMatch(/Noto|DejaVu|Arial Unicode|Liberation/);
});
