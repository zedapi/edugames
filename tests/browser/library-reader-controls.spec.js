import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const source = (file) => readFileSync(path.resolve(HERE, '../..', file), 'utf8');
const READER = source('resources/js/library-reader.js');
const READER_CSS = source('resources/css/library-reader.css').replace("@import '@openpageflip/core/styles.css';", '');
const GATE_MODULE = source('resources/js/lib/guest-gate.js');
const TURN_MODULE = source('resources/js/library-page-turn.js').replace("'@openpageflip/core'", "'/openpageflip.js'");
const FLIP_ENGINE = source('node_modules/@openpageflip/core/dist/index.js');
const FLIP_CSS = source('node_modules/@openpageflip/core/dist/styles.css');
const ORIGIN = 'https://library-controls-harness.test';
const PAGES = 20;

const ICON = '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path d="M9 6l6 6-6 6" stroke="currentColor" fill="none"/></svg>';
const LABELS = { pageOf: 'Page {page} of {total}', pageLabel: 'Page {page}', loading: 'Loading', pageFailed: 'Failed' };
const BASE_CSS = `*{box-sizing:border-box;margin:0;padding:0;border:0 solid}body{font:16px/1.5 sans-serif}button{font:inherit;cursor:pointer}a{text-decoration:none}[hidden]{display:none!important}.sr-only{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%)}ol{list-style:none}html{--app-bottom-nav-height:4rem}`;

const control = (attributes, label, content = ICON) => `<button type="button" class="lr-control" ${attributes} aria-label="${label}">${content}</button>`;

const GATE = `<div data-guest-gate data-state='{"variant":"preview","blocked":false,"show_modal":false}'
    data-copy='{"hard":{"title":"t","body":"b"},"soft":{"title":"t","body":"b"},"actions":{"dismiss":"Keep reading"}}' hidden>
    <div data-guest-gate-dialog role="dialog" tabindex="-1"><h2 data-guest-gate-title></h2><p data-guest-gate-body></p>
    <button type="button" data-guest-gate-dismiss>Keep reading</button></div></div>`;

const harness = ({ bound, store, closeText, pages = PAGES }) => `<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>controls harness</title><style>${BASE_CSS}${FLIP_CSS}${READER_CSS}</style></head>
<body>
<div class="library-reader" data-library-reader data-open-url="${ORIGIN}/api/open" data-progress-url="${ORIGIN}/api/progress"
     data-detail-url="${ORIGIN}/book" data-book-id="book-1" data-pages="${pages}" data-store-progress="${store ? 1 : 0}"
     ${bound ? `data-preview-pages="${bound}"` : ''} data-flip-sound="${ORIGIN}/page-flip.mp3">
    <script type="application/json" data-reader-labels>${JSON.stringify(LABELS)}</script>
    <header class="lr-topbar"><a href="${ORIGIN}/home" class="lr-brand">EduGames</a>
        <div class="lr-heading"><h1 class="lr-title">Ingliz tili 11-sinf, ishchi daftar va mashqlar to'plami</h1>
            <p class="lr-context">Ingliz tili · 11-sinf</p></div></header>
    <main class="lr-stage" data-reader-stage>
        <button type="button" class="lr-edge lr-edge--prev" data-reader-prev aria-label="Previous">${ICON}</button>
        <div class="lr-spread" data-reader-spread>
            ${[0, 1].map((slot) => `<figure class="lr-page" data-reader-page="${slot}" ${slot ? 'hidden' : ''}>
                <img class="lr-page__image" data-reader-image alt="" role="img">
                <svg class="lr-ink" data-reader-ink viewBox="0 0 1000 1000" preserveAspectRatio="none"></svg>
                <span class="lr-page__state" data-reader-state></span>
                <button type="button" data-reader-retry hidden>retry</button></figure>`).join('')}
        </div>
        <button type="button" class="lr-edge lr-edge--next" data-reader-next aria-label="Next">${ICON}</button>
        <div class="lr-draw-tools">
            ${control('data-reader-draw="pen" aria-pressed="false"', 'Pen')}
            ${control('data-reader-draw="marker" aria-pressed="false"', 'Marker')}
            ${control('data-reader-draw="eraser" aria-pressed="false"', 'Eraser')}
            ${control('data-reader-undo', 'Undo')}
            ${control('data-reader-clear', 'Clear')}
            <div class="lr-draw-colours">${['#2563eb', '#dc2626', '#16a34a', '#f59e0b', '#111827'].map((colour) => `<button type="button" class="lr-colour" data-reader-colour="${colour}" style="--lr-colour:${colour}" aria-label="${colour}"></button>`).join('')}</div>
        </div>
        <section class="lr-filmstrip" data-reader-filmstrip hidden><ol class="lr-filmstrip__track" data-reader-filmstrip-track></ol></section>
    </main>
    <div class="lr-toolbar" role="toolbar">
        <div class="lr-toolbar__group">
            ${control('data-reader-prev', 'Previous')}
            <button type="button" class="lr-control lr-control--wide" data-reader-goto-open aria-label="Go to page"><span data-reader-counter>1 / ${pages}</span></button>
            ${control('data-reader-next', 'Next')}
        </div>
        <input type="range" class="lr-range" data-reader-range min="1" max="${pages}" step="1" value="1" aria-label="Go to page">
        <div class="lr-toolbar__group">
            ${control('data-reader-filmstrip-toggle aria-pressed="false"', 'Pages')}
            ${control('data-reader-more-toggle aria-expanded="false" aria-controls="library-reader-more"', 'More tools').replace('lr-control', 'lr-control lr-more-toggle')}
        </div>
        <div class="lr-more" id="library-reader-more" data-reader-more>
            <div class="lr-toolbar__group lr-more__first">
                ${control('data-reader-spread-toggle aria-pressed="false"', 'Spread')}
                ${control('data-reader-sound-toggle aria-pressed="true"', 'Sound')}
            </div>
            <div class="lr-toolbar__group">
                ${control('data-reader-zoom-out', 'Zoom out')}
                <button type="button" class="lr-control lr-control--wide" data-reader-zoom-reset aria-label="Reset zoom"><span data-reader-zoom-readout>100%</span></button>
                ${control('data-reader-zoom-in', 'Zoom in')}
                ${control('data-reader-fullscreen', 'Full screen')}
            </div>
        </div>
        <a href="${ORIGIN}/book" class="lr-close" data-reader-close>${ICON}<span class="lr-close__text">${closeText}</span></a>
    </div>
    <div class="lr-goto" data-reader-goto hidden><form data-reader-goto-form><input data-reader-goto-input type="number"><button type="submit">Go</button><button type="button" data-reader-goto-cancel>Cancel</button></form></div>
    <p class="sr-only" aria-live="polite" data-reader-live></p>
    ${bound ? GATE : ''}
</div>
<script type="module">${READER}</script>
</body></html>`;

const PAGE_IMAGE = '<svg xmlns="http://www.w3.org/2000/svg" width="825" height="1200"><rect width="825" height="1200" fill="white"/></svg>';

let requested = [];

const open = async (page, { width = 1100, height = 800, bound = 0, store = false, closeText = 'Close', clock = false, pages = PAGES } = {}) => {
    requested = [];
    if (clock) await page.clock.install();
    await page.addInitScript(() => {
        window.__plays = 0;
        window.HTMLMediaElement.prototype.play = () => {
            window.__plays += 1;

            return Promise.resolve();
        };
    });
    await page.route(`${ORIGIN}/**`, (route) => {
        const { pathname } = new URL(route.request().url());
        const script = (body) => route.fulfill({ contentType: 'text/javascript', body });

        if (pathname === '/library-page-turn.js') return script(TURN_MODULE);
        if (pathname === '/openpageflip.js') return script(FLIP_ENGINE);
        if (pathname === '/lib/guest-gate.js') return script(GATE_MODULE);
        if (pathname === '/css/guest-gate.css') return script('');
        if (pathname === '/api/open') {
            return route.fulfill({
                contentType: 'application/json',
                body: JSON.stringify({ data: { scales: [1], pageUrlTemplate: `${ORIGIN}/p/{n}-{s}.svg`, renewAfter: Math.floor(Date.now() / 1000) + 3600 } }),
            });
        }
        if (pathname.startsWith('/p/')) {
            requested.push(Number.parseInt(pathname.slice(3), 10));

            return route.fulfill({ contentType: 'image/svg+xml', body: PAGE_IMAGE });
        }
        if (pathname === '/book') return route.fulfill({ contentType: 'text/html', body: '<title>book</title>' });

        if (pathname === '/api/progress') return route.fulfill({ contentType: 'application/json', body: '{}' });

        return route.fulfill({ contentType: 'text/html', body: harness({ bound, store, closeText, pages }) });
    });
    await page.setViewportSize({ width, height });
    await page.goto(`${ORIGIN}/read`);
    await expect(page.locator('[data-reader-image]').first()).toHaveAttribute('src', /\/p\/1-/);
    await expect(page.locator('[data-reader-page="0"]')).not.toHaveClass(/is-loading/);
};

const counter = (page) => page.locator('[data-reader-counter]');
const slider = (page) => page.locator('[data-reader-range]');
const image = (page) => page.locator('[data-reader-image]').first();

const immersive = (page) => expect(page.locator('.library-reader')).toHaveClass(/is-immersive/);

const grabSlider = async (page, fraction) => {
    const box = await slider(page).boundingBox();
    const y = box.y + box.height / 2;

    await page.mouse.move(box.x + 11, y);
    await page.mouse.down();
    await page.mouse.move(box.x + box.width * fraction, y, { steps: 8 });
};

test.describe('page slider', () => {
    test('a drag changes only the counter and turns the page once, on release', async ({ page }) => {
        await open(page);
        await page.evaluate(() => {
            window.__sources = [];
            new MutationObserver(() => window.__sources.push(document.querySelector('[data-reader-image]').getAttribute('src')))
                .observe(document.querySelector('[data-reader-image]'), { attributes: true, attributeFilter: ['src'] });
        });

        await grabSlider(page, 0.7);

        await expect(counter(page)).not.toHaveText(`1 / ${PAGES}`);
        await expect(image(page)).toHaveAttribute('src', /\/p\/1-/);
        expect(await page.evaluate(() => [window.__plays, window.__sources.length])).toEqual([0, 0]);

        await page.mouse.up();

        const value = await slider(page).inputValue();

        expect(Number(value)).toBeGreaterThan(5);
        await expect(image(page)).toHaveAttribute('src', new RegExp(`/p/${value}-`));
        await expect(counter(page)).toHaveText(`${value} / ${PAGES}`);
        await expect(slider(page)).toHaveAttribute('aria-valuetext', `Page ${value} of ${PAGES}`);
        expect(await page.evaluate(() => [window.__plays, window.__sources.length])).toEqual([1, 1]);
    });

    for (const [name, interrupt] of [
        ['a cancelled pointer', (node) => node.dispatchEvent(new PointerEvent('pointercancel'))],
        ['lost focus', (node) => node.blur()],
    ]) {
        test(`${name} during a drag restores the counter`, async ({ page }) => {
            await open(page);
            await slider(page).focus();
            await grabSlider(page, 0.7);
            await expect(counter(page)).not.toHaveText(`1 / ${PAGES}`);

            await slider(page).evaluate(interrupt);

            await expect(counter(page)).toHaveText(`1 / ${PAGES}`);
            await expect(slider(page)).toHaveValue('1');
        });
    }

    test('a drag that returns to where it started leaves the counter in step', async ({ page }) => {
        await open(page);
        await grabSlider(page, 0.7);
        const box = await slider(page).boundingBox();
        await page.mouse.move(box.x + 2, box.y + box.height / 2, { steps: 8 });
        await page.mouse.up();

        await expect(counter(page)).toHaveText(`1 / ${PAGES}`);
        await page.locator('.lr-toolbar [data-reader-next]').click();
        await expect(counter(page)).toHaveText(`2 / ${PAGES}`);
        await expect(slider(page)).toHaveValue('2');
    });

    test('a press on the thumb that moves nothing does not freeze the counter', async ({ page }) => {
        await open(page);
        const box = await slider(page).boundingBox();
        await page.mouse.click(box.x + 11, box.y + box.height / 2);
        await page.waitForTimeout(50);

        await page.evaluate(() => document.querySelector('.lr-edge[data-reader-next]').click());

        await expect(counter(page)).toHaveText(`2 / ${PAGES}`);
    });

    test('arrow keys turn through the same path and Escape still leaves the book', async ({ page }) => {
        await open(page);
        await slider(page).focus();
        await page.keyboard.press('ArrowRight');

        await expect(image(page)).toHaveAttribute('src', /\/p\/2-/);
        await expect(counter(page)).toHaveText(`2 / ${PAGES}`);
        expect(await page.evaluate(() => window.__plays)).toBe(1);

        await page.keyboard.press('Escape');
        await page.waitForURL(`${ORIGIN}/book`);
    });

    test('the reader keys keep working after a drag on a spread', async ({ page }) => {
        await open(page, { width: 1280, height: 720 });
        await grabSlider(page, 0.3);
        await page.mouse.up();
        await expect(slider(page)).toBeFocused();
        await expect(counter(page)).toHaveText(/^\d+–\d+ \/ 20$/);
        const start = Number(await slider(page).inputValue());

        await page.keyboard.press('ArrowRight');
        await expect(slider(page)).toHaveValue(String(start + 2));
        await page.keyboard.press('PageDown');
        await expect(slider(page)).toHaveValue(String(start + 4));
        await page.keyboard.press('f');
        await expect.poll(() => page.evaluate(() => Boolean(document.fullscreenElement))).toBe(true);
    });

    test('a drag saves progress once', async ({ page }) => {
        const saved = [];
        page.on('request', (request) => request.url().endsWith('/api/progress') && saved.push(request.postDataJSON()));
        await open(page, { store: true });
        await grabSlider(page, 0.7);
        await page.waitForTimeout(800);
        expect(saved).toEqual([]);
        await page.mouse.up();
        const value = Number(await slider(page).inputValue());

        await page.waitForTimeout(900);
        expect(saved).toEqual([{ page: value }]);
    });

    test('a secondary button on the slider does not start a drag', async ({ page }) => {
        await open(page);
        await slider(page).dispatchEvent('pointerdown', { button: 2 });

        await page.evaluate(() => document.querySelector('.lr-edge[data-reader-next]').click());

        await expect(counter(page)).toHaveText(`2 / ${PAGES}`);
    });

    test('the track keeps an edge under forced colours', async ({ page }) => {
        await page.emulateMedia({ forcedColors: 'active' });
        await open(page);
        const box = await slider(page).boundingBox();
        const shot = (y) => page.screenshot({ clip: { x: box.x + box.width * 0.6, y, width: 30, height: 10 } });

        expect((await shot(box.y + box.height / 2 - 5)).equals(await shot(box.y))).toBe(false);
    });

    test('the slider cannot pass the guest bound', async ({ page }) => {
        await open(page, { bound: 3 });
        await expect(slider(page)).toHaveAttribute('max', '3');

        await grabSlider(page, 1);
        await page.mouse.up();

        await expect(counter(page)).toHaveText(`3 / ${PAGES}`);
        await slider(page).press('End');
        await expect(page.locator('[data-guest-gate]')).toBeHidden();
        await slider(page).press('ArrowRight');
        await expect(page.locator('[data-guest-gate]')).toBeVisible();
        await expect(counter(page)).toHaveText(`3 / ${PAGES}`);
        expect(requested.filter((number) => number > 3)).toEqual([]);
    });
});

test.describe('fullscreen controls', () => {
    const topbar = (page) => page.locator('.lr-topbar');
    const toolbar = (page) => page.locator('.lr-toolbar');
    const openFull = (page, options) => open(page, { clock: true, ...options });
    const goFullscreen = async (page) => {
        await page.locator('[data-reader-fullscreen]').click();
        await immersive(page);
        await page.mouse.move(500, 300);
    };
    const idle = (page) => page.clock.runFor(3200);

    test('the page stays clear of a toolbar whose padding changed after load', async ({ page }) => {
        await openFull(page);
        await page.evaluate(() => {
            const bar = document.querySelector('.lr-toolbar');
            bar.style.paddingBottom = '90px';
        });
        await goFullscreen(page);

        await expect.poll(() => page.evaluate(() => Number.parseFloat(getComputedStyle(document.querySelector('[data-reader-stage]')).marginBottom)
            - document.querySelector('.lr-toolbar').offsetHeight)).toBeGreaterThanOrEqual(0);
        const box = await image(page).boundingBox();
        const bar = await toolbar(page).boundingBox();
        expect(box.y + box.height).toBeLessThanOrEqual(bar.y);
    });

    test('bars hide after idle without moving the page, and return on pointer or key', async ({ page }) => {
        await openFull(page);
        await goFullscreen(page);
                const before = await image(page).boundingBox();
        const bar = await toolbar(page).boundingBox();
        expect(before.y + before.height).toBeLessThanOrEqual(bar.y);

        await idle(page);

        await expect(topbar(page)).toBeHidden();
        await expect(toolbar(page)).toBeHidden();
        expect(await image(page).boundingBox()).toEqual(before);

        await page.mouse.move(520, 320);
        await expect(toolbar(page)).toBeVisible({ timeout: 300 });
        await expect(topbar(page)).toBeVisible({ timeout: 300 });

        await idle(page);
        await expect(toolbar(page)).toBeHidden();
        await page.keyboard.press('ArrowRight');
        await expect(toolbar(page)).toBeVisible({ timeout: 300 });

        await idle(page);
        await expect(toolbar(page)).toBeHidden();
        await page.evaluate(() => document.exitFullscreen());
        await expect(toolbar(page)).toBeVisible();
        await idle(page);
        await expect(page.locator('.library-reader')).not.toHaveClass(/is-chrome-hidden/);
    });

    for (const [name, hold] of [
        ['a drawing tool is active', async (page) => page.locator('[data-reader-draw="pen"]').click()],
        ['the page list is open', async (page) => page.locator('[data-reader-filmstrip-toggle]').click()],
        ['the go-to dialog is open', async (page) => page.locator('[data-reader-goto-open]').click()],
        ['the pointer rests on a bar', async (page) => page.locator('.lr-brand').hover()],
        ['keyboard focus is in a bar', async (page) => {
            await page.locator('.lr-toolbar [data-reader-prev]').focus();
            await page.keyboard.press('Tab');
        }],
    ]) {
        test(`bars stay while ${name}`, async ({ page }) => {
            await openFull(page);
            await goFullscreen(page);
            await hold(page);
            if (name !== 'the pointer rests on a bar') await page.mouse.move(400, 250);

            await idle(page);

            await expect(page.locator('.library-reader')).not.toHaveClass(/is-chrome-hidden/);
        });
    }

    test('bars stay while the slider is being dragged away from them', async ({ page }) => {
        await openFull(page);
        await goFullscreen(page);
        await grabSlider(page, 0.5);
        await page.mouse.move(400, 250, { steps: 4 });

        await idle(page);

        await expect(page.locator('.library-reader')).not.toHaveClass(/is-chrome-hidden/);
        await page.mouse.up();
    });

    test('bars stay while the guest gate is raised', async ({ page }) => {
        await openFull(page, { bound: 3 });
        await goFullscreen(page);
        await page.keyboard.press('End');
        await page.keyboard.press('ArrowRight');
        await expect(page.locator('[data-guest-gate]')).toBeVisible();

        await idle(page);

        await expect(page.locator('.library-reader')).not.toHaveClass(/is-chrome-hidden/);
    });

    test('hiding has no transition under reduced motion', async ({ page }) => {
        await page.emulateMedia({ reducedMotion: 'reduce' });
        await openFull(page);
        await goFullscreen(page);
        await idle(page);

        await expect(toolbar(page)).toBeHidden();
        expect(await toolbar(page).evaluate((node) => getComputedStyle(node).transitionDuration)).toBe('0s');
    });

    test('a zoomed page scrolls above the toolbar and the drawing row stays under the top bar', async ({ page }) => {
        await openFull(page, { width: 600, height: 800 });
        await page.locator('[data-reader-more-toggle]').click();
        await page.locator('[data-reader-fullscreen]').click();
        await immersive(page);
        for (let i = 0; i < 4; i += 1) await page.locator('[data-reader-zoom-in]').click();

        const stage = await page.locator('[data-reader-stage]').boundingBox();
        const bar = await toolbar(page).boundingBox();
        const top = await topbar(page).boundingBox();
        const tools = await page.locator('.lr-draw-tools').boundingBox();
        expect(await page.locator('[data-reader-stage]').evaluate((node) => node.scrollWidth - node.clientWidth)).toBeGreaterThan(0);
        expect(stage.y + stage.height).toBeLessThanOrEqual(bar.y + 0.5);
        expect(tools.y).toBeGreaterThanOrEqual(top.y + top.height);
    });

    test('bars stay while the more panel is open', async ({ page }) => {
        await openFull(page, { width: 600, height: 800 });
        await page.locator('[data-reader-more-toggle]').click();
        await page.locator('[data-reader-fullscreen]').click();
        await immersive(page);
        await page.mouse.move(300, 200);

        await idle(page);

        await expect(page.locator('.library-reader')).not.toHaveClass(/is-chrome-hidden/);
    });

    test('a button activated without Tab or pointer keeps the bars', async ({ page }) => {
        await openFull(page);
        await page.mouse.move(500, 300);
        await page.locator('[data-reader-fullscreen]').focus();
        await page.keyboard.press('Enter');
        await immersive(page);

        await idle(page);

        await expect(page.locator('.library-reader')).not.toHaveClass(/is-chrome-hidden/);
    });

    test('enlarged text grows the header instead of spilling out of it', async ({ page }) => {
        await openFull(page);
        await page.addStyleTag({ content: 'html{font-size:32px}' });
        const top = await topbar(page).boundingBox();
        const line = await page.locator('.lr-context').boundingBox();
        expect(line.y + line.height).toBeLessThanOrEqual(top.y + top.height);

        await goFullscreen(page);
        await expect.poll(async () => (await page.locator('[data-reader-stage]').boundingBox()).y).toBeGreaterThanOrEqual(top.height - 0.5);
    });

    test.describe('on a touch device', () => {
        test.use({ hasTouch: true, isMobile: true });

        test('bars never hide', async ({ page }) => {
            await openFull(page, { width: 1024, height: 700 });
            await page.locator('[data-reader-fullscreen]').tap();
            await expect.poll(() => page.evaluate(() => Boolean(document.fullscreenElement))).toBe(true);
            expect(await page.evaluate(() => window.matchMedia('(pointer: coarse)').matches)).toBe(true);
            await page.touchscreen.tap(400, 250);

            await idle(page);

            await expect(page.locator('.library-reader')).not.toHaveClass(/is-chrome-hidden/);
        });
    });
});

test.describe('compact toolbar', () => {
    const toggle = (page) => page.locator('[data-reader-more-toggle]');
    const panel = (page) => page.locator('[data-reader-more]');

    test('the panel opens above the toolbar; Escape closes it, keeps the book and returns focus', async ({ page }) => {
        await open(page, { width: 360, height: 740 });
        await expect(page.locator('[data-reader-zoom-in]')).toBeHidden();

        await toggle(page).click();

        await expect(toggle(page)).toHaveAttribute('aria-expanded', 'true');
        const box = await panel(page).boundingBox();
        const bar = await page.locator('.lr-toolbar').boundingBox();
        expect(box.y + box.height).toBeLessThanOrEqual(bar.y);
        expect(box.x).toBeGreaterThanOrEqual(0);
        for (const button of await panel(page).locator('button').all()) {
            const size = await button.boundingBox();
            expect(Math.min(size.width, size.height)).toBeGreaterThanOrEqual(44);
        }

        await page.locator('[data-reader-zoom-in]').click();
        await expect(page.locator('[data-reader-zoom-readout]')).toHaveText('125%');
        await page.keyboard.press('Escape');

        await expect(toggle(page)).toHaveAttribute('aria-expanded', 'false');
        await expect(panel(page)).toBeHidden();
        await expect(toggle(page)).toBeFocused();
        expect(page.url()).toBe(`${ORIGIN}/read`);
    });

    test('a second press, an outside press and a wider viewport close the panel', async ({ page }) => {
        await open(page, { width: 360, height: 740 });

        await toggle(page).click();
        await toggle(page).click();
        await expect(panel(page)).toBeHidden();

        await toggle(page).click();
        await page.locator('.lr-title').click();
        await expect(toggle(page)).toHaveAttribute('aria-expanded', 'false');

        await toggle(page).click();
        await page.setViewportSize({ width: 800, height: 740 });
        await expect(toggle(page)).toHaveAttribute('aria-expanded', 'false');
        await expect(toggle(page)).toBeHidden();
        await expect(page.locator('[data-reader-zoom-in]')).toBeVisible();
    });

    test('opening the go-to dialog closes more, and opening more closes the page list', async ({ page }) => {
        await open(page, { width: 360, height: 740 });
        await page.locator('[data-reader-filmstrip-toggle]').click();
        await toggle(page).click();
        await expect(page.locator('[data-reader-filmstrip]')).toBeHidden();

        await page.locator('[data-reader-goto-open]').focus();
        await page.keyboard.press('Enter');

        await expect(page.locator('[data-reader-goto]')).toBeVisible();
        await expect(toggle(page)).toHaveAttribute('aria-expanded', 'false');
    });

    test('the close button never stands alone, at any width', async ({ page }) => {
        await open(page, { closeText: 'Schließen' });
        const sizes = [];
        for (let width = 320; width <= 900; width += 20) sizes.push([width, 800]);
        sizes.push([404, 800], [641, 800], [700, 800], [719, 800], [430, 800], [455, 800], [479, 800], [642, 800], [689, 800], [819, 800], [820, 800], [667, 375], [740, 360], [812, 375], [844, 390], [932, 430]);
        const lone = [];
        for (const [width, height] of sizes) {
            await page.setViewportSize({ width, height });
            const alone = await page.evaluate(() => {
                const middle = (node) => { const box = node.getBoundingClientRect(); return (box.top + box.bottom) / 2; };
                const close = document.querySelector('.lr-close');

                return ![...document.querySelectorAll('.lr-toolbar button, .lr-toolbar input')]
                    .some((node) => node.checkVisibility() && Math.abs(middle(node) - middle(close)) < 10);
            });
            if (alone) lone.push(`${width}x${height}`);
        }
        expect(lone).toEqual([]);
    });

    test('a short sideways phone drops the slider and keeps the close name', async ({ page }) => {
        for (const [width, height] of [[667, 375], [740, 360], [812, 375]]) {
            await open(page, { width, height });

            await expect(slider(page)).toBeHidden();
            expect((await page.locator('.lr-toolbar').boundingBox()).height).toBeLessThan(70);
            await expect(page.getByRole('link', { name: 'Close' })).toBeVisible();
            expect(await page.locator('.lr-close__text').evaluate((node) => getComputedStyle(node).display)).not.toBe('none');
        }
    });

    test('the toolbar stays on one row on a phone held sideways', async ({ page }) => {
        await open(page, { width: 844, height: 390 });

        expect((await page.locator('.lr-toolbar').boundingBox()).height).toBeLessThan(70);
    });

    const faults = () => {
        const reader = [...document.querySelectorAll('.library-reader button, .library-reader a, .library-reader input')];
        const open = (node) => Boolean(node.closest('.lr-more.is-open'));
        const nodes = reader.filter((node) => node.checkVisibility() && node.getBoundingClientRect().width > 1);
        const boxes = nodes.map((node) => [
            node.getAttribute('aria-label') || node.textContent.trim(),
            node,
            (node.matches('.lr-edge') ? node.querySelector('svg') : node).getBoundingClientRect(),
        ]);
        const stage = document.querySelector('.lr-stage').getBoundingClientRect();
        const found = [];
        boxes.forEach(([name, node, box], index) => {
            const frame = node.closest('.lr-draw-tools') ? stage : { left: 0, top: 0, right: innerWidth, bottom: innerHeight };
            if (box.left < frame.left - 0.5 || box.right > frame.right + 0.5 || box.top < frame.top - 0.5 || box.bottom > frame.bottom + 0.5) {
                found.push(`cut ${name}`);
            }
            boxes.slice(index + 1).forEach(([other, second, rect]) => {
                if (open(node) !== open(second) && !node.closest('.lr-toolbar') !== !second.closest('.lr-toolbar')) return;
                if (Math.min(box.right, rect.right) - Math.max(box.left, rect.left) > 0.5
                    && Math.min(box.bottom, rect.bottom) - Math.max(box.top, rect.top) > 0.5) {
                    found.push(`${name} over ${other}`);
                }
            });
        });
        if (document.documentElement.scrollWidth > innerWidth) found.push('page overflows');

        return found;
    };

    test('nothing is cut or covered, from 320 to 932 wide and on sideways phones', async ({ page }) => {
        await open(page, { closeText: 'Schließen' });
        const sizes = [];
        for (let width = 320; width <= 900; width += 20) sizes.push([width, 800]);
        sizes.push([320, 568], [360, 740], [412, 915], [641, 800], [768, 1024], [1280, 720], [568, 320], [667, 340], [740, 340], [667, 375], [740, 360], [812, 375], [844, 390], [932, 430]);
        const broken = [];
        for (const [width, height] of sizes) {
            await page.setViewportSize({ width, height });
            await page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))));
            const found = await page.evaluate(faults);
            if (found.length) broken.push(`${width}x${height}: ${found.slice(0, 4).join(', ')}`);
        }
        expect(broken).toEqual([]);
    });

    test('on a phone the drawing tools are centred and the colours stay together', async ({ page }) => {
        await open(page, { width: 360, height: 740 });
        const tools = await page.locator('.lr-draw-tools').boundingBox();
        const tops = await page.locator('.lr-colour').evaluateAll((nodes) => nodes.map((node) => node.getBoundingClientRect().top));

        expect(Math.abs(tools.x - (360 - tools.x - tools.width))).toBeLessThanOrEqual(1);
        expect(new Set(tops).size).toBe(1);
    });

    test('the open panel stays clear of the toolbar on the narrowest phone', async ({ page }) => {
        await open(page, { width: 320, height: 568 });
        await toggle(page).click();

        expect(await page.evaluate(faults)).toEqual([]);
        expect(await page.locator('.lr-toolbar').evaluate((bar) => new Set([...bar.querySelectorAll('button, a, input')]
            .filter((node) => node.checkVisibility() && !node.closest('.lr-more'))
            .map((node) => Math.round((node.getBoundingClientRect().top + node.getBoundingClientRect().bottom) / 20))).size)).toBeLessThanOrEqual(2);
    });
});

test('the pressed states, the current page and the confirm button are dark on blue', async ({ page }) => {
    await open(page);
    await page.locator('[data-reader-filmstrip-toggle]').click();
    await page.evaluate(() => document.querySelector('[data-reader-goto] button[type="submit"]').classList.add('lr-button', 'lr-button--primary'));
    const ratios = await page.evaluate(() => {
        const luminance = (colour) => colour.match(/\d+/g).slice(0, 3).map(Number)
            .map((value) => (value / 255 <= 0.04045 ? value / 255 / 12.92 : ((value / 255 + 0.055) / 1.055) ** 2.4))
            .reduce((total, value, index) => total + value * [0.2126, 0.7152, 0.0722][index], 0);
        const more = document.querySelector('[data-reader-more-toggle]');
        more.setAttribute('aria-expanded', 'true');

        return ['[data-reader-sound-toggle]', '[data-reader-more-toggle]', '.lr-thumb.is-current', '.lr-button--primary'].map((selector) => {
            const style = getComputedStyle(document.querySelector(selector));
            const [light, dark] = [luminance(style.color), luminance(style.backgroundColor)].sort((a, b) => b - a);

            return (light + 0.05) / (dark + 0.05);
        });
    });

    for (const ratio of ratios) expect(ratio).toBeGreaterThanOrEqual(4.5);
});

test('the page reserves no room for a bottom menu', async ({ page }) => {
    await open(page);

    expect(await page.evaluate(() => getComputedStyle(document.documentElement).getPropertyValue('--app-bottom-nav-height').trim())).toBe('0px');
});

test('the draw tools and the edge buttons still work', async ({ page }) => {
    await open(page);
    await page.locator('[data-reader-draw="pen"]').click();
    const ink = page.locator('[data-reader-ink]').first();
    const box = await ink.boundingBox();
    await page.mouse.move(box.x + box.width * 0.3, box.y + box.height * 0.3);
    await page.mouse.down();
    await page.mouse.move(box.x + box.width * 0.5, box.y + box.height * 0.5, { steps: 4 });
    await page.mouse.up();
    await expect(ink.locator('polyline')).toHaveCount(1);

    await page.locator('.lr-edge[data-reader-next]').click();
    await expect(counter(page)).toHaveText(`2 / ${PAGES}`);
    await page.locator('.lr-edge[data-reader-prev]').click();
    await expect(counter(page)).toHaveText(`1 / ${PAGES}`);
});

const visiblePage = (page) => page.evaluate(() => {
    const rects = [...document.querySelectorAll('[data-reader-page]')].filter((node) => !node.hidden).map((node) => node.getBoundingClientRect());
    const stage = document.querySelector('[data-reader-stage]').getBoundingClientRect();
    const tools = document.querySelector('.lr-draw-tools').getBoundingClientRect();

    return {
        left: Math.min(...rects.map((r) => r.left)), top: Math.min(...rects.map((r) => r.top)),
        right: Math.max(...rects.map((r) => r.right)), bottom: Math.max(...rects.map((r) => r.bottom)),
        stage: { left: stage.left, top: stage.top, right: stage.right, bottom: stage.bottom },
        tools: { left: tools.left, top: tools.top, right: tools.right, bottom: tools.bottom },
    };
});
const covered = ({ left, top, right, bottom, tools }) => Math.min(right, tools.right) - Math.max(left, tools.left) > 0.5
    && Math.min(bottom, tools.bottom) - Math.max(top, tools.top) > 0.5;

test('on narrow phones the drawing tools hide no part of the page', async ({ page }) => {
    await open(page, { width: 320, height: 568 });
    const hidden = [];
    for (const [width, height] of [[320, 568], [360, 560], [360, 600], [360, 640], [375, 553], [375, 667], [390, 664], [393, 660]]) {
        await page.setViewportSize({ width, height });
        await page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))));
        if (covered(await visiblePage(page))) hidden.push(`${width}x${height}`);
    }

    expect(hidden).toEqual([]);
});

for (const [width, height] of [[1280, 720], [768, 1024], [360, 640]]) {
    test(`every corner of an enlarged page can be reached at ${width}x${height}`, async ({ page }) => {
        await open(page, { width, height });
        for (const steps of [2, 1]) {
            for (let i = 0; i < steps; i += 1) await page.evaluate(() => document.querySelector('[data-reader-zoom-in]').click());
            const stage = page.locator('[data-reader-stage]');

            await stage.evaluate((node) => node.scrollTo(0, 0));
            const start = await visiblePage(page);
            expect(start.left).toBeGreaterThanOrEqual(start.stage.left - 0.5);
            expect(start.top).toBeGreaterThanOrEqual(start.stage.top - 0.5);
            expect(covered({ ...start, right: start.left + 2, bottom: start.top + 2 })).toBe(false);

            await stage.evaluate((node) => node.scrollTo(node.scrollWidth, node.scrollHeight));
            const end = await visiblePage(page);
            expect(end.right).toBeLessThanOrEqual(end.stage.right + 0.5);
            expect(end.bottom).toBeLessThanOrEqual(end.stage.bottom + 0.5);
        }
    });
}

for (const [name, show, button] of [
    ['the page list', async (page) => {
        await page.locator('[data-reader-filmstrip-toggle]').click();
        await page.locator('[data-reader-thumb="2"]').focus();
    }, '[data-reader-filmstrip-toggle]'],
    ['the go-to dialog', (page) => page.locator('[data-reader-goto-open]').click(), '[data-reader-goto-open]'],
]) {
    test(`Escape closes ${name} first and only then leaves the book`, async ({ page }) => {
        await open(page);
        await show(page);

        await page.keyboard.press('Escape');

        await expect(page.locator('[data-reader-filmstrip]')).toBeHidden();
        await expect(page.locator('[data-reader-goto]')).toBeHidden();
        await expect(page.locator(button)).toBeFocused();
        expect(page.url()).toBe(`${ORIGIN}/read`);
        await page.keyboard.press('Escape');
        await page.waitForURL(`${ORIGIN}/book`);
    });
}

test('opening the page list closes the more menu, by pointer and by key', async ({ page }) => {
    await open(page, { width: 360, height: 740 });
    const more = page.locator('[data-reader-more-toggle]');

    await more.click();
    await page.locator('[data-reader-filmstrip-toggle]').click();
    await expect(more).toHaveAttribute('aria-expanded', 'false');
    await page.locator('[data-reader-filmstrip-toggle]').click();

    await more.click();
    await page.keyboard.press('t');
    await expect(page.locator('[data-reader-filmstrip]')).toBeVisible();
    await expect(more).toHaveAttribute('aria-expanded', 'false');
});

test('up and down on the slider turn pairs, and Ctrl with an arrow moves nothing', async ({ page }) => {
    await open(page, { width: 1280, height: 720 });
    await slider(page).focus();

    await page.keyboard.press('ArrowUp');
    await expect(slider(page)).toHaveValue('3');
    await page.keyboard.press('ArrowUp');
    await expect(slider(page)).toHaveValue('5');
    await page.keyboard.press('ArrowDown');
    await expect(slider(page)).toHaveValue('3');
    for (const chord of ['Control+ArrowRight', 'Control+ArrowUp', 'Meta+ArrowRight']) await page.keyboard.press(chord);
    await expect(slider(page)).toHaveValue('3');
});

test('up on the slider invites a guest at the preview bound', async ({ page }) => {
    await open(page, { bound: 3 });
    await slider(page).press('End');

    await slider(page).press('ArrowUp');

    await expect(page.locator('[data-guest-gate]')).toBeVisible();
});

test('the close button never stands alone with two pages open, in three languages', async ({ page }) => {
    const lone = [];
    await open(page, { width: 900, pages: 2120 });
    await page.evaluate(() => {
            document.querySelector('[data-reader-spread-toggle]').getAttribute('aria-pressed') === 'true' || document.querySelector('[data-reader-spread-toggle]').click();
            const range = document.querySelector('[data-reader-range]');
            range.value = '1111';
        range.dispatchEvent(new Event('change'));
    });
    await expect(counter(page)).toHaveText('1111–1112 / 2120');
    for (const closeText of ['Yopish', 'Закрыть', 'Schließen']) {
        await page.locator('.lr-close__text').evaluate((node, text) => { node.textContent = text; }, closeText);
        for (let width = 480; width < 900; width += 10) {
            await page.setViewportSize({ width, height: 800 });
            const alone = await page.evaluate(() => {
                const middle = (node) => { const box = node.getBoundingClientRect(); return (box.top + box.bottom) / 2; };
                const close = document.querySelector('.lr-close');

                return ![...document.querySelectorAll('.lr-toolbar button, .lr-toolbar input')]
                    .some((node) => node.checkVisibility() && Math.abs(middle(node) - middle(close)) < 10);
            });
            if (alone) lone.push(`${closeText} ${width}`);
        }
    }

    expect(lone).toEqual([]);
});

test('with the notice up on a sideways phone the tools scroll to the first and the last', async ({ page }) => {
    await open(page, { width: 740, height: 360 });
    await page.locator('.library-reader').evaluate((node) => node.style.setProperty('--lr-consent-clearance', '120px'));
    const tools = page.locator('.lr-draw-tools');
    const inside = async (selector) => {
        const node = page.locator(selector);
        await node.scrollIntoViewIfNeeded();
        const [box, frame, stage] = await Promise.all([node.boundingBox(), tools.boundingBox(), page.locator('[data-reader-stage]').boundingBox()]);

        return box.y >= frame.y - 0.5 && box.y + box.height <= frame.y + frame.height + 0.5
            && frame.y >= stage.y - 0.5 && frame.y + frame.height <= stage.y + stage.height + 0.5;
    };

    expect(await tools.evaluate((node) => node.scrollHeight > node.clientHeight && getComputedStyle(node).overflowY === 'auto')).toBe(true);
    expect(await inside('[data-reader-draw="pen"]')).toBe(true);
    expect(await inside('[data-reader-clear]')).toBe(true);
    expect(await inside('[data-reader-colour="#111827"]')).toBe(true);
});

test('full-screen bars stay clear of two open pages and hiding them moves nothing', async ({ page }) => {
    await open(page, { width: 1280, height: 720, clock: true });
    await page.locator('[data-reader-fullscreen]').click();
    await immersive(page);
    await page.mouse.move(600, 300);
    await expect(page.locator('[data-reader-page="1"]')).toBeVisible();
    await page.clock.runFor(500);
    const before = await visiblePage(page);
    const bar = await page.locator('.lr-toolbar').boundingBox();
    const top = await page.locator('.lr-topbar').boundingBox();
    expect(before.top).toBeGreaterThanOrEqual(top.y + top.height);
    expect(before.bottom).toBeLessThanOrEqual(bar.y);

    await page.clock.runFor(3200);

    await expect(page.locator('.library-reader')).toHaveClass(/is-chrome-hidden/);
    expect(await visiblePage(page)).toEqual(before);
});

const textContrast = (locator) => locator.evaluate((node) => {
    const luminance = (colour) => colour.match(/[\d.]+/g).slice(0, 3).map((v) => v / 255)
        .map((v) => (v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4))
        .reduce((sum, v, i) => sum + v * [0.2126, 0.7152, 0.0722][i], 0);
    const style = getComputedStyle(node);
    if (!/^rgb\(/.test(style.backgroundColor)) return 0;
    const [light, dark] = [luminance(style.color), luminance(style.backgroundColor)].sort((a, b) => b - a);

    return (light + 0.05) / (dark + 0.05);
});

test('a slow page dims the old picture, says it is loading, and returns to full', async ({ page }) => {
    await open(page);
    let release;
    const held = new Promise((resolve) => { release = resolve; });
    await page.route(`${ORIGIN}/p/${PAGES}-*`, async (route) => {
        await held;
        await route.fulfill({ contentType: 'image/svg+xml', body: PAGE_IMAGE });
    });
    const text = page.locator('[data-reader-page="0"] [data-reader-state]');
    const live = page.locator('[data-reader-live]');
    await expect(text).toBeHidden();

    await page.keyboard.press('End');
    await page.waitForTimeout(600);

    await expect(image(page)).toHaveCSS('opacity', '0.25');
    await expect(text).toBeVisible();
    await expect(text).toHaveText('Loading');
    expect(await textContrast(text)).toBeGreaterThanOrEqual(4.5);
    await expect(live).toHaveText('Loading');

    release();

    await expect(image(page)).toHaveCSS('opacity', '1');
    await expect(text).toBeHidden();
});

test('a page that arrives quickly is never announced as loading', async ({ page }) => {
    await open(page);
    await page.locator('[data-reader-live]').evaluate((node) => {
        window.__said = [];
        new MutationObserver(() => window.__said.push(node.textContent)).observe(node, { childList: true, characterData: true, subtree: true });
    });

    await page.keyboard.press('ArrowRight');
    await page.waitForTimeout(900);

    expect(await page.evaluate(() => window.__said)).not.toContain('Loading');
    expect(await page.evaluate(() => window.__said.length)).toBeGreaterThan(0);
});

test('a failed page shows its message on a readable chip', async ({ page }) => {
    await open(page);
    await page.route(`${ORIGIN}/p/${PAGES}-*`, (route) => route.fulfill({ status: 500, body: '' }));

    await page.keyboard.press('End');

    const text = page.locator('[data-reader-page="0"] [data-reader-state]');
    await expect(text).toHaveText('Failed');
    expect(await textContrast(text)).toBeGreaterThanOrEqual(4.5);
});

test('on a tall phone the page sits in the middle, not at the foot', async ({ page }) => {
    await open(page, { width: 390, height: 844 });
    const { top, bottom, stage, tools } = await visiblePage(page);

    expect(Math.abs((top - tools.bottom) - (stage.bottom - bottom))).toBeLessThanOrEqual(24);
});
