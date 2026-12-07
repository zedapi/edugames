import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const VIEW = readFileSync(path.resolve(HERE, '../../resources/views/pages/library/index.blade.php'), 'utf8');
const CSS = readFileSync(path.resolve(HERE, '../../resources/css/library.css'), 'utf8');
const ORIGIN = 'https://library-filters-harness.test';

const VIEWPORT = { width: 390, height: 844 };

// The page ships its collapse inline so the block is hidden before the first paint. The
// harness runs that same script rather than a copy of it: an edit that drops it fails here.
const collapseScript = () => {
    const match = VIEW.match(/<script nonce="\{\{ \$cspNonce \}\}">([\s\S]*?)<\/script>/);

    if (!match) {
        throw new Error('the catalogue no longer ships the filter collapse script');
    }

    return match[1];
};

// The markup below is a copy, so it would keep passing after the shipped button was
// deleted. Every hook the script and the CSS select on is read back out of the blade.
const requireShippedMarkup = () => {
    const hooks = [
        'class="library-filters__toggle"',
        'data-library-filters-toggle',
        'aria-expanded="true"',
        'aria-controls="library-filters-body"',
        'class="library-filters__body"',
        'id="library-filters-body"',
        'data-library-filters-body',
    ];

    const missing = hooks.filter((hook) => !VIEW.includes(hook));

    if (missing.length > 0) {
        throw new Error(`the catalogue no longer ships: ${missing.join(', ')}`);
    }
};

const page = (extra = '') => (requireShippedMarkup(), `<!doctype html>
<html lang="uz"><head><meta charset="utf-8"><title>library filters harness</title>
<style>${CSS}</style>
<style>body{margin:0} .library-grid{display:grid;gap:.75rem} .library-card{height:150px;border:1px solid #ccc}</style>
</head>
<body>
<h1>Kutubxona</h1>
<form class="library-filters">
    <button type="button" class="library-filters__toggle" data-library-filters-toggle
        aria-expanded="true" aria-controls="library-filters-body">
        <span class="library-filters__toggle-label">Filtrlar</span>
        <svg class="library-filters__toggle-chevron" width="16" height="16" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg>
    </button>
    <div class="library-filters__body" id="library-filters-body" data-library-filters-body>
        <div class="library-filters__grid">
            ${['grade', 'subject', 'type', 'language', 'q', 'sort'].map((name) => `
            <label class="library-field"><span class="library-field__label">${name}</span>
            <select name="${name}" class="library-field__control"><option>all</option></select></label>`).join('')}
        </div>
        <div class="library-filters__actions">
            <button type="submit" class="library-button">Qo'llash</button>
            <a href="/reset" class="library-button">Tozalash</a>
        </div>
    </div>
</form>
<div class="library-grid">
    <article class="library-card" data-first-card>Birinchi kitob</article>
    <article class="library-card">Ikkinchi kitob</article>
</div>
${extra}
<script>${collapseScript()}</script>
</body></html>`);

test.beforeEach(async ({ page: p }) => {
    await p.route(`${ORIGIN}/library`, (route) => route.fulfill({ status: 200, contentType: 'text/html', body: page() }));
});

test('a phone meets a book, not six filters', async ({ page: p }) => {
    await p.setViewportSize(VIEWPORT);
    await p.goto(`${ORIGIN}/library`);

    await expect(p.locator('[data-library-filters-body]')).toBeHidden();
    await expect(p.locator('[data-library-filters-toggle]')).toHaveAttribute('aria-expanded', 'false');

    // Staging measured the first card at y=324 on this viewport. A bound of one whole
    // screen passes a card that sits one pixel above the fold, so bound it at the
    // headroom that was measured and assert the card ends above the fold too.
    const card = await p.locator('[data-first-card]').boundingBox();
    expect(card.y).toBeLessThan(VIEWPORT.height / 2);
    expect(card.y + card.height).toBeLessThanOrEqual(VIEWPORT.height);
});

test('the toggle opens the block and says so', async ({ page: p }) => {
    await p.setViewportSize(VIEWPORT);
    await p.goto(`${ORIGIN}/library`);

    await p.locator('[data-library-filters-toggle]').click();

    await expect(p.locator('[data-library-filters-body]')).toBeVisible();
    await expect(p.locator('[data-library-filters-toggle]')).toHaveAttribute('aria-expanded', 'true');
    await expect(p.locator('select[name="grade"]')).toBeVisible();

    await p.locator('[data-library-filters-toggle]').click();

    await expect(p.locator('[data-library-filters-body]')).toBeHidden();
});

test('from 640px the filters are open and the toggle is gone', async ({ page: p }) => {
    await p.setViewportSize({ width: 1280, height: 800 });
    await p.goto(`${ORIGIN}/library`);

    await expect(p.locator('[data-library-filters-body]')).toBeVisible();
    await expect(p.locator('[data-library-filters-toggle]')).toBeHidden();
    await expect(p.locator('select[name="sort"]')).toBeVisible();
});

test('widening the viewport opens the block the phone had closed', async ({ page: p }) => {
    await p.setViewportSize(VIEWPORT);
    await p.goto(`${ORIGIN}/library`);
    await expect(p.locator('[data-library-filters-body]')).toBeHidden();

    await p.setViewportSize({ width: 1280, height: 800 });

    await expect(p.locator('[data-library-filters-body]')).toBeVisible();
});
