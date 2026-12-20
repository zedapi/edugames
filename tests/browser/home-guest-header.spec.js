import { existsSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { BUILD_DIR, ROOT, viteTags } from './support/play-page.mjs';

// The guest header carries the sign-in label, the widest string in the utility row. At 360px
// in Spanish it squeezed the burger, mark and search icon out of their track, so the row is
// measured in every locale at every width below the xl boundary the header layout owns.
const ORIGIN = 'https://home-guest-header.test';
const LOCALES = ['en', 'uz', 'ru', 'de', 'es'];
const WIDTHS = [360, 375, 390, 425, 640, 768, 1024, 1279];
const TYPES = { '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.png': 'image/png', '.webp': 'image/webp', '.woff2': 'font/woff2' };

const fixture = JSON.parse(readFileSync(path.join(ROOT, 'tests/browser/support/home-guest-header.fixture.json'), 'utf8'));

const document = (locale) => [
    '<!DOCTYPE html>',
    `<html lang="${locale}" class="min-h-screen">`,
    '<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">',
    viteTags(fixture.entries),
    '</head>',
    // The shipped page boots the sidebar store and the chrome metrics from its own body, and
    // without them the theme control collapses to zero width and the row measures 46px narrow.
    '<body x-data="{ loaded: true }" x-init="$store.sidebar.init(); window.__syncAppChromeMetrics?.();">',
    fixture.headers[locale],
    '</body></html>',
].join('\n');

test.beforeEach(async ({ context }) => {
    await context.route('**/*', (route) => {
        const url = new URL(route.request().url());

        if (url.origin !== ORIGIN) {
            return route.abort();
        }

        const locale = url.pathname.replace('/', '');

        if (fixture.headers[locale]) {
            return route.fulfill({ status: 200, contentType: 'text/html', body: document(locale) });
        }

        const file = url.pathname.startsWith('/build/')
            ? path.join(BUILD_DIR, url.pathname.slice('/build/'.length))
            : path.join(ROOT, 'public', url.pathname);

        if (existsSync(file) && statSync(file).isFile()) {
            return route.fulfill({ status: 200, contentType: TYPES[path.extname(file)] || 'application/octet-stream', body: readFileSync(file) });
        }

        return route.fulfill({ status: 404, body: '' });
    });
});

test('the guest header fits every locale at every width it lays out itself', async ({ page }) => {
    const offenders = [];

    for (const locale of LOCALES) {
        for (const width of WIDTHS) {
            await page.setViewportSize({ width, height: 800 });
            await page.goto(`${ORIGIN}/${locale}`, { waitUntil: 'load' });

            const measured = await page.evaluate(() => {
                const overflow = (selector) => {
                    const element= document.querySelector(selector);

                    return element ? element.scrollWidth - element.clientWidth : null;
                };

                return {
                    inner: overflow('.app-header__inner'),
                    main: overflow('.app-header__main'),
                    actions: overflow('.app-header__utility-actions'),
                    page: window.document.documentElement.scrollWidth - window.document.documentElement.clientWidth,
                };
            });

            for (const [part, value] of Object.entries(measured)) {
                if (value === null || value > 1) {
                    offenders.push(`${locale} @ ${width}px: ${part} overflows by ${value}px`);
                }
            }
        }
    }

    expect(offenders).toEqual([]);
});

test('every utility control is in the header itself, not behind a toggle', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 800 });
    await page.goto(`${ORIGIN}/uz`, { waitUntil: 'load' });

    // The three-dot application menu is what hid these controls; a page that still renders it
    // would pass a visibility check while the controls sit one tap away again.
    await expect(page.locator('[aria-controls="app-header-utility-menu"]')).toHaveCount(0);

    const actions = page.locator('.app-header__utility-actions');
    await expect(actions).toBeVisible();
    await expect(actions.locator('a, button')).not.toHaveCount(0);

    await expect(page.locator('.app-header__search-link')).toBeVisible();
    await expect(page.locator('.app-header__logo img:visible')).toHaveCount(1);
});
