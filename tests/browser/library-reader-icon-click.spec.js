import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const READER = readFileSync(path.resolve(HERE, '../../resources/js/library-reader.js'), 'utf8');
const READER_CSS = readFileSync(path.resolve(HERE, '../../resources/css/library-reader.css'), 'utf8')
    .replace("@import '@openpageflip/core/styles.css';", '');
const TURN_MODULE = readFileSync(path.resolve(HERE, '../../resources/js/library-page-turn.js'), 'utf8')
    .replace("'@openpageflip/core'", "'/openpageflip.js'");
const FLIP_ENGINE = readFileSync(path.resolve(HERE, '../../node_modules/@openpageflip/core/dist/index.js'), 'utf8');
const FLIP_CSS = readFileSync(path.resolve(HERE, '../../node_modules/@openpageflip/core/dist/styles.css'), 'utf8');
const ORIGIN = 'https://library-reader-harness.test';

// Every reader control carries its icon as an inline <svg>, so the icon is what a
// pointer actually lands on. An SVG element is not an HTMLElement, and a delegated
// handler that narrows the click target to HTMLElement drops the click silently:
// the page never turns and nothing is logged.
const ICON = '<svg viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" class="icon"><path d="M9 6l6 6-6 6" stroke="currentColor" fill="none"/></svg>';

const LABELS = {
    pageOf: '{page} / {total}',
    pageLabel: 'Page {page}',
    loading: 'Loading',
    pageFailed: 'Page failed',
    sessionFailed: 'Session failed',
    inkLoading: 'Loading drawings', inkSaving: 'Saving drawings',
    inkSaved: 'Drawings saved', inkFailed: 'Drawing save failed',
};

const PAGE = `<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>reader harness</title></head>
<body>
<div class="library-reader" data-library-reader
     data-open-url="${ORIGIN}/api/open" data-progress-url="${ORIGIN}/api/progress"
     data-detail-url="${ORIGIN}/book" data-book-id="book-1" data-reader-user="1" data-pages="20" data-store-progress="1"
     data-annotations-url="${ORIGIN}/api/annotations/{page}">
    <script type="application/json" data-reader-labels>${JSON.stringify(LABELS)}</script>
    <header class="lr-topbar"><span class="lr-brand">EduGames.uz</span><h1 class="lr-title">Ingliz tili 11-sinf, daftar</h1></header>
    <main class="lr-stage" data-reader-stage>
        <button type="button" class="lr-edge lr-edge--prev" data-reader-prev aria-label="Previous">${ICON}</button>
        <div class="lr-spread" data-reader-spread>
            <figure class="lr-page" data-reader-page="0">
                <img class="lr-page__image" data-reader-image alt="" role="img">
                <svg class="lr-ink" data-reader-ink viewBox="0 0 1000 1000" preserveAspectRatio="none"></svg>
                <span class="lr-page__state" data-reader-state aria-hidden="true"></span>
                <button type="button" data-reader-retry hidden>${ICON}</button>
            </figure>
            <figure class="lr-page" data-reader-page="1" hidden>
                <img class="lr-page__image" data-reader-image alt="" role="img">
                <svg class="lr-ink" data-reader-ink viewBox="0 0 1000 1000" preserveAspectRatio="none"></svg>
                <span class="lr-page__state" data-reader-state aria-hidden="true"></span>
                <button type="button" data-reader-retry hidden>${ICON}</button>
            </figure>
        </div>
        <button type="button" class="lr-edge lr-edge--next" data-reader-next aria-label="Next">${ICON}</button>
        <div class="lr-draw-tools"><button class="lr-control" data-reader-draw="pen" aria-pressed="false">Pen</button>
            <button class="lr-control" data-reader-draw="eraser" aria-pressed="false">Eraser</button>
            <button class="lr-control" data-reader-undo>Undo</button><button class="lr-control" data-reader-clear>Clear</button></div>
        <p data-reader-ink-status role="status"></p>
        <section class="lr-filmstrip" data-reader-filmstrip hidden><ol class="lr-filmstrip__track" data-reader-filmstrip-track></ol></section>
    </main>
    <div class="lr-toolbar" role="toolbar">
        <button type="button" class="lr-control" data-reader-prev aria-label="Previous">${ICON}</button>
        <button type="button" class="lr-control" data-reader-goto-open aria-label="Go to page">
            <span data-reader-counter>1 / 20</span>
        </button>
        <button type="button" class="lr-control" data-reader-next aria-label="Next">${ICON}</button>
        <button type="button" class="lr-control" data-reader-filmstrip-toggle aria-pressed="false">${ICON}</button>
        <button type="button" class="lr-control" data-reader-zoom-in>Zoom</button>
        <button type="button" class="lr-control" data-reader-fit>Fit</button>
        <form data-reader-goto-form hidden><input data-reader-goto-input type="number" value="1">
            <button type="submit">Go</button><button type="button" data-reader-goto-cancel>${ICON}</button></form>
    </div>
</div>
<script type="module">${READER}</script>
</body></html>`;

const PAGE_IMAGE = Buffer.from('<svg xmlns="http://www.w3.org/2000/svg" width="825" height="1200"><rect width="825" height="1200" fill="white"/><text x="80" y="150" font-size="55">Textbook page</text><path d="M80 240h650M80 300h650M80 360h650" stroke="#333" stroke-width="8"/></svg>');

test.beforeEach(async ({ page }) => {
    const savedInk = new Map();
    await page.route(`${ORIGIN}/library-page-turn.js`, (route) => route.fulfill({ contentType: 'text/javascript', body: TURN_MODULE }));
    await page.route(`${ORIGIN}/openpageflip.js`, (route) => route.fulfill({ contentType: 'text/javascript', body: FLIP_ENGINE }));
    await page.route(`${ORIGIN}/api/annotations/*`, async (route) => {
        const key = new URL(route.request().url()).pathname;
        const current = savedInk.get(key) || { strokes: [], revision: 0 };
        if (route.request().method() === 'PUT') {
            const body = route.request().postDataJSON();
            if (body.revision !== current.revision) return route.fulfill({ status: 409, contentType: 'application/json', body: '{}' });
            savedInk.set(key, { strokes: body.strokes, revision: current.revision + 1 });
        }
        await route.fulfill({ contentType: 'application/json', body: JSON.stringify(savedInk.get(key) || current) });
    });
    await page.route(`${ORIGIN}/api/open`, (route) => route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
            success: true,
            data: {
                pagesCount: 20,
                lastPage: null,
                scales: [1],
                pageUrlTemplate: `${ORIGIN}/p/{n}-{s}.png`,
                renewAfter: Math.floor(Date.now() / 1000) + 3600,
            },
        }),
    }));
    await page.route(`${ORIGIN}/api/progress`, (route) => route.fulfill({
        status: 200, contentType: 'application/json', body: JSON.stringify({ success: true, data: { page: 1 } }),
    }));
    await page.route(`${ORIGIN}/p/*`, (route) => route.fulfill({ status: 200, contentType: 'image/svg+xml', body: PAGE_IMAGE }));
    await page.route(`${ORIGIN}/read`, (route) => route.fulfill({ status: 200, contentType: 'text/html', body: PAGE }));

    await page.setViewportSize({ width: 820, height: 700 });
    await page.goto(`${ORIGIN}/read`);
    await page.waitForFunction(() => (document.querySelector('[data-reader-counter]')?.textContent || '').includes('/'));
    await expect(page.locator('[data-reader-page="0"]')).not.toHaveClass(/is-loading/);
});
const counter = (page) => page.locator('[data-reader-counter]').innerText();

test('the next arrow turns the page when the pointer lands on its icon', async ({ page }) => {
    await expect.poll(() => counter(page)).toBe('1 / 20');

    await page.locator('.lr-edge[data-reader-next] svg').click();

    await expect.poll(() => counter(page)).toBe('2 / 20');
});

test('the toolbar arrows turn the page from their icons, forward and back', async ({ page }) => {
    await page.locator('.lr-control[data-reader-next] svg').click();
    await expect.poll(() => counter(page)).toBe('2 / 20');

    await page.locator('.lr-control[data-reader-next] svg').click();
    await expect.poll(() => counter(page)).toBe('3 / 20');

    await page.locator('.lr-control[data-reader-prev] svg').click();
    await expect.poll(() => counter(page)).toBe('2 / 20');
});

test('the filmstrip toggle answers a click on its icon', async ({ page }) => {
    await expect(page.locator('[data-reader-filmstrip]')).toBeHidden();

    await page.locator('[data-reader-filmstrip-toggle] svg').click();

    await expect(page.locator('[data-reader-filmstrip]')).toBeVisible();
});

test('the keyboard still turns the page, so the harness itself is sound', async ({ page }) => {
    await page.keyboard.press('ArrowRight');

    await expect.poll(() => counter(page)).toBe('2 / 20');
});

test('opening the page list keeps the book in place', async ({ page }) => {
    await page.addStyleTag({ content: READER_CSS });
    const book = page.locator('[data-reader-spread]');
    const before = await book.boundingBox();
    await page.locator('[data-reader-filmstrip-toggle]').click();
    const after = await book.boundingBox();
    expect(after.x).toBeCloseTo(before.x, 0);
    expect(after.y).toBeCloseTo(before.y, 0);
    expect(after.width).toBeCloseTo(before.width, 0);
    await page.locator('[data-reader-thumb="15"]').click();
    await expect.poll(() => counter(page)).toBe('15 / 20');
});

test('a portrait page fits within the available stage', async ({ page }) => {
    await page.addStyleTag({ content: READER_CSS });
    const stage = await page.locator('[data-reader-stage]').boundingBox();
    const book = await page.locator('[data-reader-spread]').boundingBox();
    expect(book.y).toBeGreaterThanOrEqual(stage.y);
    expect(book.y + book.height).toBeLessThanOrEqual(stage.y + stage.height);
});

test('drawing follows its page and can be undone', async ({ page }) => {
    await page.addStyleTag({ content: READER_CSS });
    await expect(page.locator('[data-reader-ink-status]')).toBeEmpty();
    await page.locator('[data-reader-draw="pen"]').click();
    const ink = page.locator('[data-reader-ink]').first();
    const box = await ink.boundingBox();
    await page.mouse.move(box.x + box.width * 0.3, box.y + box.height * 0.3);
    await page.mouse.down();
    await page.mouse.move(box.x + box.width * 0.5, box.y + box.height * 0.5, { steps: 4 });
    await page.mouse.up();
    await expect(ink.locator('polyline')).toHaveCount(1);
    await page.locator('.lr-control[data-reader-next]').click();
    await expect.poll(() => counter(page)).toBe('2 / 20');
    await expect(ink.locator('polyline')).toHaveCount(0);
    await page.locator('.lr-control[data-reader-prev]').click();
    await expect.poll(() => counter(page)).toBe('1 / 20');
    await expect(ink.locator('polyline')).toHaveCount(1);
    await page.locator('[data-reader-undo]').click();
    await expect(ink.locator('polyline')).toHaveCount(0);
});

test('drawing persists after reload and the eraser removes a stroke', async ({ page }) => {
    await page.addStyleTag({ content: READER_CSS });
    await expect(page.locator('[data-reader-ink-status]')).toBeEmpty();
    await page.locator('[data-reader-draw="pen"]').click();
    const ink = page.locator('[data-reader-ink]').first();
    let box = await ink.boundingBox();
    await page.mouse.move(box.x + box.width * 0.3, box.y + box.height * 0.3);
    await page.mouse.down();
    await page.mouse.move(box.x + box.width * 0.5, box.y + box.height * 0.5, { steps: 6 });
    await page.mouse.up();
    await expect(page.locator('[data-reader-ink-status]')).toHaveText('Drawings saved');
    await page.reload();
    await page.addStyleTag({ content: READER_CSS });
    await expect(ink.locator('polyline')).toHaveCount(1);
    await page.locator('[data-reader-draw="eraser"]').click();
    box = await ink.boundingBox();
    await page.mouse.click(box.x + box.width * 0.4, box.y + box.height * 0.4);
    await expect(ink.locator('polyline')).toHaveCount(0);
    await expect(page.locator('[data-reader-ink-status]')).toHaveText('Drawings saved');
    await page.reload();
    await expect(ink.locator('polyline')).toHaveCount(0);
});

test('a failed save keeps the drawing locally and retries after reload', async ({ page }) => {
    let serverStrokes = [];
    let serverRevision = 0;
    let offline = true;
    await page.route(`${ORIGIN}/api/annotations/*`, (route) => {
        if (route.request().method() === 'PUT') {
            if (offline) return route.fulfill({ status: 503, body: '' });
            serverStrokes = route.request().postDataJSON().strokes;
            serverRevision += 1;
        }
        return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ strokes: serverStrokes, revision: serverRevision }) });
    });
    await page.addStyleTag({ content: READER_CSS });
    await expect(page.locator('[data-reader-ink-status]')).toBeEmpty();
    await page.locator('[data-reader-draw="pen"]').click();
    const ink = page.locator('[data-reader-ink]').first();
    const box = await ink.boundingBox();
    await page.mouse.move(box.x + box.width * 0.3, box.y + box.height * 0.3);
    await page.mouse.down();
    await page.mouse.move(box.x + box.width * 0.5, box.y + box.height * 0.5, { steps: 4 });
    await page.mouse.up();
    await expect(page.locator('[data-reader-ink-status]')).toHaveText('Drawing save failed');
    offline = false;
    await page.reload();
    await expect(ink.locator('polyline')).toHaveCount(1);
    await expect(page.locator('[data-reader-ink-status]')).toHaveText('Drawings saved');
    expect(serverStrokes).toHaveLength(1);
});

for (const width of [1440, 1024, 768, 390]) {
    test(`the page-turn edges stay clickable beside the drawing tools at ${width}px`, async ({ page }) => {
        await page.setViewportSize({ width, height: 844 });
        await page.addStyleTag({ content: READER_CSS });
        await page.waitForTimeout(200);

        const reached = await page.evaluate(() => [...document.querySelectorAll('.lr-edge')].map((edge) => {
            const box = edge.getBoundingClientRect();
            const point = document.elementFromPoint(box.x + box.width / 2, box.y + box.height / 2);

            return {
                edge: edge.className,
                owner: point?.closest('button')?.className ?? point?.tagName ?? 'none',
                reachesEdge: point?.closest('.lr-edge') === edge,
            };
        }));

        // The drawing tools sit on the same side as an edge control and above it, so an
        // offset that forgets the edge covers the arrow a reader aims at: the click
        // selects a pen instead of turning the page.
        for (const edge of reached) {
            expect(edge.reachesEdge, `${edge.edge}: its own arrow must take the click, not ${edge.owner}`).toBe(true);
        }
    });
}

test('a drawing left behind by a closed tab is recovered by the next one', async ({ page }) => {
    let serverStrokes = [];
    let serverRevision = 0;
    let offline = true;
    await page.route(`${ORIGIN}/api/annotations/*`, (route) => {
        if (route.request().method() === 'PUT') {
            if (offline) return route.fulfill({ status: 503, body: '' });
            serverStrokes = route.request().postDataJSON().strokes;
            serverRevision += 1;
        }
        return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ strokes: serverStrokes, revision: serverRevision }) });
    });
    await page.addStyleTag({ content: READER_CSS });
    await page.locator('[data-reader-draw="pen"]').click();
    const ink = page.locator('[data-reader-ink]').first();
    const box = await ink.boundingBox();
    await page.mouse.move(box.x + box.width * 0.3, box.y + box.height * 0.3);
    await page.mouse.down();
    await page.mouse.move(box.x + box.width * 0.5, box.y + box.height * 0.5, { steps: 4 });
    await page.mouse.up();
    await expect(page.locator('[data-reader-ink-status]')).toHaveText('Drawing save failed');

    // The tab is gone, not reloaded: its session id goes with it, so the backup is
    // keyed to a tab that will never run again.
    await page.evaluate(() => window.sessionStorage.clear());
    offline = false;
    await page.reload();
    await expect(ink.locator('polyline')).toHaveCount(1);
    await expect(page.locator('[data-reader-ink-status]')).toHaveText('Drawings saved');
    expect(serverStrokes).toHaveLength(1);

    // The recovered backup is dropped once it is on the server, so a closed tab cannot
    // leave a key behind for good.
    const leftovers = await page.evaluate(() => Object.keys(window.localStorage).filter((key) => key.startsWith('library.ink.')));
    expect(leftovers).toEqual([]);
});

test('concurrent changes on another device are merged before saving', async ({ page }) => {
    let remote = { strokes: [{ id: 'other-device', tool: 'pen', points: [[10, 10], [20, 20]] }], revision: 1 };
    await page.route(`${ORIGIN}/api/annotations/*`, (route) => {
        if (route.request().method() === 'PUT') {
            const body = route.request().postDataJSON();
            if (body.revision !== remote.revision) return route.fulfill({ status: 409, contentType: 'application/json', body: '{}' });
            remote = { strokes: body.strokes, revision: remote.revision + 1 };
        }
        return route.fulfill({ contentType: 'application/json', body: JSON.stringify(remote) });
    });
    await page.addStyleTag({ content: READER_CSS });
    await expect(page.locator('[data-reader-ink-status]')).toBeEmpty();
    await page.locator('[data-reader-draw="pen"]').click();
    const ink = page.locator('[data-reader-ink]').first();
    const box = await ink.boundingBox();
    await page.mouse.move(box.x + box.width * 0.3, box.y + box.height * 0.3);
    await page.mouse.down();
    await page.mouse.move(box.x + box.width * 0.5, box.y + box.height * 0.5, { steps: 4 });
    await page.mouse.up();
    await expect(page.locator('[data-reader-ink-status]')).toHaveText('Drawings saved');
    expect(remote.strokes).toHaveLength(2);
    expect(remote.strokes.map((stroke) => stroke.id)).toContain('other-device');
    await expect(ink.locator('polyline')).toHaveCount(2);
});

test('erasing a known stroke preserves another device’s new stroke', async ({ page }) => {
    let remote = { strokes: [{ id: 'existing', tool: 'pen', points: [[300, 300], [500, 500]] }], revision: 1 };
    await page.route(`${ORIGIN}/api/annotations/*`, (route) => {
        if (route.request().method() === 'PUT') {
            const body = route.request().postDataJSON();
            if (body.revision !== remote.revision) return route.fulfill({ status: 409, contentType: 'application/json', body: '{}' });
            remote = { strokes: body.strokes, revision: remote.revision + 1 };
        }
        return route.fulfill({ contentType: 'application/json', body: JSON.stringify(remote) });
    });
    await page.reload();
    await page.addStyleTag({ content: READER_CSS });
    const ink = page.locator('[data-reader-ink]').first();
    await expect(ink.locator('polyline')).toHaveCount(1);
    remote = { strokes: [...remote.strokes, { id: 'new-remote', tool: 'pen', points: [[30, 30], [40, 40]] }], revision: 2 };
    await page.locator('[data-reader-draw="eraser"]').click();
    const box = await ink.boundingBox();
    await page.mouse.click(box.x + box.width * 0.4, box.y + box.height * 0.4);
    await expect(page.locator('[data-reader-ink-status]')).toHaveText('Drawings saved');
    expect(remote.strokes.map((stroke) => stroke.id)).toEqual(['new-remote']);
});

test('turning a page uses the fold engine and releases it after the animation', async ({ page }) => {
    await page.addStyleTag({ content: FLIP_CSS + READER_CSS });
    await page.locator('.lr-control[data-reader-next]').click();
    await expect(page.locator('.lr-turn-book')).toBeVisible();
    await expect(page.locator('.opf-page--turning')).toHaveCount(1);
    await expect(page.locator('.lr-turn-book')).toHaveCount(0);
    await expect.poll(() => counter(page)).toBe('2 / 20');
});

test('zoom keeps the enlarged page scrollable and fit width works', async ({ page }) => {
    await page.addStyleTag({ content: READER_CSS });
    for (let i = 0; i < 5; i += 1) await page.locator('[data-reader-zoom-in]').click();
    const dimensions = await page.locator('[data-reader-stage]').evaluate((stage) => ({
        width: stage.clientWidth, scrollWidth: stage.scrollWidth,
        height: stage.clientHeight, scrollHeight: stage.scrollHeight,
    }));
    expect(dimensions.scrollWidth).toBeGreaterThan(dimensions.width);
    expect(dimensions.scrollHeight).toBeGreaterThan(dimensions.height);
    await page.locator('[data-reader-fit]').click();
    await expect(page.locator('[data-reader-spread]')).toHaveCSS('zoom', /[\d.]+/);
});

test.describe('phone interaction', () => {
    test.use({ hasTouch: true, isMobile: true });

    test('draws with touch and opens the page list without moving the page', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await page.addStyleTag({ content: FLIP_CSS + READER_CSS });
        await expect.poll(() => page.locator('[data-library-reader]').evaluate((node) => node.style.getPropertyValue('--reader-vh'))).toBe('844px');
        await expect(page.locator('[data-reader-ink-status]')).toBeEmpty();
        const spread = page.locator('[data-reader-spread]');
        const before = await spread.boundingBox();
        await page.locator('[data-reader-filmstrip-toggle]').tap();
        const after = await spread.boundingBox();
        expect(after.x).toBeCloseTo(before.x, 0);
        expect(after.y).toBeCloseTo(before.y, 0);
        await page.locator('[data-reader-filmstrip-toggle]').tap();
        await page.locator('[data-reader-draw="pen"]').tap();
        const ink = page.locator('[data-reader-ink]').first();
        const box = await ink.boundingBox();
        const cdp = await page.context().newCDPSession(page);
        const point = (fraction) => ({ x: box.x + box.width * fraction, y: box.y + box.height * fraction });
        await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [point(0.3)] });
        await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [point(0.5)] });
        await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
        await expect(ink.locator('polyline')).toHaveCount(1);
        await expect(page.locator('[data-reader-ink-status]')).toHaveText('Drawings saved');
        const eraser = await page.locator('[data-reader-draw="eraser"]').boundingBox();
        await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x: eraser.x + eraser.width / 2, y: eraser.y + eraser.height / 2 }] });
        await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
        await expect(page.locator('[data-reader-draw="eraser"]')).toHaveAttribute('aria-pressed', 'true');
        const firstPoint = await ink.locator('polyline').getAttribute('points');
        const [x, y] = firstPoint.split(' ')[0].split(',').map(Number);
        const currentBox = await ink.boundingBox();
        const middle = { x: currentBox.x + currentBox.width * x / 1000, y: currentBox.y + currentBox.height * y / 1000 };
        await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [middle] });
        await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
        await expect.poll(() => counter(page)).toBe('1 / 20');
        await expect(ink.locator('polyline')).toHaveCount(0);
        await expect(page.locator('[data-reader-ink-status]')).toHaveText('Drawings saved');
    });
});
