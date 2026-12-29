import { existsSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { BUILD_DIR, ROOT, viteTags } from './support/play-page.mjs';

const ORIGIN = 'https://hub-filters.test';
const TYPES = { '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.png': 'image/png', '.webp': 'image/webp', '.woff2': 'font/woff2' };
const SHELL = JSON.parse(readFileSync(path.join(ROOT, 'tests/browser/support/game-hub-page.fixture.json'), 'utf8')).html;
const HEADERS = JSON.parse(readFileSync(path.join(ROOT, 'tests/browser/support/hub-filters.fixture.json'), 'utf8'));
const COUNT = { none: 0, one: 1, two: 2, all: 3 };

const pageOf = (locale, state) => SHELL
    .replace(HEADERS.uz.none, () => HEADERS[locale][state])
    .replace(/<!--vite:([^>]*)-->/g, (_, list) => viteTags(list.split(',')));

async function open(page, locale, state, theme = 'light') {
    await page.emulateMedia({ colorScheme: theme, reducedMotion: 'reduce' });
    await page.addInitScript((chosen) => {
        localStorage.setItem('edugames:cookie-consent', JSON.stringify({ version: '9999-12-31', analytics: false }));
        localStorage.setItem('edugames:theme', chosen);
    }, theme);
    await page.route('**/*', (route) => {
        const url = new URL(route.request().url());

        if (url.pathname.endsWith('/games/tug-of-war')) {
            return route.fulfill({ contentType: 'text/html', body: pageOf(locale, state) });
        }

        const file = url.pathname.startsWith('/build/')
            ? path.join(BUILD_DIR, url.pathname.slice('/build/'.length))
            : path.join(ROOT, 'public', url.pathname);

        return existsSync(file) && statSync(file).isFile()
            ? route.fulfill({ contentType: TYPES[path.extname(file)] || 'application/octet-stream', body: readFileSync(file) })
            : route.fulfill({ status: 404, body: '' });
    });
    await page.goto(`${ORIGIN}/${locale}/games/tug-of-war`);
    await page.waitForLoadState('networkidle');
}

const row = (page) => page.locator('[data-hub-filters-applied]');
const lists = (page) => page.locator('.dashboard-surface-header ul:visible');
const cardTop = (page) => page.locator('article').first().evaluate((node) => node.getBoundingClientRect().top + window.scrollY);

for (const width of [320, 390]) {
    for (const theme of ['light', 'dark']) {
        for (const locale of ['uz', 'de']) {
            test(`the closed filters say what is applied at ${width} in ${locale}, ${theme}`, async ({ page }) => {
                await page.setViewportSize({ width, height: 844 });
                await open(page, locale, 'none', theme);
                await expect(page.locator('[data-hub-filters-body]')).toBeHidden();
                await expect(page.locator('[data-hub-filters-count]')).toHaveCount(0);
                const top = await cardTop(page);

                for (const state of ['one', 'two', 'all']) {
                    await open(page, locale, state, theme);
                    const toggle = page.locator('[data-hub-filters-toggle]');
                    await expect(page.locator('[data-hub-filters-body]')).toBeHidden();
                    await expect(toggle.locator('[data-hub-filters-count]')).toHaveText(String(COUNT[state]));
                    await expect(row(page)).toBeVisible();
                    await expect(row(page).locator('li a')).toHaveCount(COUNT[state]);
                    await expect(lists(page)).toHaveCount(1);
                    expect(await cardTop(page) - top, `${state}: one row of chips at most`).toBeLessThanOrEqual(64);

                    for (const link of await row(page).locator('a').all()) {
                        await link.evaluate((node) => node.scrollIntoView({ block: 'nearest', inline: 'nearest' }));
                        await expect.poll(() => link.evaluate((node) => {
                            const box = node.getBoundingClientRect();
                            const area = node.closest('[data-hub-filters-applied]').getBoundingClientRect();

                            return { height: box.height, whole: box.left >= area.left - 1 && box.right <= area.right + 1 && box.right <= window.innerWidth };
                        })).toEqual({ height: 44, whole: true });
                    }

                    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBe(0);
                    await toggle.click();
                    await expect(page.locator('[data-hub-filters-body]')).toBeVisible();
                    await expect(row(page)).toBeHidden();
                    await expect(lists(page)).toHaveCount(1);
                }
            });
        }
    }
}

for (const width of [640, 768, 1440]) {
    test(`the open filters show the applied ones once at ${width}`, async ({ page }) => {
        await page.setViewportSize({ width, height: 900 });
        await open(page, 'de', 'all');
        await expect(page.locator('[data-hub-filters-body]')).toBeVisible();
        await expect(page.locator('[data-hub-filters-toggle]')).toBeHidden();
        await expect(row(page)).toBeHidden();
        await expect(lists(page)).toHaveCount(1);
        await expect(lists(page).locator('a')).toHaveCount(3);
    });
}

test('a chip takes its own filter away and keeps the others', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await open(page, 'uz', 'all');
    const ask = async (link) => {
        await expect(link).toHaveAttribute('href', /[?&]tab=/);
        const [request] = await Promise.all([page.waitForRequest((sent) => sent.isNavigationRequest()), link.click()]);

        return [...new URL(request.url()).searchParams.keys()].sort();
    };

    expect(await ask(row(page).locator('li a').nth(1))).toEqual(['grade', 'language', 'tab']);
    expect(await ask(row(page).locator('a').last())).toEqual(['tab']);
});

test.describe('without scripts', () => {
    test.use({ javaScriptEnabled: false, viewport: { width: 390, height: 844 } });

    test('the filters stand open and name the applied ones once', async ({ page }) => {
        await open(page, 'uz', 'all');
        await expect(page.locator('[data-hub-filters-body]')).toBeVisible();
        await expect(row(page)).toBeHidden();
        await expect(lists(page)).toHaveCount(1);
    });
});
