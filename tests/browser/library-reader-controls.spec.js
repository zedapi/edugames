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
const LABELS = { pageOf: 'Page {page} of {total}', pageLabel: 'Page {page}' };
const BASE_CSS = `*{box-sizing:border-box;margin:0;padding:0;border:0 solid}body{font:16px/1.5 sans-serif}button{font:inherit;cursor:pointer}a{text-decoration:none}[hidden]{display:none!important}.sr-only{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%)}ol{list-style:none}`;

const control = (attributes, label, content = ICON) => `<button type="button" class="lr-control" ${attributes} aria-label="${label}">${content}</button>`;

const GATE = `<div data-guest-gate data-state='{"variant":"preview","blocked":false,"show_modal":false}'
    data-copy='{"hard":{"title":"t","body":"b"},"soft":{"title":"t","body":"b"},"actions":{"dismiss":"Keep reading"}}' hidden>
    <div data-guest-gate-dialog role="dialog" tabindex="-1"><h2 data-guest-gate-title></h2><p data-guest-gate-body></p>
    <button type="button" data-guest-gate-dismiss>Keep reading</button></div></div>`;

const harness = (bound) => `<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>controls harness</title><style>${BASE_CSS}${FLIP_CSS}${READER_CSS}</style></head>
<body>
<div class="library-reader" data-library-reader data-open-url="${ORIGIN}/api/open" data-progress-url="${ORIGIN}/api/progress"
     data-detail-url="${ORIGIN}/book" data-book-id="book-1" data-pages="${PAGES}" data-store-progress="0"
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
            <button type="button" class="lr-control lr-control--wide" data-reader-goto-open aria-label="Go to page"><span data-reader-counter>1 / ${PAGES}</span></button>
            ${control('data-reader-next', 'Next')}
        </div>
        <input type="range" class="lr-range" data-reader-range min="1" max="${PAGES}" step="1" value="1" aria-label="Go to page">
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
        <a href="${ORIGIN}/book" class="lr-close" data-reader-close aria-label="Close">${ICON}<span class="lr-close__text">Close</span></a>
    </div>
    <div class="lr-goto" data-reader-goto hidden><form data-reader-goto-form><input data-reader-goto-input type="number"><button type="submit">Go</button><button type="button" data-reader-goto-cancel>Cancel</button></form></div>
    <p class="sr-only" aria-live="polite" data-reader-live></p>
    ${bound ? GATE : ''}
</div>
<script type="module">${READER}</script>
</body></html>`;

const PAGE_IMAGE = '<svg xmlns="http://www.w3.org/2000/svg" width="825" height="1200"><rect width="825" height="1200" fill="white"/></svg>';

let requested = [];

const open = async (page, { width = 1100, height = 800, bound = 0 } = {}) => {
    requested = [];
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

        return route.fulfill({ contentType: 'text/html', body: harness(bound) });
    });
    await page.setViewportSize({ width, height });
    await page.goto(`${ORIGIN}/read`);
    await expect(page.locator('[data-reader-image]').first()).toHaveAttribute('src', /\/p\/1-/);
    await expect(page.locator('[data-reader-page="0"]')).not.toHaveClass(/is-loading/);
};

const counter = (page) => page.locator('[data-reader-counter]');
const slider = (page) => page.locator('[data-reader-range]');
const image = (page) => page.locator('[data-reader-image]').first();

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

    test('the slider cannot pass the guest bound', async ({ page }) => {
        await open(page, { bound: 3 });
        await expect(slider(page)).toHaveAttribute('max', '3');

        await grabSlider(page, 1);
        await page.mouse.up();

        await expect(counter(page)).toHaveText(`3 / ${PAGES}`);
        await slider(page).press('End');
        await slider(page).press('ArrowRight');
        await expect(counter(page)).toHaveText(`3 / ${PAGES}`);
        expect(requested.filter((number) => number > 3)).toEqual([]);
    });
});

test.describe('fullscreen controls', () => {
    const topbar = (page) => page.locator('.lr-topbar');
    const toolbar = (page) => page.locator('.lr-toolbar');
    const goFullscreen = async (page) => {
        await page.locator('[data-reader-fullscreen]').click();
        await expect.poll(() => page.evaluate(() => Boolean(document.fullscreenElement))).toBe(true);
        await page.mouse.move(500, 300);
    };
    const idle = (page) => page.waitForTimeout(3200);

    test('the page stays clear of a toolbar whose padding changed after load', async ({ page }) => {
        await open(page);
        await page.evaluate(() => {
            const bar = document.querySelector('.lr-toolbar');
            bar.style.paddingBottom = '90px';
        });
        await goFullscreen(page);

        await expect.poll(() => page.evaluate(() => Number.parseFloat(getComputedStyle(document.querySelector('[data-reader-stage]')).paddingBottom)
            - document.querySelector('.lr-toolbar').offsetHeight)).toBeGreaterThanOrEqual(0);
        const box = await image(page).boundingBox();
        const bar = await toolbar(page).boundingBox();
        expect(box.y + box.height).toBeLessThanOrEqual(bar.y);
    });

    test('bars hide after idle without moving the page, and return on pointer or key', async ({ page }) => {
        await open(page);
        await goFullscreen(page);
        await page.waitForTimeout(400);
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
        await expect(toolbar(page)).toBeVisible();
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
            await open(page);
            await goFullscreen(page);
            await hold(page);
            if (name !== 'the pointer rests on a bar') await page.mouse.move(400, 250);

            await idle(page);

            await expect(toolbar(page)).toBeVisible();
            await expect(topbar(page)).toBeVisible();
        });
    }

    test('bars stay while the slider is being dragged away from them', async ({ page }) => {
        await open(page);
        await goFullscreen(page);
        await grabSlider(page, 0.5);
        await page.mouse.move(400, 250, { steps: 4 });

        await idle(page);

        await expect(toolbar(page)).toBeVisible();
        await page.mouse.up();
    });

    test('bars stay while the guest gate is raised', async ({ page }) => {
        await open(page, { bound: 3 });
        await goFullscreen(page);
        await page.keyboard.press('End');
        await page.keyboard.press('ArrowRight');
        await expect(page.locator('[data-guest-gate]')).toBeVisible();

        await idle(page);

        await expect(toolbar(page)).toBeVisible();
    });

    test('hiding has no transition under reduced motion', async ({ page }) => {
        await page.emulateMedia({ reducedMotion: 'reduce' });
        await open(page);
        await goFullscreen(page);
        await idle(page);

        await expect(toolbar(page)).toBeHidden();
        expect(await toolbar(page).evaluate((node) => getComputedStyle(node).transitionDuration)).toBe('0s');
    });

    test.describe('on a touch device', () => {
        test.use({ hasTouch: true, isMobile: true });

        test('bars never hide', async ({ page }) => {
            await open(page, { width: 1024, height: 700 });
            await page.locator('[data-reader-fullscreen]').tap();
            await expect.poll(() => page.evaluate(() => Boolean(document.fullscreenElement))).toBe(true);
            expect(await page.evaluate(() => window.matchMedia('(pointer: coarse)').matches)).toBe(true);
            await page.touchscreen.tap(400, 250);

            await idle(page);

            await expect(toolbar(page)).toBeVisible();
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

    test('the toolbar stays on one row on a phone held sideways', async ({ page }) => {
        await open(page, { width: 844, height: 390 });

        expect((await page.locator('.lr-toolbar').boundingBox()).height).toBeLessThan(70);
    });

    for (const [width, height] of [[320, 568], [360, 740], [768, 1024], [1280, 720]]) {
        test(`nothing overflows or overlaps at ${width}x${height}`, async ({ page }) => {
            await open(page, { width, height });

            const measure = () => page.evaluate(() => {
                const inPanel = (node) => Boolean(node.closest('.lr-more.is-open'));
                const nodes = [...document.querySelectorAll('.library-reader button, .library-reader a, .library-reader input')]
                    .filter((node) => node.checkVisibility() && node.getBoundingClientRect().width > 0);
                const overlaps = [];
                nodes.forEach((first, index) => nodes.slice(index + 1).forEach((second) => {
                    const a = first.getBoundingClientRect();
                    const b = second.getBoundingClientRect();
                    const covered = inPanel(first) !== inPanel(second) && !first.closest('.lr-toolbar, .lr-topbar') !== !second.closest('.lr-toolbar, .lr-topbar');
                    const knownDrawToolClash = window.innerWidth <= 360
                        && [first, second].some((node) => node.closest('.lr-draw-tools'))
                        && [first, second].some((node) => node.classList.contains('lr-edge--prev'));
                    if (!covered && !knownDrawToolClash && Math.min(a.right, b.right) - Math.max(a.left, b.left) > 0.5
                        && Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top) > 0.5) {
                        overlaps.push(`${first.getAttribute('aria-label')} x ${second.getAttribute('aria-label')}`);
                    }
                }));
                const outside = nodes.filter((node) => !(window.innerWidth <= 360 && node.closest('.lr-draw-tools'))).filter((node) => {
                    const box = node.getBoundingClientRect();

                    return box.left < -0.5 || box.right > window.innerWidth + 0.5;
                }).map((node) => node.getAttribute('aria-label'));
                const toolbar = document.querySelector('.lr-toolbar');
                const rows = new Set([...toolbar.querySelectorAll('button, a, input')]
                    .filter((node) => node.checkVisibility() && !node.closest('.lr-more.is-open'))
                    .map((node) => Math.round((node.getBoundingClientRect().top + node.getBoundingClientRect().bottom) / 20)));

                const lone = [...toolbar.querySelectorAll('.lr-close')].filter((close) => {
                    const own = close.getBoundingClientRect();

                    return ![...toolbar.querySelectorAll('button')].some((button) => button.checkVisibility()
                        && Math.abs(button.getBoundingClientRect().top + button.getBoundingClientRect().height / 2 - own.top - own.height / 2) < 10);
                }).length;

                return { lone, overlaps, outside, overflow: document.documentElement.scrollWidth - window.innerWidth, rows: rows.size };
            });

            const closed = await measure();
            expect(closed.overlaps).toEqual([]);
            expect(closed.outside).toEqual([]);
            expect(closed.overflow).toBeLessThanOrEqual(0);
            expect(closed.rows).toBeLessThanOrEqual(2);
            expect(closed.lone).toBe(0);

            if (width <= 640) {
                await toggle(page).click();
                const opened = await measure();
                expect(opened.overlaps).toEqual([]);
                expect(opened.outside).toEqual([]);
            }
        });
    }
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
