import { existsSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { inflateSync } from 'node:zlib';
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
        await loadPictures(page);
        const mistake = await page.locator('#xato .maths-img').evaluate((image) => ({
            height: image.getBoundingClientRect().height,
            stretch: Math.abs(image.clientWidth / image.clientHeight - image.naturalWidth / image.naturalHeight),
        }));
        expect(mistake.height).toBeGreaterThan((6 / 2.54) * 96);
        expect(mistake.height).toBeLessThanOrEqual((6.8 / 2.54) * 96 + 0.5);
        expect(mistake.stretch).toBeLessThan(0.05);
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

const paintedInks = async (page, printBackground) => {
    const pdf = (await page.pdf({ format: 'A4', printBackground })).toString('latin1');
    const inks = [...pdf.matchAll(/stream\r?\n([\s\S]*?)\r?\nendstream/g)].flatMap(([, body]) => {
        try {
            return inflateSync(Buffer.from(body, 'latin1')).toString('latin1').match(/(?:[\d.]+ ){3}(?:rg|RG)\b/g) ?? [];
        } catch {
            return [];
        }
    });

    return [...new Set(inks)].sort();
};

const goDark = (page) => page.evaluate(() => {
    document.documentElement.classList.add('dark');
    document.documentElement.style.colorScheme = 'dark';
});

for (const lesson of ['remainder', 'charts']) {
    test(`${lesson}: a page read in dark mode prints as the light one`, async ({ page }) => {
        await open(page, lesson, [1440, 900]);
        await loadPictures(page);
        const light = { true: await paintedInks(page, true), false: await paintedInks(page, false) };
        expect(light.true.length).toBeGreaterThan(1);
        await goDark(page);
        await page.emulateMedia({ media: 'print' });

        const contrasts = await page.evaluate(() => {
            const context = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
            const luminance = (colour) => {
                context.fillStyle = '#fff';
                context.fillRect(0, 0, 1, 1);
                context.fillStyle = colour;
                context.fillRect(0, 0, 1, 1);
                const [red, green, blue] = [...context.getImageData(0, 0, 1, 1).data].map((part) => {
                    const share = part / 255;

                    return share <= 0.03928 ? share / 12.92 : ((share + 0.055) / 1.055) ** 2.4;
                });

                return 0.2126 * red + 0.7152 * green + 0.0722 * blue;
            };

            return Object.fromEntries(['h1', '.maths-lead p', '.maths-tasks .maths-task', '.maths-caption']
                .map((selector) => [selector, 1.05 / (luminance(getComputedStyle(document.querySelector(`.maths-page ${selector}`)).color) + 0.05)]));
        });

        for (const [selector, contrast] of Object.entries(contrasts)) {
            expect(contrast, selector).toBeGreaterThanOrEqual(4.5);
        }

        const root = await page.evaluate(() => [document.documentElement, document.body].map((node) => [getComputedStyle(node).colorScheme, getComputedStyle(node).backgroundColor]));
        expect(root).toEqual([['light', 'rgb(255, 255, 255)'], ['light', 'rgb(255, 255, 255)']]);

        await page.emulateMedia({ media: null });

        for (const printBackground of [true, false]) {
            expect(await paintedInks(page, printBackground), `background graphics ${printBackground}`).toEqual(light[printBackground]);
        }
    });
}

const contents = (page) => page.evaluate(() => {
    const list = document.querySelector('.maths-toc details');
    const summary = list.querySelector('summary').getBoundingClientRect();

    return {
        open: list.open,
        summary: summary.height,
        top: summary.top,
        left: summary.left,
        lead: document.querySelector('.maths-lead').getBoundingClientRect().bottom,
        article: document.querySelector('.maths-column').getBoundingClientRect(),
        links: [...list.querySelectorAll('a')].map((link) => link.getAttribute('href').slice(1)),
        parts: [...document.querySelectorAll('.maths-column [id]')].map((node) => node.id),
    };
});

const tabToArticle = async (page) => {
    const stops = [];

    for (let press = 0; press < 80; press += 1) {
        await page.keyboard.press('Tab');
        const stop = await page.evaluate(() => (document.activeElement.closest('.maths-toc') ? 'contents' : document.activeElement.closest('.maths-column') ? 'article' : null));
        stops.push(stop);

        if (stop === 'article') {
            break;
        }
    }

    return stops.filter(Boolean);
};

for (const lesson of ['remainder', 'charts']) {
    test(`${lesson}: the contents list is open on load on a computer`, async ({ page }) => {
        await open(page, lesson, [1440, 900]);

        expect((await contents(page)).open).toBe(true);
        await expect(page.locator('.maths-toc a').first()).toBeVisible();
    });

    test(`${lesson}: the contents list is closed on load on a phone`, async ({ page }) => {
        await open(page, lesson, [390, 844]);

        expect((await contents(page)).open).toBe(false);
        await expect(page.locator('.maths-toc a').first()).toBeHidden();
    });

    test(`${lesson}: the contents stand closed under the lead on a phone and open beside the lesson on a computer`, async ({ page }) => {
        await open(page, lesson);
        const narrow = await contents(page);

        expect(narrow.open).toBe(false);
        expect(narrow.summary).toBeGreaterThanOrEqual(44);
        expect(narrow.top).toBeGreaterThanOrEqual(narrow.lead);
        expect(narrow.top).toBeLessThan(narrow.article.top);
        expect(narrow.links).toEqual(narrow.parts);
        expect(await tabToArticle(page)).toEqual(['contents', 'article']);

        await page.locator('.maths-toc summary').click();
        await expect(page.locator('.maths-toc a')).toHaveCount(9);
        await expect(page.locator('.maths-toc a').last()).toBeVisible();

        await page.setViewportSize({ width: 1440, height: 900 });
        await expect.poll(async () => (await contents(page)).open).toBe(true);
        const wide = await contents(page);
        expect(wide.left).toBeGreaterThan(wide.article.right);
        await expect(page.locator('.maths-toc a').first()).toBeVisible();

        await page.setViewportSize({ width: 390, height: 844 });
        await expect.poll(async () => (await contents(page)).open).toBe(false);
    });

    test(`${lesson}: paper leaves room to write`, async ({ page }) => {
        await open(page, lesson, [1440, 900]);
        const freeHeight = () => page.evaluate(() => {
            const section = document.querySelector('#ozingiz');
            const last = [...section.children].filter((node) => node.checkVisibility()).at(-1);

            return document.querySelector('#xato h2').getBoundingClientRect().top - last.getBoundingClientRect().bottom
                - Number.parseFloat(getComputedStyle(document.querySelector('#xato')).marginTop);
        });
        expect(Math.abs(await freeHeight())).toBeLessThanOrEqual(1);
        await page.emulateMedia({ media: 'print' });
        const exercise = await page.locator('.maths-tasks > li').first().evaluate((node) => Number.parseFloat(getComputedStyle(node).paddingBottom));
        expect(await freeHeight()).toBeGreaterThanOrEqual(exercise - 1);
        const room = await page.evaluate(() => ['.maths-blank', '.maths-tasks > li'].map((selector) => [...document.querySelectorAll(selector)].map((node) => {
            const style = getComputedStyle(node);

            return Number.parseFloat(style.paddingBottom) / Number.parseFloat(style.lineHeight || style.fontSize);
        })));

        expect(Math.min(...room[0])).toBeGreaterThanOrEqual(2.9);
        expect(Math.min(...room[1])).toBeGreaterThanOrEqual(1.9);
    });
}

for (const [lesson, cover] of [['remainder', '.mobile-bottom-nav'], ['charts', '.mobile-bottom-nav'], ['charts', '#cookieConsentBanner']]) {
    test(`${lesson}: ${cover} of a phone hides no focused control`, async ({ page }) => {
        const answered = cover === '.mobile-bottom-nav';

        if (answered) {
            await page.addInitScript(() => window.localStorage.setItem('edugames:cookie-consent',
                JSON.stringify({ version: '9999-12-31', analytics: true, decidedAt: '2026-12-25T00:00:00.000Z' })));
        }

        for (const [width, height] of [[390, 844], [360, 640]]) {
            await open(page, lesson, [width, height]);
            await loadPictures(page);
            await expect(page.locator('#cookieConsentBanner')).toBeVisible({ visible: ! answered });
            await expect(page.locator('.mobile-bottom-nav')).toBeVisible();
            const hidden = [];
            let stops = 0;

            for (let press = 0; press < 200; press += 1) {
                await page.keyboard.press('Tab');
                const stop = await page.evaluate((selector) => {
                    const focused = document.activeElement;

                    return focused.closest('.maths-page') && {
                        name: focused.textContent.trim().slice(0, 40),
                        below: focused.getBoundingClientRect().bottom - document.querySelector(selector).getBoundingClientRect().top,
                    };
                }, cover);

                if (stop) {
                    stops += 1;

                    if (stop.below > 0.5) {
                        hidden.push(`${stop.name}: ${Math.round(stop.below)}px`);
                    }
                } else if (stops > 0) {
                    break;
                }
            }

            expect(stops, `${width}x${height}`).toBeGreaterThan(9);
            expect(hidden, `${width}x${height}`).toEqual([]);
        }
    });
}
