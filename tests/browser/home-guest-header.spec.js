import { existsSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { BUILD_DIR, ROOT, viteTags } from './support/play-page.mjs';

// The guest header carries the sign-in label, the widest string in the utility row. At 360px
// in Spanish it squeezed the burger, mark and search icon out of their track, so the row is
// measured in every locale at every width below the xl boundary the header layout owns. The
// signed-in row adds the notification bell, which made it 42px wider and overflowed 320px, so
// both roles are measured, and in both schemes, because the band and its edge are per-scheme.
const ORIGIN = 'https://home-guest-header.test';
const LOCALES = ['en', 'uz', 'ru', 'de', 'es'];
const WIDTHS = [320, 360, 375, 390, 425, 640, 768, 1024, 1279];
const ROLES = ['headers', 'signedIn'];
const TYPES = { '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.png': 'image/png', '.webp': 'image/webp', '.woff2': 'font/woff2' };

const fixture = JSON.parse(readFileSync(path.join(ROOT, 'tests/browser/support/home-guest-header.fixture.json'), 'utf8'));

const document = (role, locale) => [
    '<!DOCTYPE html>',
    `<html lang="${locale}" class="min-h-screen">`,
    '<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">',
    viteTags(fixture.entries),
    '</head>',
    // The shipped page boots the sidebar store and the chrome metrics from its own body, and
    // without them the theme control collapses to zero width and the row measures 46px narrow.
    '<body x-data="{ loaded: true }" x-init="$store.sidebar.init(); window.__syncAppChromeMetrics?.();">',
    fixture[role][locale],
    '</body></html>',
].join('\n');

test.beforeEach(async ({ context }) => {
    await context.route('**/*', (route) => {
        const url = new URL(route.request().url());

        if (url.origin !== ORIGIN) {
            return route.abort();
        }

        if (url.pathname.startsWith('/api/') || url.pathname.includes('/search')) {
            return route.fulfill({ status: 200, contentType: 'application/json', body: '{"data":[],"groups":[],"results":[]}' });
        }

        const route_ = /^\/(headers|signedIn)\/(\w\w)$/.exec(url.pathname);

        if (route_ && fixture[route_[1]][route_[2]]) {
            return route.fulfill({ status: 200, contentType: 'text/html', body: document(route_[1], route_[2]) });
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

for (const scheme of ['light', 'dark']) {
    test(`the header fits every locale and both roles at every width it lays out itself in ${scheme}`, async ({ page }) => {
        const offenders = [];

        // app.js rewrites the theme from this record on boot, so a .dark class set on the
        // document would be removed again before the first measurement.
        await page.addInitScript((value) => {
            try {
                window.localStorage.setItem('edugames:theme', value);
            } catch {
                // a storage-less context measures the light scheme, which the other case covers
            }
        }, scheme);

        for (const role of ROLES) {
            for (const locale of LOCALES) {
                for (const width of WIDTHS) {
                    await page.setViewportSize({ width, height: 800 });
                    await page.goto(`${ORIGIN}/${role}/${locale}`, { waitUntil: 'load' });

                    const measured = await page.evaluate(() => {
                        const overflow = (selector) => {
                            const element = document.querySelector(selector);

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
                            offenders.push(`${scheme} ${role} ${locale} @ ${width}px: ${part} overflows by ${value}px`);
                        }
                    }
                }
            }
        }

        expect(offenders).toEqual([]);
    });
}

// The border lived on the inner row this layout removed, so below xl the sticky band stood
// against the page at 1.08:1 in light and 1.07:1 in dark, with no edge of its own.
for (const [scheme, expected] of [['light', 'rgb(228, 231, 236)'], ['dark', 'rgb(29, 41, 57)']]) {
    test(`the header keeps an edge against the page below xl in ${scheme}`, async ({ page }) => {
        await page.addInitScript((value) => {
            try {
                window.localStorage.setItem('edugames:theme', value);
            } catch {
                // see above
            }
        }, scheme);

        const readings = [];

        for (const width of [320, 390, 768, 1024, 1279]) {
            await page.setViewportSize({ width, height: 800 });
            await page.goto(`${ORIGIN}/signedIn/uz`, { waitUntil: 'load' });

            readings.push(await page.evaluate(() => {
                const style = window.getComputedStyle(document.querySelector('.app-header'));

                return `${style.borderBottomWidth} ${style.borderBottomColor}`;
            }));
        }

        expect(readings).toEqual(Array(5).fill(`1px ${expected}`));
    });
}

// The field used to render full-bleed inside the removed sheet, so a CSS band pinned the panel
// to the viewport below xl. With the field inline the band left the panel 300px left of it.
test('the search panel hangs from its own field below xl', async ({ page }) => {
    const readings = [];

    for (const width of [768, 1024, 1279, 1366]) {
        await page.setViewportSize({ width, height: 900 });
        await page.goto(`${ORIGIN}/signedIn/uz`, { waitUntil: 'load' });

        const input = page.locator('.header-global-search__input').first();
        await input.click();
        await input.fill('mat');
        await expect(page.locator('.header-global-search__panel')).toBeVisible();

        readings.push(await page.evaluate(() => {
            const field = document.querySelector('.header-global-search__input').getBoundingClientRect();
            const panel = document.querySelector('.header-global-search__panel').getBoundingClientRect();

            return `${Math.round(panel.left - field.left)}/${Math.round(panel.right - field.right)}`;
        }));
    }

    expect(readings).toEqual(['0/0', '0/0', '0/0', '0/0']);
});

test('every utility control is in the header itself, not behind a toggle', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 800 });
    await page.goto(`${ORIGIN}/headers/uz`, { waitUntil: 'load' });

    // The three-dot application menu is what hid these controls; a page that still renders it
    // would pass a visibility check while the controls sit one tap away again.
    await expect(page.locator('[aria-controls="app-header-utility-menu"]')).toHaveCount(0);

    const actions = page.locator('.app-header__utility-actions');
    await expect(actions).toBeVisible();
    await expect(actions.locator('a, button')).not.toHaveCount(0);

    await expect(page.locator('.app-header__search-link')).toBeVisible();
    await expect(page.locator('.app-header__logo img:visible')).toHaveCount(1);
});
