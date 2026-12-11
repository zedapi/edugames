import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const READER = readFileSync(path.resolve(HERE, '../../resources/js/library-reader.js'), 'utf8');
const READER_CSS = readFileSync(path.resolve(HERE, '../../resources/css/library-reader.css'), 'utf8')
    .replace("@import '@openpageflip/core/styles.css';", '');
const GATE_MODULE = readFileSync(path.resolve(HERE, '../../resources/js/lib/guest-gate.js'), 'utf8');
const GATE_CSS = readFileSync(path.resolve(HERE, '../../resources/css/guest-gate.css'), 'utf8');
const TURN_MODULE = readFileSync(path.resolve(HERE, '../../resources/js/library-page-turn.js'), 'utf8')
    .replace("'@openpageflip/core'", "'/openpageflip.js'");
const FLIP_ENGINE = readFileSync(path.resolve(HERE, '../../node_modules/@openpageflip/core/dist/index.js'), 'utf8');
const ORIGIN = 'https://library-preview-harness.test';

const PAGES = 20;
const BOUND = 3;

const LABELS = {
    pageOf: '{page} / {total}',
    pageLabel: 'Page {page}',
    loading: 'Loading',
    pageFailed: 'Page failed',
    sessionFailed: 'Session failed',
    lockedPage: 'This page is outside the preview',
};

const GATE_COPY = {
    hard: { title: 'Create an account to keep reading', body: 'The preview ends at page 3.' },
    soft: { title: 'Create an account to keep reading', body: 'The preview ends at page 3.' },
    unbound: { title: 'Unbound', body: 'Unbound' },
    resets: 'Resets at :time',
};

const GATE_STATE = {
    variant: 'preview',
    blocked: false,
    show_modal: false,
    resets_at: null,
    google_url: `${ORIGIN}/auth/google`,
    register_url: `${ORIGIN}/register`,
    login_url: `${ORIGIN}/login`,
};

// The gate host as the Blade component renders it: always present, hidden, with the
// state and the copy as data attributes.
const GATE = `
<div data-guest-gate data-gate-theme="dark" data-state='${JSON.stringify(GATE_STATE)}'
     data-copy='${JSON.stringify(GATE_COPY)}' hidden class="guest-gate">
    <div data-guest-gate-dialog role="dialog" aria-modal="true" aria-labelledby="g-title" aria-describedby="g-body"
         tabindex="-1" class="guest-gate__dialog">
        <h2 id="g-title" data-guest-gate-title class="guest-gate__title">${GATE_COPY.hard.title}</h2>
        <p id="g-body" data-guest-gate-body class="guest-gate__body">${GATE_COPY.hard.body}</p>
        <p data-guest-gate-resets class="guest-gate__resets" hidden></p>
        <div class="guest-gate__actions">
            <a data-guest-gate-google data-guest-gate-initial-focus href="${GATE_STATE.google_url}"
               class="guest-gate__action guest-gate__action--google">Google</a>
            <a data-guest-gate-register href="${GATE_STATE.register_url}" class="guest-gate__action">Register</a>
            <a data-guest-gate-login href="${GATE_STATE.login_url}" class="guest-gate__action">Sign in</a>
            <button type="button" data-guest-gate-dismiss hidden class="guest-gate__action">Dismiss</button>
        </div>
    </div>
</div>`;

const PAGE = `<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>preview harness</title><style>${READER_CSS}</style><style>${GATE_CSS}</style></head>
<body>
<div class="library-reader" data-library-reader
     data-open-url="${ORIGIN}/api/open" data-progress-url="${ORIGIN}/api/progress"
     data-detail-url="${ORIGIN}/book" data-book-id="book-1" data-pages="${PAGES}" data-store-progress="0"
     data-preview-pages="${BOUND}" data-flip-sound="${ORIGIN}/page-flip.mp3">
    <script type="application/json" data-reader-labels>${JSON.stringify(LABELS)}</script>
    <main class="lr-stage" data-reader-stage data-guest-gate-seal>
        <button type="button" class="lr-edge lr-edge--prev" data-reader-prev aria-label="Previous">prev</button>
        <div class="lr-spread" data-reader-spread>
            <figure class="lr-page" data-reader-page="0">
                <img class="lr-page__image" data-reader-image alt="" role="img">
                <svg class="lr-ink" data-reader-ink viewBox="0 0 1000 1000" preserveAspectRatio="none"></svg>
                <span class="lr-page__state" data-reader-state aria-hidden="true"></span>
                <button type="button" data-reader-retry hidden>retry</button>
            </figure>
            <figure class="lr-page" data-reader-page="1" hidden>
                <img class="lr-page__image" data-reader-image alt="" role="img">
                <svg class="lr-ink" data-reader-ink viewBox="0 0 1000 1000" preserveAspectRatio="none"></svg>
                <span class="lr-page__state" data-reader-state aria-hidden="true"></span>
                <button type="button" data-reader-retry hidden>retry</button>
            </figure>
        </div>
        <button type="button" class="lr-edge lr-edge--next" data-reader-next aria-label="Next">next</button>
        <section class="lr-filmstrip" data-reader-filmstrip hidden><ol class="lr-filmstrip__track" data-reader-filmstrip-track></ol></section>
    </main>
    <div class="lr-toolbar" role="toolbar">
        <button type="button" class="lr-control" data-reader-goto-open aria-label="Go to page">
            <span data-reader-counter>1 / ${PAGES}</span>
        </button>
        <button type="button" class="lr-control" data-reader-next aria-label="Next">next</button>
        <button type="button" class="lr-control" data-reader-filmstrip-toggle aria-pressed="false">pages</button>
        <div class="lr-goto" data-reader-goto hidden>
            <form data-reader-goto-form><input data-reader-goto-input type="number" min="1" max="${PAGES}" value="1">
                <button type="submit">Go</button><button type="button" data-reader-goto-cancel>cancel</button></form>
        </div>
    </div>
    <p class="sr-only" aria-live="polite" data-reader-live></p>
    ${GATE}
</div>
<script type="module">${READER}</script>
</body></html>`;

const PAGE_IMAGE = Buffer.from('<svg xmlns="http://www.w3.org/2000/svg" width="825" height="1200"><rect width="825" height="1200" fill="white"/></svg>');

let requested = [];

test.beforeEach(async ({ page }) => {
    requested = [];

    await page.route(`${ORIGIN}/library-page-turn.js`, (route) => route.fulfill({ contentType: 'text/javascript', body: TURN_MODULE }));
    await page.route(`${ORIGIN}/openpageflip.js`, (route) => route.fulfill({ contentType: 'text/javascript', body: FLIP_ENGINE }));
    await page.route(`${ORIGIN}/lib/guest-gate.js`, (route) => route.fulfill({ contentType: 'text/javascript', body: GATE_MODULE }));
    // A browser cannot import CSS without a bundler; the real stylesheet is in the page.
    await page.route(`${ORIGIN}/css/guest-gate.css`, (route) => route.fulfill({ contentType: 'text/javascript', body: '' }));
    await page.route(`${ORIGIN}/page-flip.mp3`, (route) => route.fulfill({ contentType: 'audio/mpeg', body: Buffer.alloc(0) }));

    await page.route(`${ORIGIN}/api/open`, (route) => route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
            success: true,
            data: {
                pagesCount: PAGES,
                previewPages: BOUND,
                lastPage: null,
                scales: [1],
                pageUrlTemplate: `${ORIGIN}/p/{n}-{s}.png`,
                renewAfter: Math.floor(Date.now() / 1000) + 3600,
            },
        }),
    }));

    await page.route(`${ORIGIN}/p/*`, (route) => {
        requested.push(new URL(route.request().url()).pathname);

        return route.fulfill({ status: 200, contentType: 'image/svg+xml', body: PAGE_IMAGE });
    });

    await page.route(`${ORIGIN}/reader`, (route) => route.fulfill({ status: 200, contentType: 'text/html', body: PAGE }));

    await page.setViewportSize({ width: 820, height: 700 });
    await page.goto(`${ORIGIN}/reader`);
    await page.waitForFunction(() => (document.querySelector('[data-reader-counter]')?.textContent || '').includes('/'));
    await expect(page.locator('[data-reader-image]').first()).toHaveAttribute('src', /\/p\/1-/);
});

const above = () => requested.filter((p) => {
    const page = Number.parseInt(p.replace('/p/', '').split('-')[0], 10);

    return page > BOUND;
});

test('no page above the bound is ever requested, however the reader is driven', async ({ page }) => {
    const dismiss = async () => {
        if (await page.locator('[data-guest-gate]').isVisible()) {
            await page.keyboard.press('Escape');
            await expect(page.locator('[data-guest-gate]')).toBeHidden();
        }
    };

    // Paging forward to the bound and one past it. The modal is what the last click
    // reaches; it is dismissed so the next mechanism can be driven.
    for (let i = 0; i < BOUND; i += 1) {
        await page.locator('.lr-toolbar [data-reader-next]').click();
        await dismiss();
    }

    // The End key.
    await page.keyboard.press('End');
    await dismiss();

    // The go-to form. Asked for a page past the bound, the input's own `max` — which the
    // reader sets to the bound when the panel opens — fails constraint validation, so the
    // form never submits at all. That is a stronger stop than a clamp in the handler.
    await page.locator('[data-reader-goto-open]').click();
    await page.locator('[data-reader-goto-input]').fill('17');
    await page.locator('[data-reader-goto-input]').press('Enter');

    await expect(page.locator('[data-reader-goto]')).toBeVisible();
    await expect(page.locator('[data-reader-counter]')).toHaveText(`${BOUND} / ${PAGES}`);

    // Asked for a page inside the bound, it submits and closes.
    await page.locator('[data-reader-goto-input]').fill('2');
    await page.locator('[data-reader-goto-input]').press('Enter');

    await expect(page.locator('[data-reader-goto]')).toBeHidden();
    await expect(page.locator('[data-reader-counter]')).toHaveText(`2 / ${PAGES}`);

    // The filmstrip's locked thumb.
    await page.locator('[data-reader-filmstrip-toggle]').click();
    await page.locator('[data-reader-thumb="12"]').click();
    await dismiss();

    await expect.poll(() => above(), { timeout: 2000 }).toEqual([]);
    expect(requested.length).toBeGreaterThan(0);
});

test('the go-to input and the filmstrip carry the bound, not the book length', async ({ page }) => {
    await page.locator('[data-reader-goto-open]').click();

    await expect(page.locator('[data-reader-goto-input]')).toHaveAttribute('max', String(BOUND));

    await page.locator('[data-reader-goto-cancel]').click();
    await page.locator('[data-reader-filmstrip-toggle]').click();

    await expect(page.locator('[data-reader-thumb="3"]')).not.toHaveClass(/lr-thumb--locked/);
    await expect(page.locator('[data-reader-thumb="4"]')).toHaveClass(/lr-thumb--locked/);
    await expect(page.locator(`[data-reader-thumb="${PAGES}"]`)).toHaveClass(/lr-thumb--locked/);
    await expect(page.locator('[data-reader-thumb="4"]')).toHaveAttribute('aria-label', /outside the preview/);
});

test('the boundary blurs the last allowed page, seals the content and opens a styled dialog', async ({ page }) => {
    for (let i = 0; i < BOUND; i += 1) {
        await page.locator('.lr-toolbar [data-reader-next]').click();
    }

    const dialog = page.locator('[data-guest-gate-dialog]');

    await expect(page.locator('[data-guest-gate]')).toBeVisible();
    await expect(dialog).toHaveAttribute('role', 'dialog');
    await expect(dialog).toHaveAttribute('aria-modal', 'true');
    await expect(page.locator('.library-reader')).toHaveClass(/is-preview-boundary/);
    await expect(page.locator('[data-reader-counter]')).toHaveText(`${BOUND} / ${PAGES}`);

    // The blur is the boundary's presentation; the bytes were never fetched.
    const filter = await page.locator('[data-reader-image]').first().evaluate((node) => getComputedStyle(node).filter);

    expect(filter).toContain('blur');

    // The stage behind the dialog is inert, so a keyboard cannot reach the blurred page.
    await expect(page.locator('[data-reader-stage]')).toHaveAttribute('inert', '');

    // The dialog is actually styled: `guest-gate.css` reached the page rather than
    // shipping as an unstyled column.
    const position = await dialog.evaluate((node) => getComputedStyle(node).position);

    expect(position).not.toBe('static');

    // The return path travels as `?path=`, which `GuestGateController`'s allowlist has to
    // carry for `library.read`.
    await expect(page.locator('[data-guest-gate-register]')).toHaveAttribute('href', /\?path=/);

    await page.keyboard.press('Escape');

    await expect(page.locator('[data-guest-gate]')).toBeHidden();
    await expect(page.locator('[data-reader-stage]')).not.toHaveAttribute('inert', '');
    // Closing leaves the guest on the last allowed page with the blurred frame: the
    // boundary is not a dead end.
    await expect(page.locator('.library-reader')).toHaveClass(/is-preview-boundary/);
});

test('a stored page above the bound is clamped on reload', async ({ page }) => {
    await page.evaluate(() => window.sessionStorage.setItem('library.reader.book-1', '17'));
    await page.reload();

    await expect(page.locator('[data-reader-image]').first()).toHaveAttribute('src', new RegExp(`/p/${BOUND}-`));
    await expect.poll(() => above().length, { timeout: 2000 }).toBe(0);
});
