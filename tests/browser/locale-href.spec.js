import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const LOCALE_HREF_SCRIPT = path.resolve(HERE, '../../resources/js/lib/locale-href.js');

const ORIGIN = 'https://locale-harness.test';

const HARNESS_HTML = `<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>locale harness</title></head>
<body><script type="module" src="/boot.js"></script></body></html>`;

const BOOT_SCRIPT = `
import { localeHrefWithSearch } from '/locale-href.js';
window.localeHrefWithSearch = localeHrefWithSearch;
window.__ready = true;
`;

async function harness(page) {
    await page.route(`${ORIGIN}/locale-href.js`, (route) => route.fulfill({
        path: LOCALE_HREF_SCRIPT,
        contentType: 'text/javascript',
    }));
    await page.route(`${ORIGIN}/boot.js`, (route) => route.fulfill({
        body: BOOT_SCRIPT,
        contentType: 'text/javascript',
    }));
    await page.route(`${ORIGIN}/`, (route) => route.fulfill({
        body: HARNESS_HTML,
        contentType: 'text/html',
    }));

    await page.goto(`${ORIGIN}/`);
    await page.waitForFunction(() => window.__ready === true);
}

test('carries the live query onto the locale link instead of the one rendered at load', async ({ page }) => {
    await harness(page);

    const href = await page.evaluate(() => window.localeHrefWithSearch(
        'https://edugames.test/ru/pricing?for=team',
        '?for=personal',
        'https://edugames.test',
    ));

    expect(href).toBe('https://edugames.test/ru/pricing?for=personal');
});

test('drops a stale query when the live location has none', async ({ page }) => {
    await harness(page);

    const href = await page.evaluate(() => window.localeHrefWithSearch(
        'https://edugames.test/en/pricing?for=team',
        '',
        'https://edugames.test',
    ));

    expect(href).toBe('https://edugames.test/en/pricing');
});

test('keeps a relative link resolvable and leaves an unparsable one untouched', async ({ page }) => {
    await harness(page);

    const results = await page.evaluate(() => [
        window.localeHrefWithSearch('/de/pricing', '?for=team', 'https://edugames.test'),
        window.localeHrefWithSearch('', '?for=team', 'https://edugames.test'),
    ]);

    expect(results[0]).toBe('https://edugames.test/de/pricing?for=team');
    expect(results[1]).toBe('');
});
