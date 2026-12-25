import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const READER = readFileSync(path.resolve(HERE, '../../resources/js/library-reader.js'), 'utf8');
const READER_CSS = readFileSync(path.resolve(HERE, '../../resources/css/library-reader.css'), 'utf8')
    .replace("@import '@openpageflip/core/styles.css';", '');
const TURN_MODULE = readFileSync(path.resolve(HERE, '../../resources/js/library-page-turn.js'), 'utf8')
    .replace("'@openpageflip/core'", "'/openpageflip.js'")
    .concat('\nwindow.__foldEngineInstalled = true;\n');
const FLIP_ENGINE = readFileSync(path.resolve(HERE, '../../node_modules/@openpageflip/core/dist/index.js'), 'utf8');
const FLIP_CSS = readFileSync(path.resolve(HERE, '../../node_modules/@openpageflip/core/dist/styles.css'), 'utf8');
// The reader is inlined here as a raw module, so its two bundler-resolved imports have to
// be served: the gate module as itself, and its stylesheet as an empty module, because a
// browser cannot import CSS without a bundler.
const GATE_MODULE = readFileSync(path.resolve(HERE, '../../resources/js/lib/guest-gate.js'), 'utf8');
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
};

const PAGE = `<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>reader harness</title></head>
<body>
<div class="library-reader" data-library-reader
     data-open-url="${ORIGIN}/api/open" data-progress-url="${ORIGIN}/api/progress"
     data-detail-url="${ORIGIN}/book" data-book-id="book-1" data-pages="20" data-store-progress="1"
     data-flip-sound="${ORIGIN}/page-flip.mp3">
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
            <button class="lr-colour" data-reader-colour="#2563eb" aria-pressed="true"></button>
            <button class="lr-colour" data-reader-colour="#dc2626" aria-pressed="false"></button>
            <button class="lr-control" data-reader-draw="eraser" aria-pressed="false">Eraser</button>
            <button class="lr-control" data-reader-undo>Undo</button><button class="lr-control" data-reader-clear>Clear</button></div>
        <section class="lr-filmstrip" data-reader-filmstrip hidden><ol class="lr-filmstrip__track" data-reader-filmstrip-track></ol></section>
    </main>
    <div class="lr-toolbar" role="toolbar">
        <button type="button" class="lr-control" data-reader-prev aria-label="Previous">${ICON}</button>
        <button type="button" class="lr-control" data-reader-goto-open aria-label="Go to page">
            <span data-reader-counter>1 / 20</span>
        </button>
        <button type="button" class="lr-control" data-reader-next aria-label="Next">${ICON}</button>
        <button type="button" class="lr-control" data-reader-filmstrip-toggle aria-pressed="false">${ICON}</button>
        <button type="button" class="lr-control" data-reader-sound-toggle aria-pressed="true">
            <span data-reader-sound-icon="on">${ICON}</span><span data-reader-sound-icon="off" hidden>${ICON}</span>
        </button>
        <button type="button" class="lr-control" data-reader-zoom-in>Zoom</button>
        <button type="button" class="lr-control" data-reader-zoom-reset>Reset</button>
        <form data-reader-goto-form hidden><input data-reader-goto-input type="number" value="1">
            <button type="submit">Go</button><button type="button" data-reader-goto-cancel>${ICON}</button></form>
    </div>
</div>
<script type="module">${READER}</script>
</body></html>`;

const FLIP_SOUND = readFileSync(path.resolve(HERE, '../../public/assets/library/page-flip.mp3'));

const PAGE_IMAGE = Buffer.from('<svg xmlns="http://www.w3.org/2000/svg" width="825" height="1200"><rect width="825" height="1200" fill="white"/><text x="80" y="150" font-size="55">Textbook page</text><path d="M80 240h650M80 300h650M80 360h650" stroke="#333" stroke-width="8"/></svg>');

test.beforeEach(async ({ page }) => {
    await page.route(`${ORIGIN}/library-page-turn.js`, (route) => route.fulfill({ contentType: 'text/javascript', body: TURN_MODULE }));
    await page.route(`${ORIGIN}/openpageflip.js`, (route) => route.fulfill({ contentType: 'text/javascript', body: FLIP_ENGINE }));
    await page.route(`${ORIGIN}/lib/guest-gate.js`, (route) => route.fulfill({ contentType: 'text/javascript', body: GATE_MODULE }));
    await page.route(`${ORIGIN}/css/guest-gate.css`, (route) => route.fulfill({ contentType: 'text/javascript', body: '' }));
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
    await page.route(`${ORIGIN}/page-flip.mp3`, (route) => route.fulfill({ status: 200, contentType: 'audio/mpeg', body: FLIP_SOUND }));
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
    await page.locator('[data-reader-draw="pen"]').click();
    const ink = page.locator('[data-reader-ink]').first();
    let box = await ink.boundingBox();
    await page.mouse.move(box.x + box.width * 0.3, box.y + box.height * 0.3);
    await page.mouse.down();
    await page.mouse.move(box.x + box.width * 0.5, box.y + box.height * 0.5, { steps: 6 });
    await page.mouse.up();
    await page.reload();
    await page.addStyleTag({ content: READER_CSS });
    await expect(ink.locator('polyline')).toHaveCount(1);
    await page.locator('[data-reader-draw="eraser"]').click();
    box = await ink.boundingBox();
    await page.mouse.click(box.x + box.width * 0.4, box.y + box.height * 0.4);
    await expect(ink.locator('polyline')).toHaveCount(0);
    await page.reload();
    await expect(ink.locator('polyline')).toHaveCount(0);
});

test('a drawing survives a page turn and a reload without a single request', async ({ page }) => {
    const calls = [];
    page.on('request', (request) => {
        const path = new URL(request.url()).pathname;

        if (path.startsWith('/api/')) calls.push(`${request.method()} ${path}`);
    });

    await page.addStyleTag({ content: READER_CSS });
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

    await page.reload();
    await page.addStyleTag({ content: READER_CSS });
    await expect(ink.locator('polyline')).toHaveCount(1);

    // A drawing is a reading aid held in this tab: no page may cost a round trip for it.
    expect(calls.filter((call) => call.includes('annotation'))).toEqual([]);
    expect(calls.some((call) => call.startsWith('PUT'))).toBe(false);
});

test('a drawing is held for this tab only', async ({ page }) => {
    await page.addStyleTag({ content: READER_CSS });
    await page.locator('[data-reader-draw="pen"]').click();
    const ink = page.locator('[data-reader-ink]').first();
    const box = await ink.boundingBox();
    await page.mouse.move(box.x + box.width * 0.3, box.y + box.height * 0.3);
    await page.mouse.down();
    await page.mouse.move(box.x + box.width * 0.5, box.y + box.height * 0.5, { steps: 4 });
    await page.mouse.up();
    await expect(ink.locator('polyline')).toHaveCount(1);

    // Session storage dies with the tab, which is the lifetime the drawing is meant to
    // have; a key in local storage would outlive it on the reader's machine.
    const stores = await page.evaluate(() => ({
        session: Object.keys(window.sessionStorage).filter((key) => key.startsWith('library.ink.')),
        local: Object.keys(window.localStorage).filter((key) => key.startsWith('library.ink.')),
    }));

    expect(stores.session).toHaveLength(1);
    expect(stores.local).toEqual([]);
});

test('the chosen colour is the one the stroke carries', async ({ page }) => {
    await page.addStyleTag({ content: READER_CSS });
    await page.locator('[data-reader-colour="#dc2626"]').click();
    await expect(page.locator('[data-reader-draw="pen"]')).toHaveAttribute('aria-pressed', 'true');
    await expect(page.locator('[data-reader-colour="#2563eb"]')).toHaveAttribute('aria-pressed', 'false');

    const ink = page.locator('[data-reader-ink]').first();
    const box = await ink.boundingBox();
    await page.mouse.move(box.x + box.width * 0.3, box.y + box.height * 0.3);
    await page.mouse.down();
    await page.mouse.move(box.x + box.width * 0.5, box.y + box.height * 0.5, { steps: 4 });
    await page.mouse.up();

    await expect(ink.locator('polyline')).toHaveAttribute('stroke', '#dc2626');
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

test('turning a page uses the fold engine and releases it after the animation', async ({ page }) => {
    await page.addStyleTag({ content: FLIP_CSS + READER_CSS });

    // The reader turns without the lazily imported fold engine until it evaluates; click only after it has.
    await page.waitForFunction(() => window.__foldEngineInstalled === true);

    await page.locator('.lr-control[data-reader-next]').click();
    await expect(page.locator('.lr-turn-book')).toBeVisible();
    await expect(page.locator('.opf-page--turning')).toHaveCount(1);
    await expect(page.locator('.lr-turn-book')).toHaveCount(0);
    await expect.poll(() => counter(page)).toBe('2 / 20');
});

test('a turn lasts while the next page is still loading', async ({ page }) => {
    await page.route(`${ORIGIN}/p/20-*`, async (route) => {
        await new Promise((resolve) => setTimeout(resolve, 900));
        await route.fulfill({ status: 200, contentType: 'image/svg+xml', body: PAGE_IMAGE });
    });
    await page.addStyleTag({ content: FLIP_CSS + READER_CSS });
    await page.waitForFunction(() => window.__foldEngineInstalled === true);
    await expect(page.locator('[data-reader-image]').first()).toHaveAttribute('src', /\/p\/1-/);
    await page.evaluate(() => {
        window.__fold = {};
        new MutationObserver((records) => records.forEach((record) => {
            record.addedNodes.forEach((node) => node.classList?.contains('lr-turn-book') && (window.__fold.added = performance.now()));
            record.removedNodes.forEach((node) => node.classList?.contains('lr-turn-book') && (window.__fold.removed = performance.now()));
        })).observe(document.querySelector('[data-reader-spread]'), { childList: true });
    });

    await page.keyboard.press('End');

    await expect.poll(() => page.evaluate(() => window.__fold.removed || 0)).toBeGreaterThan(0);
    expect(await page.evaluate(() => window.__fold.removed - window.__fold.added)).toBeGreaterThan(300);
});

test('zoom keeps the enlarged page scrollable', async ({ page }) => {
    await page.addStyleTag({ content: READER_CSS });
    for (let i = 0; i < 5; i += 1) await page.locator('[data-reader-zoom-in]').click();
    const dimensions = await page.locator('[data-reader-stage]').evaluate((stage) => ({
        width: stage.clientWidth, scrollWidth: stage.scrollWidth,
        height: stage.clientHeight, scrollHeight: stage.scrollHeight,
    }));
    expect(dimensions.scrollWidth).toBeGreaterThan(dimensions.width);
    expect(dimensions.scrollHeight).toBeGreaterThan(dimensions.height);
    await page.locator('[data-reader-zoom-reset]').click();
    const reset = await page.locator('[data-reader-stage]').evaluate((stage) => stage.scrollWidth - stage.clientWidth);

    expect(reset).toBeLessThanOrEqual(1);
});

test.describe('phone interaction', () => {
    test.use({ hasTouch: true, isMobile: true });

    test('draws with touch and opens the page list without moving the page', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await page.addStyleTag({ content: FLIP_CSS + READER_CSS });
        await expect.poll(() => page.locator('[data-library-reader]').evaluate((node) => node.style.getPropertyValue('--reader-vh'))).toBe('844px');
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
        });
});

test('a page turn plays the flip sound, and the toggle silences it and is remembered', async ({ page }) => {
    await page.addStyleTag({ content: READER_CSS });
    await page.evaluate(() => {
        window.__plays = 0;
        const play = window.HTMLMediaElement.prototype.play;
        window.HTMLMediaElement.prototype.play = function patched() {
            window.__plays += 1;

            return play.call(this).catch(() => {});
        };
    });

    await page.locator('.lr-control[data-reader-next]').click();
    await expect.poll(() => counter(page)).toBe('2 / 20');
    await expect.poll(() => page.evaluate(() => window.__plays)).toBe(1);

    await page.locator('[data-reader-sound-toggle]').click();
    await expect(page.locator('[data-reader-sound-toggle]')).toHaveAttribute('aria-pressed', 'false');
    await page.locator('.lr-control[data-reader-next]').click();
    await expect.poll(() => counter(page)).toBe('3 / 20');
    expect(await page.evaluate(() => window.__plays)).toBe(1);

    expect(await page.evaluate(() => window.localStorage.getItem('library.reader.sound'))).toBe('0');
    await page.reload();
    await page.waitForFunction(() => (document.querySelector('[data-reader-counter]')?.textContent || '').includes('/'));
    await expect(page.locator('[data-reader-sound-toggle]')).toHaveAttribute('aria-pressed', 'false');
    await expect(page.locator('[data-reader-sound-icon="off"]')).toBeVisible();
});

test('a refused playback does not stop the page turning', async ({ page }) => {
    await page.addStyleTag({ content: READER_CSS });
    await page.evaluate(() => {
        window.HTMLMediaElement.prototype.play = () => Promise.reject(new DOMException('blocked', 'NotAllowedError'));
    });

    await page.locator('.lr-control[data-reader-next]').click();
    await expect.poll(() => counter(page)).toBe('2 / 20');
});
