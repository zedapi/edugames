import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const READER = readFileSync(path.resolve(HERE, '../../resources/js/library-reader.js'), 'utf8');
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
<html lang="en"><head><meta charset="utf-8"><title>reader harness</title></head>
<body>
<div class="library-reader" data-library-reader
     data-open-url="${ORIGIN}/api/open" data-progress-url="${ORIGIN}/api/progress"
     data-detail-url="${ORIGIN}/book" data-book-id="book-1" data-pages="20" data-store-progress="1">
    <script type="application/json" data-reader-labels>${JSON.stringify(LABELS)}</script>
    <main class="lr-stage" data-reader-stage>
        <button type="button" class="lr-edge" data-reader-prev aria-label="Previous">${ICON}</button>
        <div class="lr-spread" data-reader-spread>
            <figure class="lr-page" data-reader-page="0">
                <img class="lr-page__image" data-reader-image alt="" role="img">
                <span class="lr-page__state" data-reader-state aria-hidden="true"></span>
                <button type="button" data-reader-retry hidden>${ICON}</button>
            </figure>
            <figure class="lr-page" data-reader-page="1" hidden>
                <img class="lr-page__image" data-reader-image alt="" role="img">
                <span class="lr-page__state" data-reader-state aria-hidden="true"></span>
                <button type="button" data-reader-retry hidden>${ICON}</button>
            </figure>
        </div>
        <button type="button" class="lr-edge" data-reader-next aria-label="Next">${ICON}</button>
    </main>
    <section class="lr-filmstrip" data-reader-filmstrip hidden><ol data-reader-filmstrip-track></ol></section>
    <div class="lr-toolbar" role="toolbar">
        <button type="button" class="lr-control" data-reader-prev aria-label="Previous">${ICON}</button>
        <button type="button" class="lr-control" data-reader-goto-open aria-label="Go to page">
            <span data-reader-counter>1 / 20</span>
        </button>
        <button type="button" class="lr-control" data-reader-next aria-label="Next">${ICON}</button>
        <button type="button" class="lr-control" data-reader-filmstrip-toggle aria-pressed="false">${ICON}</button>
        <form data-reader-goto-form hidden><input data-reader-goto-input type="number" value="1">
            <button type="submit">Go</button><button type="button" data-reader-goto-cancel>${ICON}</button></form>
    </div>
</div>
<script type="module">${READER}</script>
</body></html>`;

const PIXEL = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
    'base64',
);

test.beforeEach(async ({ page }) => {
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
    await page.route(`${ORIGIN}/p/*`, (route) => route.fulfill({ status: 200, contentType: 'image/png', body: PIXEL }));
    await page.route(`${ORIGIN}/read`, (route) => route.fulfill({ status: 200, contentType: 'text/html', body: PAGE }));

    await page.setViewportSize({ width: 820, height: 700 });
    await page.goto(`${ORIGIN}/read`);
    await page.waitForFunction(() => (document.querySelector('[data-reader-counter]')?.textContent || '').includes('/'));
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
