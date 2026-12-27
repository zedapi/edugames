import { existsSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { COLORS } from '../../scripts/build-maths-pictures.mjs';
import { BUILD_DIR, ROOT, viteTags } from './support/play-page.mjs';

const ORIGIN = 'https://maths-harness.test';
const TYPES = { '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.webp': 'image/webp', '.woff2': 'font/woff2' };
const FIXTURE = JSON.parse(readFileSync(new URL('./support/maths-lesson.fixture.json', import.meta.url), 'utf8'));
const LESSONS = ['remainder', 'charts', 'draft', 'no-picture'];
const SIZES = [[320, 640], [360, 740], [390, 844], [768, 1024], [1024, 768], [1440, 900], [844, 390]];

const html = (lesson) => `<!doctype html><html lang="uz" class="h-full"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
${viteTags(FIXTURE.entries)}${FIXTURE.scene}</head><body class="h-full">${FIXTURE[lesson]}</body></html>`;

const serve = (lesson) => (route) => {
    const url = new URL(route.request().url());

    if (url.origin !== ORIGIN) {
        return route.abort();
    }

    if (url.pathname === '/') {
        return route.fulfill({ status: 200, contentType: 'text/html', body: html(lesson) });
    }

    const file = url.pathname.startsWith('/build/')
        ? path.join(BUILD_DIR, url.pathname.slice('/build/'.length))
        : path.join(ROOT, 'public', url.pathname);

    return existsSync(file) && statSync(file).isFile()
        ? route.fulfill({ status: 200, contentType: TYPES[path.extname(file)] || 'application/octet-stream', body: readFileSync(file) })
        : route.fulfill({ status: 404, body: '' });
};

async function open(page, lesson, [width, height] = [390, 844]) {
    await page.setViewportSize({ width, height });
    await page.context().route('**/*', serve(lesson));
    await page.goto(`${ORIGIN}/`);
    await page.evaluate(() => document.fonts.ready);
}

const loadPictures = (page) => page.evaluate(() => Promise.all([...document.querySelectorAll('.maths-img')].map((image) => image.decode())));

const overflowing = (page) => page.evaluate(() => {
    const main = document.querySelector('.app-shell-main');
    const content = document.querySelector('.maths-page');
    const limit = content.getBoundingClientRect().right + 1;

    return [
        ...(main.scrollWidth > main.clientWidth + 1 ? ['the page scrolls sideways'] : []),
        ...[...content.querySelectorAll('*')]
            .filter((node) => !node.closest('.sr-only') && node.getBoundingClientRect().right > Math.min(limit, window.innerWidth + 1))
            .map((node) => `${node.tagName} ${node.getAttribute('class')}`),
    ];
});

for (const lesson of LESSONS) {
    test(`${lesson}: nothing reaches sideways at any width`, async ({ page }) => {
        await open(page, lesson);

        for (const [width, height] of SIZES) {
            await page.setViewportSize({ width, height });
            expect(await overflowing(page), `${width}x${height}`).toEqual([]);
        }
    });

    test(`${lesson}: the game is the only solid control`, async ({ page }) => {
        await open(page, lesson, [1440, 900]);

        const solid = await page.locator('.maths-page :is(a, button, summary)').evaluateAll((controls) => controls
            .filter((control) => {
                const [red, green, blue, alpha = 1] = getComputedStyle(control).backgroundColor.match(/[\d.]+/g).map(Number);

                return alpha > 0.9 && Math.max(red, green, blue) - Math.min(red, green, blue) > 90;
            })
            .map((control) => control.className));

        expect(solid).toEqual(['maths-button maths-button--solid']);
    });

    test(`${lesson}: nothing a pupil reads is under 16px`, async ({ page }) => {
        for (const size of [[320, 640], [1440, 900]]) {
            await open(page, lesson, size);
            const small = await page.evaluate(() => [...document.querySelectorAll('.maths-page, .maths-page *')]
                .filter((node) => node.checkVisibility() && !node.closest('.sr-only')
                    && [...node.childNodes].some((child) => child.nodeType === 3 && child.textContent.trim())
                    && Number.parseFloat(getComputedStyle(node).fontSize) < 16)
                .map((node) => node.textContent.trim()));

            expect(small).toEqual([]);
        }
    });

    test(`${lesson}: every answer opens from the keyboard and stays open`, async ({ page }) => {
        await open(page, lesson);
        const total = await page.locator('.maths-page details').count();
        expect(total).toBeGreaterThan(8);

        for (let press = 0; press < 200; press += 1) {
            await page.keyboard.press('Tab');

            if (await page.evaluate(() => document.activeElement.matches('.maths-page details:not([open]) > summary'))) {
                await page.keyboard.press('Enter');
            }
        }

        await expect(page.locator('.maths-page details[open]')).toHaveCount(total);
    });
}

for (const lesson of ['remainder', 'charts']) {
    test(`${lesson}: the pictures are whole and light enough`, async ({ page }) => {
        const bytes = new Map();
        page.on('response', async (response) => {
            if (response.url().includes('/images/maths/')) {
                bytes.set(response.url(), (await response.body()).length);
            }
        });
        await open(page, lesson);
        await loadPictures(page);
        const pictures = await page.locator('.maths-img').evaluateAll((images) => images.map((image) => ({
            src: image.src,
            natural: image.naturalWidth,
            ratio: Math.abs(image.clientWidth / image.clientHeight - image.naturalWidth / image.naturalHeight),
        })));

        expect(pictures.length).toBeGreaterThan(2);
        pictures.forEach(({ natural, ratio }) => {
            expect(natural).toBe(1200);
            expect(ratio).toBeLessThan(0.05);
        });
        await expect.poll(() => bytes.size).toBe(new Set(pictures.map(({ src }) => src)).size);
        expect(Math.max(...bytes.values())).toBeLessThanOrEqual(40000);
        expect([...bytes.values()].reduce((sum, size) => sum + size, 0)).toBeLessThanOrEqual(300000);
    });
}

test('the equation wears the colours of its picture', async ({ page }) => {
    await open(page, 'remainder');
    await loadPictures(page);
    const rgb = (hex) => [1, 3, 5].map((at) => Number.parseInt(hex.slice(at, at + 2), 16));

    for (const tone of ['main', 'rest']) {
        const ink = await page.locator(`.maths-equation .maths-tone-${tone}`).evaluate((node) => getComputedStyle(node).color);
        expect(ink).toBe(`rgb(${rgb(COLORS[tone]).join(', ')})`);

        const painted = await page.locator('.maths-img').first().evaluate((image, wanted) => {
            const canvas = document.createElement('canvas');
            canvas.width = image.naturalWidth;
            canvas.height = image.naturalHeight;
            const context = canvas.getContext('2d');
            context.drawImage(image, 0, 0);
            const data = context.getImageData(0, 0, canvas.width, canvas.height).data;
            let near = 0;

            for (let at = 0; at < data.length; at += 4) {
                near += wanted.every((part, index) => Math.abs(data[at + index] - part) < 12) ? 1 : 0;
            }

            return near;
        }, ink.match(/\d+/g).map(Number));

        expect(painted, tone).toBeGreaterThan(5000);
    }
});

test('doubled text size does not push the lesson sideways', async ({ page }) => {
    for (const lesson of ['remainder', 'charts']) {
        await open(page, lesson);
        await page.addStyleTag({ content: 'html { font-size: 200%; }' });
        expect(await page.locator('.maths-page h1').evaluate((node) => getComputedStyle(node).fontSize)).toBe('64px');
        expect(await overflowing(page), lesson).toEqual([]);
    }
});

for (const lesson of ['remainder', 'charts']) {
    test(`${lesson}: print leaves the menu out and puts the answers on a new page`, async ({ page }) => {
        await open(page, lesson, [1440, 900]);
        await expect(page.locator('.maths-toc')).toBeVisible();
        await expect(page.locator('.app-sidebar')).toBeVisible();
        await expect(page.locator('.maths-answers')).toBeHidden();
        await page.emulateMedia({ media: 'print' });

        for (const hidden of ['.app-sidebar', '.app-header', '.mobile-bottom-nav', '#cookieConsentBanner', '.maths-toc', '.maths-game', '.maths-neighbours', '.maths-page details >> nth=0']) {
            await expect(page.locator(hidden).first(), hidden).toBeHidden();
        }

        await expect(page.locator('.maths-answers')).toBeVisible();
        await expect(page.locator('.maths-answers li')).toHaveCount(await page.locator('.maths-page details .maths-answer').count());
        expect(await page.locator('.maths-answers').evaluate((node) => getComputedStyle(node).breakBefore)).toBe('page');
        expect(await page.locator('.app-shell-main').evaluate((node) => node.scrollHeight - node.clientHeight)).toBeLessThanOrEqual(1);
        const tallest = await page.locator('.maths-img').evaluateAll((images) => Math.max(...images.map((image) => image.getBoundingClientRect().height)));
        expect(tallest).toBeLessThanOrEqual((12 / 2.54) * 96);
    });
}

for (const lesson of ['remainder', 'charts']) {
    test(`${lesson}: every picture is in the printout of a page nobody scrolled`, async ({ page }) => {
        await open(page, lesson);
        const pictures = await page.locator('.maths-img').evaluateAll((images) => images.map((image) => ({
            src: image.getAttribute('src'),
            ready: image.complete && image.naturalWidth > 0,
        })));
        const pdf = (await page.pdf({ format: 'A4' })).toString('latin1');

        expect(pictures.filter(({ ready }) => !ready)).toEqual([]);
        expect(pdf.match(/\/Subtype\s*\/Image/g) ?? []).toHaveLength(new Set(pictures.map(({ src }) => src)).size);
    });
}
