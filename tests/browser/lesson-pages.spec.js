import { existsSync, readFileSync, readdirSync, statSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { BUILD_DIR, ROOT, viteTags } from './support/play-page.mjs';

const ORIGIN = 'https://lesson-pages.test';
const TYPES = { '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.png': 'image/png', '.webp': 'image/webp', '.woff2': 'font/woff2' };
const PICTURES = path.join(ROOT, 'public/images/lessons');
const KB = 1024;
const WIDTHS = [320, 360, 390, 480, 639, 640, 768, 900, 1023, 1024, 1180, 1279, 1280, 1360, 1440, 1920];

const fixture = JSON.parse(readFileSync(path.join(ROOT, 'tests/browser/support/lesson-pages.fixture.json'), 'utf8'));
const CONSENT_VERSION = /var consentVersion = "([^"]+)"/.exec(fixture.frame)[1];

const pageOf = (key) => [
    '<!DOCTYPE html><html lang="uz" class="h-full"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">',
    viteTags(fixture.entries),
    fixture.scene,
    '</head><body class="h-full">',
    fixture.frame.replace('__PAGE__', () => fixture.pages[key]),
    '</body></html>',
].join('\n');

async function open(page, key, { loaded = [], theme = 'light' } = {}) {
    await page.emulateMedia({ colorScheme: theme, reducedMotion: 'reduce' });
    await page.addInitScript(([version, chosen]) => {
        localStorage.setItem('edugames:cookie-consent', JSON.stringify({ version, analytics: false }));
        localStorage.setItem('edugames:theme', chosen);
    }, [CONSENT_VERSION, theme]);
    await page.route('**/*', (route) => {
        const url = new URL(route.request().url());

        if (url.origin !== ORIGIN) {
            return route.abort();
        }

        if (fixture.pages[url.pathname.slice(1)]) {
            return route.fulfill({ contentType: 'text/html', body: pageOf(url.pathname.slice(1)) });
        }

        const file = url.pathname.startsWith('/build/')
            ? path.join(BUILD_DIR, url.pathname.slice('/build/'.length))
            : path.join(ROOT, 'public', url.pathname);

        if (!existsSync(file) || !statSync(file).isFile()) {
            return route.fulfill({ status: 404, body: '' });
        }

        const body = readFileSync(file);

        if (url.pathname.startsWith('/images/lessons/')) {
            loaded.push([url.pathname, body.length]);
        }

        return route.fulfill({ contentType: TYPES[path.extname(file)] || 'application/octet-stream', body });
    });
    await page.goto(`${ORIGIN}/${key}`);
    await page.waitForLoadState('networkidle');
}

const overflow = (page) => page.evaluate(() => {
    const main = document.querySelector('.app-shell-main');
    const lessons = document.querySelector('.lessons-page');
    const strips = [...lessons.querySelectorAll('.lessons-choices, .lessons-slides')];
    const edge = main.getBoundingClientRect().right;

    return {
        page: document.documentElement.scrollWidth - document.documentElement.clientWidth,
        main: main.scrollWidth - main.clientWidth,
        beyond: [...lessons.querySelectorAll('*')]
            .filter((node) => !strips.some((strip) => strip.contains(node)) && node.getBoundingClientRect().right > edge + 1)
            .map((node) => node.className || node.tagName),
        cut: [...lessons.querySelectorAll('.lessons-lead__topic, .lessons-card__topic, .lessons-cover__topic, .lessons-button')]
            .filter((node) => node.scrollWidth > node.clientWidth + 1 || node.scrollHeight > node.clientHeight + 2)
            .map((node) => node.textContent.trim()),
        covered: [...lessons.querySelectorAll('.lessons-lead, .lessons-card')].filter((card) => {
            const cover = card.querySelector('.lessons-cover').getBoundingClientRect();
            const topic = card.querySelector('.lessons-lead__topic, .lessons-card__topic').getBoundingClientRect();

            return cover.right > topic.left + 1 && cover.bottom > topic.top + 1;
        }).length,
    };
});

for (const key of Object.keys(fixture.pages)) {
    test(`${key} fits every width`, async ({ page }) => {
        await page.setViewportSize({ width: 320, height: 740 });
        await open(page, key);

        for (const width of WIDTHS) {
            await page.setViewportSize({ width, height: 800 });
            await expect.poll(() => overflow(page), { message: `${key} at ${width}` }).toEqual({ page: 0, main: 0, beyond: [], cut: [], covered: 0 });
        }
    });

    test(`${key} has one solid button and one main heading`, async ({ page }) => {
        await open(page, key);

        await expect(page.locator('.lessons-page h1')).toHaveCount(1);
        expect(await page.locator('.lessons-page .lessons-button--solid').count()).toBe(key === 'last-grade' || key === 'pair' || key === 'grade' ? 0 : 1);
    });
}

for (const theme of ['light', 'dark']) {
    test(`text keeps its contrast in ${theme}`, async ({ page }) => {
        for (const key of ['hard', 'full', 'draft', 'empty', 'picture-gone']) {
            await open(page, key, { theme });

            const weak = await page.evaluate(() => {
                const canvas = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
                const rgb = (value) => {
                    canvas.clearRect(0, 0, 1, 1);
                    canvas.fillStyle = value;
                    canvas.fillRect(0, 0, 1, 1);

                    return [...canvas.getImageData(0, 0, 1, 1).data];
                };
                const light = ([red, green, blue]) => [red, green, blue]
                    .map((part) => (part / 255 <= 0.03928 ? part / 255 / 12.92 : ((part / 255 + 0.055) / 1.055) ** 2.4))
                    .reduce((sum, part, index) => sum + part * [0.2126, 0.7152, 0.0722][index], 0);
                const ground = (node) => {
                    for (let at = node; at; at = at.parentElement) {
                        const color = rgb(getComputedStyle(at).backgroundColor);

                        if (color[3] === 255) {
                            return color;
                        }
                    }

                    return [255, 255, 255];
                };

                return [...document.querySelectorAll('.lessons-page *')]
                    .filter((node) => [...node.childNodes].some((child) => child.nodeType === 3 && child.data.trim()))
                    .map((node) => {
                        const pair = [light(rgb(getComputedStyle(node).color)), light(ground(node))].sort((a, b) => b - a);

                        return [node.textContent.trim(), (pair[0] + 0.05) / (pair[1] + 0.05)];
                    })
                    .filter(([, contrast]) => contrast < 4.5);
            });

            expect(weak, key).toEqual([]);
        }

        expect(await page.evaluate(() => document.documentElement.classList.contains('dark'))).toBe(theme === 'dark');
    });
}

test('every target of a finger is large enough', async ({ page }) => {
    await page.setViewportSize({ width: 360, height: 740 });

    for (const key of ['hard', 'full', 'lesson']) {
        await open(page, key);

        const small = await page.locator('.lessons-choices a, .lessons-button, .lessons-link, .lessons-links a').evaluateAll((links) => links
            .filter((link) => link.getBoundingClientRect().height < 44)
            .map((link) => link.textContent.trim()));

        expect(small, key).toEqual([]);
    }
});

test('a topic of thirty-two letters stands whole', async ({ page }) => {
    for (const width of [320, 390, 768, 1024, 1440]) {
        await page.setViewportSize({ width, height: 800 });
        await open(page, 'hard');
        const topic = page.locator('.lessons-lead__topic');

        await expect(topic).toHaveText('Bolalarnieruvchanlikkaundaymizmi');
        expect(await topic.evaluate((node) => {
            const range = document.createRange();
            range.selectNodeContents(node);
            const box = node.closest('.lessons-lead').getBoundingClientRect();

            return [...range.getClientRects()].every((line) => line.left >= box.left && line.right <= box.right && line.bottom <= box.bottom);
        })).toBe(true);
    }
});

test('a lesson without a picture shows its topic on the subject tone', async ({ page }) => {
    await open(page, 'hard');
    const cover = page.locator('.lessons-card .lessons-cover__topic');

    await expect(cover).toHaveText("Rasmi yo'q sinov darsi");
    expect(await page.locator('.lessons-page img').evaluateAll((pictures) => pictures.filter((picture) => picture.complete && picture.naturalWidth === 0).length)).toBe(0);
});

test('the chosen buttons are in sight on a phone', async ({ page }) => {
    await page.setViewportSize({ width: 360, height: 740 });
    await open(page, 'last-grade');

    await expect(page.locator('.lessons-choices [aria-current]')).toHaveText(['4-sinf', "O'qish"]);
    for (const chosen of await page.locator('.lessons-choices [aria-current]').all()) {
        await expect(chosen).toBeInViewport({ ratio: 0.95 });
    }
});

test('a slide stands sixteen to nine and the strip of a phone goes sideways', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await open(page, 'lesson');
    const shapes = await page.locator('.lessons-slide').evaluateAll((slides) => slides.map((slide) => slide.offsetWidth / slide.offsetHeight));

    expect(shapes).toHaveLength(4);
    shapes.forEach((shape) => expect(shape).toBeCloseTo(16 / 9, 1));

    await page.setViewportSize({ width: 390, height: 844 });
    const strip = page.locator('.lessons-slides');

    expect(await strip.evaluate((node) => node.scrollWidth > node.clientWidth * 2)).toBe(true);
    expect(await page.locator('.lessons-slide').evaluateAll((slides) => slides.map((slide) => {
        const inside = slide.querySelector('.ls-slide');
        const table = slide.querySelector('.ls-table');
        const picture = slide.querySelector('.ls-pic').getBoundingClientRect();

        return slide.clientHeight - inside.offsetHeight + (table ? Math.round(picture.height - picture.width * 9 / 16) : 0);
    }))).toEqual(await page.locator('.lessons-slide').evaluateAll((slides) => slides.map(() => 0)));
    await page.locator('.lessons-slide').last().scrollIntoViewIfNeeded();
    await expect(page.locator('.lessons-slide').last()).toBeInViewport({ ratio: 0.5 });
});

for (const [width, height] of [[390, 844], [768, 1024], [1440, 900]]) {
    test(`the list keeps its weight at ${width}`, async ({ browser }) => {
        const context = await browser.newContext({ viewport: { width, height }, deviceScaleFactor: 2 });
        const page = await context.newPage();
        const loaded = [];
        const weight = () => loaded.reduce((sum, [, bytes]) => sum + bytes, 0) / KB;
        await open(page, 'twelve', { loaded });
        const cards = page.locator('.lessons-page img');

        await expect(cards).toHaveCount(12);
        expect(await cards.evaluateAll((pictures) => pictures.filter((picture) => !picture.getAttribute('width') || !picture.getAttribute('height')).length)).toBe(0);
        expect(await cards.evaluateAll((pictures) => pictures.map((picture) => picture.loading))).toEqual(['auto', ...Array(11).fill('lazy')]);
        const wide = loaded.filter(([file]) => !file.includes('/cards/'));
        const visible = await cards.evaluateAll((pictures) => pictures
            .filter((picture) => picture.getBoundingClientRect().top < window.innerHeight)
            .map((picture) => new URL(picture.src).pathname));
        const first = loaded.filter(([file]) => visible.includes(file)).reduce((sum, [, bytes]) => sum + bytes, 0) / KB;

        expect(wide).toHaveLength(1);
        expect(wide[0][1] / KB).toBeLessThanOrEqual(150);
        expect(first).toBeLessThanOrEqual(300);

        for (const card of await cards.all()) {
            await card.scrollIntoViewIfNeeded();
            await expect.poll(() => card.evaluate((picture) => picture.complete && picture.naturalWidth > 0)).toBe(true);
        }

        expect(new Set(loaded.map(([file]) => file)).size).toBe(12);
        expect(loaded).toHaveLength(12);
        expect(weight()).toBeLessThanOrEqual(750);
        await context.close();
    });
}

test('every cover file keeps its weight', () => {
    const heavy = (folder, limit) => readdirSync(folder)
        .filter((file) => file.includes('-cover-') && statSync(path.join(folder, file)).size > limit * KB);

    expect(heavy(PICTURES, 150)).toEqual([]);
    expect(heavy(path.join(PICTURES, 'cards'), 50)).toEqual([]);
});
