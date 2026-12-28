import { existsSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { inflateSync } from 'node:zlib';
import { expect, test } from '@playwright/test';
import { COLORS } from '../../scripts/build-maths-pictures.mjs';
import { BUILD_DIR, ROOT, viteTags } from './support/play-page.mjs';

const ORIGIN = 'https://maths-harness.test';
const TYPES = { '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.webp': 'image/webp', '.woff2': 'font/woff2' };
const FIXTURE = JSON.parse(readFileSync(new URL('./support/maths-lesson.fixture.json', import.meta.url), 'utf8'));
const PATTERN = JSON.parse(readFileSync(new URL('./support/lesson-pages.fixture.json', import.meta.url), 'utf8'));
const CONSENT_VERSION = /var consentVersion = "([^"]+)"/.exec(FIXTURE.frame)[1];
const LISTS = Object.keys(FIXTURE.pages).filter((key) => key.startsWith('list'));
const LESSONS = Object.keys(FIXTURE.pages).filter((key) => ! LISTS.includes(key));
const STRIPS = 'img.maths-strip';
const CUTS = Object.fromEntries(['qoldiqli-bolish', 'jadval-va-diagramma'].flatMap((topic) => Object.values(JSON.parse(readFileSync(path.join(ROOT, `resources/data/maths/uz/topics/${topic}.json`), 'utf8')).strips)
    .map(({ file, scene }) => [file, scene.top])));
const COVERS = '[data-maths-card] img';
const SIZES = [[320, 640], [360, 740], [390, 844], [768, 1024], [1023, 768], [1024, 768], [1440, 900], [1920, 1000], [844, 390]];

const pageOf = ({ entries, scene, frame, pages }, key) => `<!doctype html><html lang="uz" class="h-full"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
${viteTags(entries)}${scene}</head><body class="h-full">${frame.replace('__PAGE__', () => pages[key])}</body></html>`;

const serve = (body) => (route) => {
    const url = new URL(route.request().url());

    if (url.origin !== ORIGIN) {
        return route.abort();
    }

    if (url.pathname === '/') {
        return route.fulfill({ status: 200, contentType: 'text/html', body });
    }

    const file = url.pathname.startsWith('/build/')
        ? path.join(BUILD_DIR, url.pathname.slice('/build/'.length))
        : path.join(ROOT, 'public', url.pathname);

    return existsSync(file) && statSync(file).isFile()
        ? route.fulfill({ status: 200, contentType: TYPES[path.extname(file)] || 'application/octet-stream', body: readFileSync(file) })
        : route.fulfill({ status: 404, body: '' });
};

async function open(page, lesson, [width, height] = [390, 844], waitUntil = 'load', fixture = FIXTURE) {
    await page.setViewportSize({ width, height });
    await page.context().route('**/*', serve(pageOf(fixture, lesson)));
    await page.goto(`${ORIGIN}/`, { waitUntil });
    await page.waitForFunction(() => [...document.querySelectorAll('link[rel="stylesheet"]')].every(({ sheet }) => sheet));
    await page.evaluate(() => document.fonts.ready);
}

const loadPictures = (page) => page.evaluate(() => Promise.all([...document.querySelectorAll('.maths-img')].map((image) => image.decode())));

const decide = (page, theme = 'light') => page.addInitScript(([version, chosen]) => {
    localStorage.setItem('edugames:cookie-consent', JSON.stringify({ version, analytics: false }));
    localStorage.setItem('edugames:theme', chosen);
}, [CONSENT_VERSION, theme]);

const overflowing = (page) => page.evaluate(() => {
    const main = document.querySelector('.app-shell-main');
    const content = document.querySelector('.dashboard-page');
    const limit = content.getBoundingClientRect().right + 1;

    return [
        ...(main.scrollWidth > main.clientWidth + 1 ? ['the page scrolls sideways'] : []),
        ...[...content.querySelectorAll('*')]
            .filter((node) => !node.closest('.sr-only') && node.getBoundingClientRect().right > Math.min(limit, window.innerWidth + 1))
            .map((node) => `${node.tagName} ${node.getAttribute('class')}`),
    ];
});

for (const lesson of [...LESSONS, ...LISTS]) {
    test(`${lesson}: nothing reaches sideways at any width`, async ({ page }) => {
        await open(page, lesson);

        for (const [width, height] of SIZES) {
            await page.setViewportSize({ width, height });
            expect(await overflowing(page), `${width}x${height}`).toEqual([]);
        }
    });

}

for (const lesson of LESSONS) {
    test(`${lesson}: the game in the head is the only solid control outside the cards`, async ({ page }) => {
        await open(page, lesson, [1440, 900]);

        const solid = await page.locator('.maths-page :is(a, button, summary)').evaluateAll((controls) => controls
            .filter((control) => {
                const [red, green, blue, alpha = 1] = getComputedStyle(control).backgroundColor.match(/[\d.]+/g).map(Number);

                return ! control.closest('[data-maths-card]') && alpha > 0.9 && Math.max(red, green, blue) - Math.min(red, green, blue) > 90;
            })
            .map((control) => [control.closest('.dashboard-surface-header') !== null, control.textContent.trim()]));

        expect(solid).toEqual([[true, lesson === 'no-picture' ? "Umumiy matematika o'yini" : "O'ynash"]]);
        await expect(page.locator('.maths-page h1')).toHaveCount(1);
    });

    test(`${lesson}: nothing a pupil reads is under 16px`, async ({ page }) => {
        for (const size of [[320, 640], [1440, 900]]) {
            await open(page, lesson, size);
            const small = await page.evaluate(() => [...document.querySelectorAll('.maths-body, .maths-body *')]
                .filter((node) => node.checkVisibility() && !node.closest('.sr-only, a, summary, .maths-more')
                    && [...node.childNodes].some((child) => child.nodeType === 3 && child.textContent.trim())
                    && Number.parseFloat(getComputedStyle(node).fontSize) < 16)
                .map((node) => node.textContent.trim()));

            expect(small).toEqual([]);
            const sizes = await page.evaluate(() => ['.maths-part h2', '.maths-task', '.maths-task .maths-calc'].map((selector) => {
                const { fontSize, fontWeight } = getComputedStyle(document.querySelector(selector));

                return [fontSize, fontWeight];
            }));
            expect(sizes).toEqual([['18px', '600'], ['18px', '500'], ['22px', '700']]);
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
        await page.locator(STRIPS).evaluateAll((images) => Promise.all(images.map((image) => {
            image.loading = 'eager';

            return image.decode();
        })));
        const pictures = await page.locator(`.maths-img, ${STRIPS}`).evaluateAll((images) => images.map((image) => ({
            src: image.src,
            strip: !image.classList.contains('maths-img'),
            natural: image.naturalWidth,
            ratio: Math.abs(image.clientWidth / image.clientHeight - image.naturalWidth / image.naturalHeight),
        })));

        expect(pictures.length).toBeGreaterThan(2);
        pictures.forEach(({ natural, ratio, strip }) => {
            expect(natural).toBe(1200);
            expect(strip || ratio < 0.05).toBe(true);
        });
        await expect.poll(() => pictures.every(({ src }) => bytes.has(src))).toBe(true);
        expect(pictures.filter(({ strip }) => strip)).toHaveLength(lesson === 'remainder' ? 4 : 1);

        for (const { src, strip } of pictures) {
            expect(bytes.get(src), src).toBeLessThanOrEqual(strip ? 85000 : 125000);
        }

        expect(pictures.reduce((sum, { src }, place) => sum + (pictures.findIndex((other) => other.src === src) === place ? bytes.get(src) : 0), 0)).toBeLessThanOrEqual(780000);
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

for (const lesson of ['remainder', 'charts']) {
    test(`${lesson}: a picture fills its sheet and fits a low window`, async ({ page }) => {
        await open(page, lesson, [390, 844]);
        await loadPictures(page);
        const measure = () => page.locator('.maths-img').first().evaluate((image) => ({
            width: image.getBoundingClientRect().width,
            height: image.getBoundingClientRect().height,
            sheet: image.closest('.maths-sheet').getBoundingClientRect().width,
            ratio: image.naturalWidth / image.naturalHeight,
            fit: getComputedStyle(image).objectFit,
        }));

        for (const [width, height] of [[390, 844], [1440, 900], [844, 390]]) {
            await page.setViewportSize({ width, height });
            const picture = await measure();
            const header = await page.evaluate(() => Number.parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--app-header-height')) || 0);

            expect(picture.height, `${width}x${height}`).toBeLessThanOrEqual(height);
            expect(Math.abs(picture.width - picture.sheet), `${width}x${height}`).toBeLessThanOrEqual(1);

            if (height > 640) {
                expect(Math.abs(picture.width / picture.height - picture.ratio), `${width}x${height}`).toBeLessThan(0.05);
            } else {
                expect(picture.fit).toBe('contain');
                expect(header).toBeGreaterThan(0);
                expect(picture.height).toBeLessThan(height - 16);
            }
        }
    });

    test(`${lesson}: every picture and strip fits a low window beside its header`, async ({ page }) => {
        for (const [width, height] of [[844, 390], [667, 375], [1280, 500]]) {
            await open(page, lesson, [width, height]);
            const pictures = await page.locator(`.maths-img, ${STRIPS}`).evaluateAll((images) => {
                const free = innerHeight - document.querySelector('.app-header').getBoundingClientRect().height;

                return images.map((image) => {
                    const { width: wide, height: tall } = image.getBoundingClientRect();
                    const cut = image.matches('.maths-strip--left, .maths-strip--right') ? 16 / 9 : image.naturalWidth / image.naturalHeight || Number(image.getAttribute('width')) / Number(image.getAttribute('height'));

                    return { name: image.src.split('/').at(-1), strip: image.matches('.maths-strip'), over: tall - free, wide, bent: Math.abs(wide / tall - cut) };
                });
            });

            expect(pictures.length).toBeGreaterThan(4);

            for (const { name, strip, over, wide, bent } of pictures) {
                expect(over, `${name} ${width}x${height}`).toBeLessThanOrEqual(0);
                expect(wide, name).toBeGreaterThan(200);
                expect(! strip || bent < 0.05, name).toBe(true);
            }
        }
    });
}

for (const lesson of ['remainder', 'charts']) {
    test(`${lesson}: a late picture finds its place kept`, async ({ page }) => {
        for (const size of [[390, 844], [320, 640], [844, 390], [1366, 600]]) {
            let held = 0;
            let release;
            const gate = new Promise((done) => {
                release = done;
            });
            await page.route('**/images/maths/**', async (route) => {
                held += 1;
                await gate;
                await route.fallback();
            });
            await open(page, lesson, size, 'domcontentloaded');
            const tall = () => page.locator('.maths-body').evaluate((node) => node.getBoundingClientRect().height);
            await expect.poll(() => held).toBeGreaterThan(0);
            const before = await tall();
            expect(await page.locator('.maths-img').first().evaluate((image) => image.naturalWidth)).toBe(0);
            release();
            await loadPictures(page);
            expect(Math.abs(await tall() - before), size.join('x')).toBeLessThanOrEqual(1);
            await page.unroute('**/images/maths/**');
        }
    });
}

for (const lesson of ['remainder', 'charts']) {
    test(`${lesson}: one heading per part, above its picture and never on it`, async ({ page }) => {
        for (const size of [[320, 640], [390, 844], [1440, 900]]) {
            await open(page, lesson, size);
            const parts = await page.locator('.maths-body section[id]').evaluateAll((nodes) => nodes.map((node) => {
                const headings = node.querySelectorAll('h2');
                const heading = headings[0].getBoundingClientRect();
                const picture = node.querySelector('img')?.getBoundingClientRect();

                return {
                    headings: headings.length,
                    apart: ! picture || heading.bottom <= picture.top || heading.right <= picture.left,
                };
            }));

            expect(parts, size.join('x')).toEqual(Array(9).fill({ headings: 1, apart: true }));
        }
    });

    test(`${lesson}: from 1024 words stand left, a picture right and no half stays empty`, async ({ page }) => {
        await decide(page);

        for (const width of [1023, 1024, 1440, 1920]) {
            await open(page, lesson, [width, 900]);
            await loadPictures(page);
            const rows = await page.locator('.maths-row--pair').evaluateAll((nodes) => nodes.map((node) => {
                const image = node.querySelector('.maths-row__picture img').getBoundingClientRect();
                const words = [...node.querySelectorAll('.maths-row__lead > *, .maths-row__rest > *')].map((word) => word.getBoundingClientRect());

                return { image: image.width, beside: words.every((word) => word.right <= image.left), below: words.every((word) => word.bottom <= image.top + 1 || word.top >= image.bottom - 1) };
            }));

            expect(rows.length).toBeGreaterThan(5);

            for (const row of rows) {
                expect(row.beside, `${width}`).toBe(width >= 1024);
                expect(row.below, `${width}`).toBe(width < 1024);
                expect(row.image, `${width}`).toBeLessThanOrEqual(width < 1024 ? 1023 : 620.5);
            }

            if (width === 1920) {
                expect(Math.round(rows[0].image)).toBe(620);
            }

            if (width >= 1024) {
                const empty = await page.evaluate((closed) => {
                    const body = document.querySelector('.maths-body').getBoundingClientRect();
                    const middle = body.left + body.width / 2;

                    return [...document.querySelectorAll('.maths-body > .maths-part:not(.maths-more, .maths-signature)')]
                        .filter((part) => ! (closed && part.matches('.maths-contents')) && ! [...part.querySelectorAll('img, p, li, a, h2')]
                            .some((node) => node.checkVisibility() && node.getBoundingClientRect().right > middle + body.width / 10 && node.getBoundingClientRect().left > body.left + body.width / 4))
                        .map((part) => part.id || part.className);
                }, width < 1200);

                expect(empty, `${width}`).toEqual([]);
            }
        }
    });

    test(`${lesson}: no line of words is longer than 65 characters`, async ({ page }) => {
        await decide(page);

        for (const width of [768, 1024, 1440, 1920]) {
            await open(page, lesson, [width, 900]);
            await page.locator('.maths-body details').evaluateAll((nodes) => nodes.forEach((node) => {
                node.open = true;
            }));
            const long = await page.evaluate(() => [...document.querySelectorAll('.maths-body :is(p, li, caption, figcaption)')]
                .filter((node) => node.checkVisibility() && ! node.closest('.maths-more, .maths-contents, .maths-signature') && ! node.querySelector('p, ol, ul'))
                .flatMap((node) => {
                    const lines = new Map();
                    const walker = document.createTreeWalker(node, NodeFilter.SHOW_TEXT);
                    const range = document.createRange();
                    const size = Number.parseFloat(getComputedStyle(node).fontSize);

                    while (walker.nextNode()) {
                        const text = walker.currentNode;

                        for (let at = 0; at < text.length; at += 1) {
                            range.setStart(text, at);
                            range.setEnd(text, at + 1);
                            const box = range.getBoundingClientRect();

                            if (box.width > 0) {
                                const line = Math.round((box.top + box.bottom) / size);
                                const key = [line - 1, line, line + 1].find((near) => lines.has(near)) ?? line;
                                lines.set(key, (lines.get(key) ?? '') + text.data[at]);
                            }
                        }
                    }

                    return [...lines.values()].filter((line) => line.trim().length > 65);
                }));

            expect(long, `${width}`).toEqual([]);
        }
    });

    test(`${lesson}: a strip shows its characters whole`, async ({ page }) => {
        const people = {
            'scene-teacher-v2.webp': [[60, 720], [14, 632]],
            'scene-pair-v1.webp': [[590, 1140], [144, 626]],
            'scene-thinking-v1.webp': [[90, 520], [184, 620]],
            'scene-tug-v1.webp': [[0, 1200], [258, 574]],
            'scene-quiz-v1.webp': [[60, 620], [96, 618]],
        };
        await decide(page);

        for (const width of [390, 1024, 1440]) {
            await open(page, lesson, [width, 900]);
            const strips = await page.locator(STRIPS).evaluateAll((images) => Promise.all(images.map(async (image) => {
                image.loading = 'eager';
                await image.decode();
                const { width: wide, height: tall } = image.getBoundingClientRect();
                const scale = Math.max(wide / image.naturalWidth, tall / image.naturalHeight);
                const places = getComputedStyle(image).objectPosition.split(' ').map((place) => Number.parseFloat(place) / 100);

                return {
                    name: image.src.split('/').at(-1),
                    seen: [[wide / scale, image.naturalWidth], [tall / scale, image.naturalHeight]].map(([part, whole], axis) => {
                        const from = (whole - part) * places[axis];

                        return [from, from + part];
                    }),
                };
            })));

            expect(strips.length).toBe(lesson === 'remainder' ? 4 : 1);

            for (const { name, seen: [across, down] } of strips) {
                const [[left, right], [head, feet]] = people[name];
                expect(across[0], name).toBeLessThanOrEqual(left + 1);
                expect(across[1], name).toBeGreaterThanOrEqual(right - 1);
                expect(CUTS[name] + down[0], name).toBeLessThanOrEqual(head);
                expect(CUTS[name] + down[1], name).toBeGreaterThanOrEqual(feet);
            }
        }
    });
}

test('the exercises stand in one column beside a strip and in two under a picture', async ({ page }) => {
    await decide(page);
    const measure = () => page.locator('#mashqlar').evaluate((part) => {
        const box = (node) => node.getBoundingClientRect();
        const image = box(part.querySelector('img'));
        const tasks = [...part.querySelectorAll('.maths-tasks > li')].map(box);

        return {
            columns: new Set(tasks.map(({ left }) => Math.round(left))).size,
            beside: tasks.every(({ right }) => right <= image.left),
            below: tasks.every(({ top }) => top >= image.bottom),
            gap: tasks[0].top - box(part.querySelector('.maths-row__rest > .maths-strong')).bottom,
            image: [image.left, image.top - box(part).top, image.width, image.height].map(Math.round),
        };
    });

    for (const width of [1023, 1024, 1440]) {
        const wide = width >= 1024;
        await open(page, 'remainder', [width, 900]);
        const closed = await measure();
        expect(closed, `${width}`).toMatchObject({ columns: 1, beside: wide, below: ! wide });
        expect(closed.gap, `${width}`).toBeGreaterThan(8);
        expect(closed.gap, `${width}`).toBeLessThanOrEqual(32);
        await page.locator('#mashqlar details').evaluateAll((nodes) => nodes.forEach((node) => {
            node.open = true;
        }));
        const { image, columns, beside } = await measure();
        expect({ image, columns, beside }, `${width}`).toEqual({ image: closed.image, columns: 1, beside: wide });

        await open(page, 'charts', [width, 900]);
        await loadPictures(page);
        expect(await measure(), `${width}`).toMatchObject({ columns: wide ? 2 : 1, beside: false, below: true });
    }
});

for (const theme of ['light', 'dark']) {
    test(`the note and the word over an older exercise are quieter than the text in ${theme}`, async ({ page }) => {
        await decide(page, theme);
        await open(page, 'charts');
        const [text, ...quiet] = await page.evaluate(() => ['.maths-body', '.maths-note', '.maths-older'].map((selector) => {
            const { color, fontSize } = getComputedStyle(document.querySelector(selector));

            return [color, Number.parseFloat(fontSize)];
        }));

        for (const [color, size] of quiet) {
            expect(color).toBe(quiet[0][0]);
            expect(color).not.toBe(text[0]);
            expect(size).toBeGreaterThanOrEqual(16);
        }
    });
}

test('the head of the list stands whole on a narrow phone and with doubled text', async ({ page }) => {
    await decide(page);
    const cut = (selector) => page.locator(`.dashboard-page-header ${selector}`).evaluate((node) => {
        const range = document.createRange();
        range.selectNodeContents(node);
        const text = range.getBoundingClientRect();
        const box = node.getBoundingClientRect();

        return { lost: [text.right - box.right, node.scrollHeight - node.clientHeight - 1].filter((over) => over > 0.5), edge: box.right <= innerWidth };
    });

    for (const width of [320, 360]) {
        await open(page, 'list', [width, 740]);
        expect(await cut('p'), `${width}`).toEqual({ lost: [], edge: true });
    }

    await open(page, 'list');
    await page.addStyleTag({ content: 'html { font-size: 200%; }' });
    expect(await cut('h1')).toEqual({ lost: [], edge: true });
    expect(await overflowing(page)).toEqual([]);
});

test('doubled text size does not push the lesson sideways', async ({ page }) => {
    for (const lesson of ['remainder', 'charts']) {
        await open(page, lesson);
        await page.addStyleTag({ content: 'html { font-size: 200%; }' });
        expect(await page.locator('.maths-page h1').evaluate((node) => Number.parseFloat(getComputedStyle(node).fontSize))).toBeGreaterThanOrEqual(36);
        expect(await overflowing(page), lesson).toEqual([]);
    }
});

for (const lesson of ['remainder', 'charts']) {
    test(`${lesson}: print leaves the menu out and puts the answers on a new page`, async ({ page }) => {
        await open(page, lesson, [1440, 900]);
        await expect(page.locator('.maths-contents')).toBeVisible();
        await expect(page.locator('.app-sidebar')).toBeVisible();
        await expect(page.locator('.maths-answers')).toBeHidden();
        await page.emulateMedia({ media: 'print' });

        for (const hidden of ['.app-sidebar', '.app-header', '.mobile-bottom-nav', '#cookieConsentBanner', '.maths-contents', '.maths-game', '.maths-more', '.dashboard-page-tile', '.maths-page [data-chip]', '.maths-page a.bg-brand-500', '.maths-page details >> nth=0']) {
            await expect(page.locator(hidden).first(), hidden).toBeHidden();
        }

        for (const strip of await page.locator(STRIPS).all()) {
            await expect(strip).toBeHidden();
        }

        const surface = await page.locator('.maths-page .dashboard-surface').evaluate((node) => {
            const { borderTopWidth, borderTopLeftRadius, boxShadow, overflow, minHeight } = getComputedStyle(node);

            return [borderTopWidth, borderTopLeftRadius, boxShadow, overflow, minHeight];
        });
        expect(surface).toEqual(['0px', '0px', 'none', 'visible', '0px']);
        await expect(page.locator('.maths-page h1')).toBeVisible();
        await expect(page.locator('.maths-page .dashboard-page-subtitle')).toBeVisible();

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
        const kept = await page.locator('#keyinroq > :is(.maths-row, p)').evaluateAll((nodes) => nodes.map((node) => getComputedStyle(node).breakAfter));
        expect(kept.length).toBeGreaterThan(0);
        expect(kept).toEqual(kept.map(() => 'avoid'));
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

const streams = (pdf) => [...pdf.matchAll(/stream\r?\n([\s\S]*?)\r?\nendstream/g)].flatMap(([, body]) => {
    try {
        return [inflateSync(Buffer.from(body, 'latin1')).toString('latin1')];
    } catch {
        return [];
    }
});

for (const [lesson, pages, glyphs] of [['remainder', 6, 2500], ['charts', 9, 4000]]) {
    test(`${lesson}: the printout holds the text and no more pages than before`, async ({ page }) => {
        for (const theme of ['light', 'dark']) {
            await decide(page, theme);
            await open(page, lesson, [1440, 900]);
            const pdf = (await page.pdf({ format: 'A4' })).toString('latin1');
            const written = streams(pdf).flatMap((body) => body.match(/<[0-9A-Fa-f]+>(?=[^<>\]]*(?:\]\s*TJ|<|\s*Tj))/g) ?? [])
                .reduce((sum, run) => sum + (run.length - 2) / 4, 0);

            expect(written, theme).toBeGreaterThan(glyphs);
            expect(pdf.match(/\/Type\s*\/Page\b(?!s)/g).length, theme).toBeLessThanOrEqual(pages);
        }
    });
}

const paintedInks = async (page, printBackground) => {
    const inks = streams((await page.pdf({ format: 'A4', printBackground })).toString('latin1'))
        .flatMap((body) => body.match(/(?:[\d.]+ ){3}(?:rg|RG)\b/g) ?? []);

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

            return Object.fromEntries(['h1', '.dashboard-page-subtitle', '.maths-row__lead p', '.maths-tasks .maths-task', '.maths-caption', '.maths-verdict__word']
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
    const list = document.querySelector('.maths-contents details');
    const summary = list.querySelector('summary').getBoundingClientRect();
    const first = document.querySelector('.maths-body > .maths-part').getBoundingClientRect();

    return {
        open: list.open,
        summary: summary.height,
        top: summary.top,
        first: first.bottom,
        example: document.querySelector('#namuna').getBoundingClientRect().top,
        links: [...list.querySelectorAll('a')].map((link) => link.getAttribute('href').slice(1)),
        parts: [...document.querySelectorAll('.maths-body section[id]')].map((node) => node.id),
    };
});

for (const lesson of ['remainder', 'charts']) {
    test(`${lesson}: the contents list is open on load on a computer`, async ({ page }) => {
        await open(page, lesson, [1440, 900]);

        expect((await contents(page)).open).toBe(true);
        await expect(page.locator('.maths-contents a').first()).toBeVisible();
    });

    test(`${lesson}: the contents list is closed on load on a phone`, async ({ page }) => {
        await open(page, lesson, [390, 844]);

        expect((await contents(page)).open).toBe(false);
        await expect(page.locator('.maths-contents a').first()).toBeHidden();
    });

    test(`${lesson}: the contents stand after the first block and lead to every part`, async ({ page }) => {
        await open(page, lesson);
        const narrow = await contents(page);

        expect(narrow.summary).toBeGreaterThanOrEqual(44);
        expect(narrow.top).toBeGreaterThanOrEqual(narrow.first);
        expect(narrow.top).toBeLessThan(narrow.example);
        expect(narrow.links).toEqual(['namuna', 'oxirgi-qadam', 'ozingiz', 'xato', 'mashqlar', 'oyin', 'keyinroq', 'oqituvchi', 'ota-ona']);
        expect(narrow.links).toEqual(narrow.parts);

        await page.locator('.maths-contents summary').click();
        await expect(page.locator('.maths-contents a').last()).toBeVisible();
        await page.locator('.maths-contents a[href="#xato"]').click();
        await expect.poll(() => page.evaluate(() => {
            const top = document.querySelector('#xato h2').getBoundingClientRect().top;
            const header = document.querySelector('.app-header').getBoundingClientRect().bottom;

            return top >= header && top < header + 120;
        })).toBe(true);

        await page.setViewportSize({ width: 1440, height: 900 });
        await expect.poll(async () => (await contents(page)).open).toBe(true);
        await page.setViewportSize({ width: 390, height: 844 });
        await expect.poll(async () => (await contents(page)).open).toBe(false);
    });

    test(`${lesson}: paper leaves room to write`, async ({ page }) => {
        await open(page, lesson, [1440, 900]);
        const freeHeight = () => page.evaluate(() => {
            const last = [...document.querySelectorAll('#ozingiz :is(p, img)')].filter((node) => node.checkVisibility()).at(-1);

            return document.querySelector('#xato h2').getBoundingClientRect().top - last.getBoundingClientRect().bottom
                - Number.parseFloat(getComputedStyle(document.querySelector('#xato')).marginTop);
        });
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

                    const { top, bottom } = focused.getBoundingClientRect();
                    const end = focused.matches('[data-maths-card] > a') ? Math.min(bottom, top + 44) : bottom;

                    return focused.closest('.maths-page') && {
                        name: focused.textContent.trim().slice(0, 40),
                        below: end - document.querySelector(selector).getBoundingClientRect().top,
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

for (const lesson of ['remainder', 'charts', 'with-lesson']) {
    test(`${lesson}: the solid button is free while the cookie notice is open`, async ({ page }) => {
        for (const size of [[360, 640], [390, 844]]) {
            await open(page, lesson, size);
            await expect(page.locator('#cookieConsentBanner')).toBeVisible();
            await expect.poll(() => page.evaluate(() => {
                const button = document.querySelector('.dashboard-surface-header a.bg-brand-500');
                const box = button.getBoundingClientRect();
                const [x, middle] = [box.left + box.width / 2, box.top + box.height / 2];

                return [box.top + 1, middle, box.bottom - 1].every((y) => button.contains(document.elementFromPoint(x, y)))
                    && document.querySelector('#cookieConsentBanner').getBoundingClientRect().top - box.bottom >= 16;
            }), size.join('x')).toBe(true);
        }
    });
}

test('the way to the slides stands in the head and in the last part only with a lesson', async ({ page }) => {
    for (const [lesson, links] of [['remainder', 0], ['with-lesson', 2]]) {
        await open(page, lesson, [1440, 900]);
        await expect(page.locator('.maths-page a[href="/uz/lessons/sinov"]')).toHaveCount(links);
    }

    await expect(page.locator('.dashboard-surface-header a[href="/uz/lessons/sinov"]')).toHaveCount(1);
    await expect(page.locator('.maths-more a[href="/uz/lessons/sinov"]')).toHaveCount(1);
});

const LOOK = ['fontSize', 'fontWeight', 'lineHeight', 'letterSpacing', 'color', 'backgroundColor', 'borderTopWidth', 'borderTopColor', 'borderTopLeftRadius', 'borderBottomRightRadius', 'boxShadow', 'paddingTop', 'paddingRight', 'paddingBottom', 'paddingLeft', 'columnGap', 'rowGap', 'display'];

const looks = (page, selectors) => page.evaluate(async ([wanted, look]) => {
    await Promise.all(document.getAnimations().map((animation) => animation.finished.catch(() => null)));

    return Object.fromEntries(Object.entries(wanted).map(([name, [selector, place = 0]]) => {
        const node = [...document.querySelectorAll(selector)].filter((found) => found.checkVisibility())[place];
        const style = getComputedStyle(node);

        return [name, Object.fromEntries(look.map((property) => [property, style[property]]))];
    }));
}, [selectors, LOOK]);

const HEAD = {
    surface: ['.dashboard-surface'],
    header: ['.dashboard-surface-header'],
    tile: ['.dashboard-page-tile'],
    title: ['h1'],
    description: ['.dashboard-page-subtitle'],
};
const TOPIC = {
    ...HEAD,
    body: ['.dashboard-surface-body'],
    chip: ['.dashboard-surface-header [data-chip]'],
    author: ['.dashboard-surface-header span.truncate'],
    solid: ['.dashboard-surface-header a.bg-brand-500'],
    outlined: ['.dashboard-surface-header a.border-gray-200'],
    heading: ['.dashboard-surface-body h2'],
};
const LIST = {
    ...HEAD,
    filters: ['[data-hub-filters-body]'],
    grade: ['[data-hub-filters-body] button[aria-haspopup]'],
    apply: ['[data-hub-filters-body] button[type="submit"]'],
    grid: ['.dashboard-surface-body > .grid'],
    card: ['.dashboard-surface-body article'],
    name: ['.dashboard-surface-body article h2'],
    summary: ['.dashboard-surface-body article h2 + p'],
    chip: ['.dashboard-surface-body [data-chip]'],
    author: ['.dashboard-surface-body [data-chip] ~ *, .dashboard-surface-body article span.truncate'],
    solid: ['.dashboard-surface-body article a.bg-brand-500'],
    outlined: ['.dashboard-surface-body article a.border-gray-200'],
};
const COLOURED = ['color', 'fontSize', 'fontWeight', 'lineHeight'];

for (const width of [390, 1440]) {
    for (const theme of ['light', 'dark']) {
        test(`the pages wear the look of the lesson pages at ${width} in ${theme}`, async ({ page }) => {
            await decide(page, theme);
            await page.emulateMedia({ colorScheme: theme, reducedMotion: 'reduce' });
            const read = async (fixture, key, selectors) => {
                await open(page, key, [width, 900], 'networkidle', fixture);

                if (selectors === LIST && width < 640) {
                    await page.locator('[data-hub-filters-toggle]').click();
                    await page.mouse.move(0, 0);
                }

                return looks(page, selectors);
            };

            const topic = await read(FIXTURE, 'with-lesson', { ...TOPIC, part: ['.maths-body section[id] h2'] });
            const lesson = await read(PATTERN, 'lesson', TOPIC);
            for (const { body } of [topic, lesson]) {
                delete body.color;
                delete body.lineHeight;
            }

            const { part, ...shared } = topic;
            const { heading, ...pattern } = lesson;
            const { heading: own, ...rest } = shared;
            expect(rest).toEqual(pattern);

            for (const found of [part, own]) {
                expect(COLOURED.map((name) => found[name])).toEqual(COLOURED.map((name) => heading[name]));
            }

            expect(await read(FIXTURE, 'list', LIST)).toEqual(await read(PATTERN, 'twelve', LIST));
            expect(await page.evaluate(() => document.documentElement.classList.contains('dark'))).toBe(theme === 'dark');
        });
    }
}

test('the filter of the list asks for the grade alone and opens closed on a phone', async ({ page }) => {
    await decide(page);
    await open(page, 'list', [390, 844]);
    const toggle = page.getByRole('button', { name: 'Filtrlar' });
    await expect(page.locator('[data-hub-filters-body]')).toBeHidden();
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    await toggle.click();
    await expect(page.getByRole('combobox')).toHaveCount(1);
    const apply = page.getByRole('button', { name: 'Filtrlash' });
    await expect(apply).toBeDisabled();
    await page.getByRole('combobox', { name: /Sinf/ }).click();
    await expect(page.getByRole('option')).toHaveText(['Barcha sinflar', '3-sinf', '4-sinf']);
    await page.getByRole('option', { name: '4-sinf' }).click();
    const [request] = await Promise.all([page.waitForRequest((sent) => sent.isNavigationRequest()), apply.click()]);

    expect(request.url()).toBe(`${ORIGIN}/uz/matematika?grade=4`);
});

test('a chosen grade shows its chip and can be taken away, with topics and without', async ({ page }) => {
    await decide(page);

    for (const [key, name, count] of [['list-grade', '3-sinf', 1], ['list-empty', '5-sinf', 0]]) {
        await open(page, key, [1440, 900]);
        await expect(page.locator('[data-maths-card]')).toHaveCount(count);
        await expect(page.getByRole('combobox', { name: /Sinf/ })).toHaveText(name);
        await expect(page.getByRole('link', { name: `${name} filtrini olib tashlash` })).toHaveAttribute('href', '/uz/matematika');
    }

    await expect(page.getByRole('heading', { name: "Bu sinf uchun hozircha mavzu yo'q" })).toBeVisible();
    await expect(page.locator('.dashboard-empty-state a')).toHaveAttribute('href', '/uz/matematika');
});

test('the whole card leads to its topic and the solid button to the game', async ({ page }) => {
    await decide(page);

    for (const [key, width] of [['list', 390], ['remainder', 1440]]) {
        await open(page, key, [width, 900]);
        const targets = await page.locator('[data-maths-card="jadval-va-diagramma"]').evaluate((card) => ['img', ':is(h2, h3)', ':is(h2, h3) + p', '[data-chip]', 'a.bg-brand-500', 'a.border'].map((selector) => {
            const node = card.querySelector(selector);
            node.scrollIntoView({ block: 'center' });
            const box = node.getBoundingClientRect();

            return new URL(document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2).closest('a').href).pathname;
        }));

        expect(targets).toEqual([...Array(4).fill('/uz/matematika/jadval-va-diagramma'), expect.stringMatching(/^\/uz\/games\/jeopardy\//), '/uz/matematika/jadval-va-diagramma']);
    }
});

test('a cover is light, shaped sixteen to nine and loads late on a topic page', async ({ page }) => {
    await decide(page);

    for (const [key, loading, count] of [['list', 'auto', 2], ['middle', 'lazy', 1]]) {
        await open(page, key, [1440, 900]);
        const covers = await page.locator(COVERS).evaluateAll((images) => Promise.all(images.map(async (image) => {
            const loading = image.getAttribute('loading') ?? 'auto';
            image.loading = 'eager';
            await image.decode();

            return { loading, src: new URL(image.src).pathname, natural: [image.naturalWidth, image.naturalHeight], alt: image.alt };
        })));
        expect(covers.length).toBeGreaterThanOrEqual(count);

        for (const cover of covers) {
            expect(cover).toMatchObject({ loading, natural: [640, 360], alt: '' });
            expect(statSync(path.join(ROOT, 'public', cover.src)).size).toBeLessThanOrEqual(40000);
        }
    }
});

test('a topic page asks for no cover before it is scrolled', async ({ page }) => {
    const covers = [];
    page.on('request', (request) => request.url().includes('-cover-') && covers.push(request.url()));
    await decide(page);
    await open(page, 'charts', [1440, 900]);
    await loadPictures(page);

    expect(covers).toEqual([]);
});

for (const theme of ['light', 'dark']) {
    test(`text on the screen keeps its contrast in ${theme}`, async ({ page }) => {
        await decide(page, theme);
        await page.emulateMedia({ colorScheme: theme, reducedMotion: 'reduce' });

        for (const key of ['with-lesson', 'charts', 'draft', 'list-mixed', 'list-draft', 'list-empty']) {
            await open(page, key, [1440, 900], 'networkidle');
            await page.locator('.dashboard-page details').evaluateAll((nodes) => nodes.forEach((node) => {
                node.open = true;
            }));
            const weak = await page.evaluate(() => {
                const canvas = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
                const rgb = (value) => {
                    canvas.clearRect(0, 0, 1, 1);
                    canvas.fillStyle = value;
                    canvas.fillRect(0, 0, 1, 1);

                    return [...canvas.getImageData(0, 0, 1, 1).data];
                };
                const light = (parts) => parts.slice(0, 3)
                    .map((part) => (part / 255 <= 0.03928 ? part / 255 / 12.92 : ((part / 255 + 0.055) / 1.055) ** 2.4))
                    .reduce((sum, part, index) => sum + part * [0.2126, 0.7152, 0.0722][index], 0);
                const ground = (node) => {
                    for (let at = node; at; at = at.parentElement) {
                        const colour = rgb(getComputedStyle(at).backgroundColor);

                        if (colour[3] === 255) {
                            return colour;
                        }
                    }

                    return [255, 255, 255];
                };

                return [...document.querySelectorAll('.dashboard-page *')]
                    .filter((node) => node.checkVisibility({ visibilityProperty: true }) && ! node.closest(':disabled') && [...node.childNodes].some((child) => child.nodeType === 3 && child.data.trim()))
                    .map((node) => {
                        const pair = [light(rgb(getComputedStyle(node).color)), light(ground(node))].sort((a, b) => b - a);

                        return [node.textContent.trim(), (pair[0] + 0.05) / (pair[1] + 0.05)];
                    })
                    .filter(([, contrast]) => contrast < 4.5);
            });

            expect(weak, key).toEqual([]);
        }
    });
}
