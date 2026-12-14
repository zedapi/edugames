import { readFileSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { BUILD_DIR, ROOT } from './support/play-page.mjs';

const manifest = JSON.parse(readFileSync(path.join(BUILD_DIR, 'manifest.json'), 'utf8'));
const appCss = manifest['resources/css/app.css'].file;
const libraryCss = manifest['resources/css/library.css'].file;

// O-380 asks for three cards per row on a notebook. The one spec that already
// touches this page overrides .library-grid in its own harness, so it cannot
// see the shipped rule; this one loads the built stylesheets instead.
const page_html = (cards) => `<!doctype html><html lang="uz"><head><meta charset="utf-8">
<link rel="stylesheet" href="/build/${appCss}">
<link rel="stylesheet" href="/build/${libraryCss}">
</head><body><div class="library-grid">${
    Array.from({ length: cards }, (_, i) => `<article class="library-card"><div class="library-card__cover"></div><div class="library-card__body"><h3 class="library-card__title">Kitob ${i + 1}</h3></div></article>`).join('')
}</div></body></html>`;

const serve = (route) => {
    const url = new URL(route.request().url());

    if (url.pathname === '/') {
        return route.fulfill({ status: 200, contentType: 'text/html', body: page_html(6) });
    }

    if (url.pathname.startsWith('/build/')) {
        return route.fulfill({
            status: 200,
            contentType: 'text/css',
            body: readFileSync(path.join(BUILD_DIR, url.pathname.slice('/build/'.length)), 'utf8'),
        });
    }

    return route.fulfill({ status: 404, body: '' });
};

const columnsInFirstRow = () => {
    const cards = [...document.querySelectorAll('.library-card')];
    const first = cards[0].getBoundingClientRect().top;

    return cards.filter((card) => Math.abs(card.getBoundingClientRect().top - first) < 1).length;
};

for (const [width, expected] of [[390, 1], [768, 1], [1024, 2], [1280, 3], [1440, 3], [1920, 3], [2000, 4]]) {
    test(`the library grid puts ${expected} card(s) in a row at ${width}`, async ({ page }) => {
        await page.setViewportSize({ width, height: 900 });
        await page.route('**/*', serve);
        await page.goto('https://library-grid.test/');
        await expect(page.locator('.library-card').first()).toBeVisible();

        expect(await page.evaluate(columnsInFirstRow)).toBe(expected);
    });
}
