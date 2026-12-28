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
const hub = JSON.parse(readFileSync(path.join(ROOT, 'tests/browser/support/game-hub-page.fixture.json'), 'utf8'));
const CONSENT_VERSION = /var consentVersion = "([^"]+)"/.exec(fixture.frame)[1];

const pageOf = (key) => (key === 'hub' ? hub.html.replace(/<!--vite:([^>]*)-->/g, (_, list) => viteTags(list.split(','))) : [
    '<!DOCTYPE html><html lang="uz" class="h-full"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">',
    viteTags(fixture.entries),
    fixture.scene,
    '</head><body class="h-full">',
    fixture.frame.replace('__PAGE__', () => fixture.pages[key]),
    '</body></html>',
].join('\n'));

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

        if (url.pathname === '/hub' || fixture.pages[url.pathname.slice(1)]) {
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

const LISTS = Object.keys(fixture.pages).filter((key) => fixture.pages[key].includes('data-hub-filters-body'));
const lessonsOf = (key) => (fixture.pages[key].match(/data-lesson-card=/g) ?? []).length;

const overflow = (page) => page.evaluate(() => {
    const main = document.querySelector('.app-shell-main');
    const surface = document.querySelector('.dashboard-surface');
    const strip = surface.querySelector('.lessons-slides');
    const edge = surface.getBoundingClientRect().right;
    const shown = (node) => node.checkVisibility() && !strip?.contains(node);

    return {
        page: document.documentElement.scrollWidth - document.documentElement.clientWidth,
        main: main.scrollWidth - main.clientWidth,
        beyond: [...surface.querySelectorAll('*')]
            .filter((node) => shown(node) && node.getBoundingClientRect().right > edge + 1)
            .map((node) => node.className || node.tagName),
        cut: [...surface.querySelectorAll('h1, h2, h3, a, button, [data-chip] span')]
            .filter((node) => shown(node) && (node.scrollWidth > node.clientWidth + 1) && getComputedStyle(node).display !== 'inline')
            .map((node) => node.textContent.trim()),
    };
});

for (const key of Object.keys(fixture.pages)) {
    test(`${key} fits every width`, async ({ page }) => {
        await page.setViewportSize({ width: 320, height: 740 });
        await open(page, key);

        for (const width of WIDTHS) {
            await page.setViewportSize({ width, height: 800 });
            await expect.poll(() => overflow(page), { message: `${key} at ${width}` }).toEqual({ page: 0, main: 0, beyond: [], cut: [] });
        }
    });

    test(`${key} has one main heading and one solid button for each lesson`, async ({ page }) => {
        await open(page, key);

        await expect(page.locator('.dashboard-page h1')).toHaveCount(1);
        await expect(page.locator('.dashboard-page a.bg-brand-500')).toHaveCount(lessonsOf(key) + (LISTS.includes(key) ? 0 : 1));
    });
}

const LOOK = ['fontSize', 'fontWeight', 'lineHeight', 'letterSpacing', 'color', 'backgroundColor', 'borderTopWidth', 'borderTopColor', 'borderTopLeftRadius', 'borderBottomRightRadius', 'boxShadow', 'paddingTop', 'paddingRight', 'paddingBottom', 'paddingLeft', 'columnGap', 'rowGap', 'display'];

const structure = (page) => page.evaluate((look) => {
    const surface = document.querySelector('.dashboard-surface');
    const card = [...surface.querySelectorAll('article')].find((node) => node.checkVisibility() && node.querySelector('[data-chip]'));
    const filters = surface.querySelector('[data-hub-filters-body]');
    const chip = card.querySelector('[data-chip]');
    const chips = chip.parentElement;
    const [solid, outlined] = card.lastElementChild.lastElementChild.querySelectorAll('a');
    const parts = {
        surface,
        head: surface.querySelector('.dashboard-surface-header'),
        tile: surface.querySelector('.dashboard-page-tile'),
        title: surface.querySelector('h1'),
        subtitle: surface.querySelector('.dashboard-page-subtitle'),
        filters,
        toggle: surface.querySelector('[data-hub-filters-toggle]'),
        label: filters.querySelector('span'),
        grade: filters.querySelectorAll('button[aria-haspopup]')[0],
        subject: filters.querySelectorAll('button[aria-haspopup]')[1],
        apply: filters.querySelector('button[type="submit"]'),
        reset: filters.querySelector('[data-hub-reset]'),
        body: card.closest('.dashboard-surface-body'),
        grid: card.parentElement,
        card,
        picture: card.querySelector('img').parentElement,
        text: card.lastElementChild,
        name: card.querySelector('h2'),
        summary: card.querySelector('h2 + p'),
        chips,
        chip,
        author: chips.nextElementSibling,
        solid,
        outlined,
    };
    const box = (node) => node.getBoundingClientRect();

    return {
        ...Object.fromEntries(Object.entries(parts).map(([name, node]) => {
            const style = getComputedStyle(node);

            return [name, Object.fromEntries(look.map((property) => [property, style[property]]))];
        })),
        columns: getComputedStyle(parts.grid).gridTemplateColumns.split(' ').length,
        widths: ['surface', 'filters', 'card', 'solid', 'outlined', 'toggle'].map((name) => Math.round(box(parts[name]).width)),
        heights: ['toggle', 'grade', 'subject', 'apply', 'reset', 'chip', 'author', 'solid', 'outlined'].map((name) => Math.round(box(parts[name]).height)),
        shape: (box(parts.picture).width / box(parts.picture).height).toFixed(1),
    };
}, LOOK);

for (const width of [390, 1440]) {
    for (const theme of ['light', 'dark']) {
        test(`the list is built as a game hub at ${width} in ${theme}`, async ({ page }) => {
            const read = async (key) => {
                await page.setViewportSize({ width, height: 900 });
                await open(page, key, { theme });
                await expect(page.locator('[data-hub-filters-body]')).toBeVisible({ visible: width >= 640 });

                if (width < 640) {
                    await page.locator('[data-hub-filters-toggle]').click();
                    await page.mouse.move(0, 0);
                }

                await page.evaluate(() => Promise.all(document.getAnimations().map((animation) => animation.finished.catch(() => null))));

                return structure(page);
            };
            const pattern = await read('hub');
            const list = await read('twelve');

            expect(pattern.columns).toBe(width < 640 ? 1 : 3);
            expect(list).toEqual(pattern);
        });
    }
}

test('the filter opens the subject after the grade and leads to the same address as before', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await open(page, 'twelve');
    const [grade, subject] = [page.getByRole('combobox', { name: /Sinf/ }), page.getByRole('combobox', { name: /Fan/ })];
    const apply = page.getByRole('button', { name: 'Filtrlash' });

    await expect(subject).toBeDisabled();
    await expect(apply).toBeDisabled();
    await grade.click();
    await expect(page.getByRole('option')).toHaveText(['Barcha sinflar', '1-sinf', '2-sinf', '3-sinf', '4-sinf']);
    await page.getByRole('option', { name: '3-sinf' }).click();
    await subject.click();
    await expect(page.getByRole('option')).toHaveText(['Fanni tanlang', 'Matematika', 'Ona tili', "O'qish"]);
    await page.getByRole('option', { name: 'Matematika' }).click();
    const [request] = await Promise.all([page.waitForRequest((sent) => sent.isNavigationRequest()), apply.click()]);

    expect(request.url()).toBe(`${ORIGIN}/uz/lessons?grade=3&subject=matematika`);
});

test('a subject without a grade shows its chip and can be taken away', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await open(page, 'subject');
    const chip = page.getByRole('link', { name: 'Ona tili filtrini olib tashlash' });

    await expect(page.locator('[data-lesson-card]')).toHaveCount(4);
    await expect(chip).toBeVisible();
    await expect(chip).toHaveAttribute('href', '/uz/lessons');
    await expect(page.getByRole('button', { name: 'Filtrlash' })).toBeDisabled();
    const [request] = await Promise.all([page.waitForRequest((sent) => sent.isNavigationRequest()), page.getByRole('button', { name: 'Tozalash' }).click()]);

    expect(request.url()).toBe(`${ORIGIN}/uz/lessons`);
});

test('the filter works with the keyboard and stays closed on a phone until it is asked for', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await open(page, 'twelve');
    const toggle = page.getByRole('button', { name: 'Filtrlar' });

    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    await toggle.focus();
    await page.keyboard.press('Enter');
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');
    await page.keyboard.press('Tab');
    await expect(page.getByRole('combobox', { name: /Sinf/ })).toBeFocused();
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('Enter');
    await expect(page.getByRole('combobox', { name: /Sinf/ })).toHaveText('1-sinf');
    await expect(page.getByRole('combobox', { name: /Fan/ })).toBeEnabled();
});

test('the whole card leads to the lesson and its solid button to the presenter', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await open(page, 'one');
    const targets = await page.locator('[data-lesson-card]').evaluate((card) => ['img', 'h2', 'h2 + p', '[data-chip]', 'a.bg-brand-500', 'a.border'].map((selector) => {
        const node = card.querySelector(selector);
        node.scrollIntoView({ block: 'center' });
        const box = node.getBoundingClientRect();

        return new URL(document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2).closest('a').href).pathname;
    }));

    expect(targets).toEqual([...Array(4).fill('/uz/lessons/sinov-3'), '/uz/lessons/sinov-3/present', '/uz/lessons/sinov-3']);
});

for (const theme of ['light', 'dark']) {
    test(`text keeps its contrast in ${theme}`, async ({ page }) => {
        for (const key of ['hard', 'full', 'draft', 'empty', 'subject', 'hard-lesson', 'picture-gone']) {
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

                return [...document.querySelectorAll('.dashboard-page *')]
                    .filter((node) => node.checkVisibility({ visibilityProperty: true }) && !node.closest(':disabled') && [...node.childNodes].some((child) => child.nodeType === 3 && child.data.trim()))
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

    test(`the keyboard focus is seen on every link in ${theme}`, async ({ page }) => {
        for (const key of ['empty', 'one', 'full']) {
            await open(page, key, { theme });
            await page.keyboard.press('Tab');

            for (const link of await page.locator('.dashboard-surface a:visible').all()) {
                await link.focus();
                await expect.poll(() => link.evaluate((node) => {
                    const style = getComputedStyle(node);

                    return (style.outlineStyle !== 'none' && parseFloat(style.outlineWidth) >= 2) || / [24]px(,|$)/.test(style.boxShadow);
                }), { message: `${key}: ${await link.textContent()}` }).toBe(true);
            }
        }
    });
}

test('every target of a finger is large enough', async ({ page }) => {
    const shared = '[data-hub-filters-toggle], .dashboard-page-tile--back, [data-hub-filters-body] li a';

    for (const width of [360, 1440]) {
        await page.setViewportSize({ width, height: 740 });

        for (const key of ['hard', 'full', 'lesson', 'empty']) {
            await open(page, key);

            const small = await page.locator('.dashboard-surface :is(a, button):visible').evaluateAll((links, common) => links
                .filter((link) => !link.closest('.lessons-slides') && link.getBoundingClientRect().height < (link.matches(common) ? 40 : 44))
                .map((link) => link.textContent.trim()), shared);

            expect(small, key).toEqual([]);
        }
    }
});

test('a topic of thirty-two letters stands whole', async ({ page }) => {
    const whole = (topic) => topic.evaluate((node) => {
        const range = document.createRange();
        range.selectNodeContents(node);
        const box = node.closest('article, .dashboard-surface').getBoundingClientRect();
        const own = node.getBoundingClientRect();

        return [...range.getClientRects()].every((line) => line.left >= box.left && line.right <= box.right && line.bottom <= own.bottom + 1);
    });

    for (const width of [320, 390, 768, 1024, 1440]) {
        await page.setViewportSize({ width, height: 800 });
        await open(page, 'hard');
        expect(await whole(page.locator('[data-lesson-card="sinov-2"] h2')), `${width}`).toBe(true);
        await open(page, 'hard-lesson');
        expect(await whole(page.locator('h1')), `${width}`).toBe(true);
    }
});

test('a summary cut in the head stands whole below it and never twice when it fits', async ({ page }) => {
    for (const [width, key, below] of [[320, 'hard-lesson', true], [390, 'hard-lesson', true], [1440, 'hard-lesson', false], [1440, 'lesson', false]]) {
        await page.setViewportSize({ width, height: 800 });
        await open(page, key);
        const head = page.locator('.dashboard-page-subtitle');
        const summary = page.locator('[data-lesson-summary]');

        expect(await head.evaluate((node) => node.scrollHeight > node.clientHeight + 1), `${key} at ${width}`).toBe(below);
        await expect(summary).toBeVisible({ visible: below });
        await expect(summary).toHaveText(await head.textContent());
        expect(await summary.evaluate((node) => node.scrollHeight <= node.clientHeight)).toBe(true);
    }

    await page.setViewportSize({ width: 390, height: 800 });
    await expect(page.locator('[data-lesson-summary]')).toBeVisible();
});

test('a lesson without a picture keeps the shape of its card', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await open(page, 'hard');
    const shapes = await page.locator('[data-lesson-card] .aspect-\\[16\\/9\\]').evaluateAll((boxes) => boxes.map((box) => `${box.offsetWidth}x${box.offsetHeight}`));

    await expect(page.locator('[data-lesson-card="rasmsiz"] img')).toHaveCount(0);
    expect(shapes).toHaveLength(13);
    expect(new Set(shapes).size).toBe(1);
    expect(await page.locator('.dashboard-page img').evaluateAll((pictures) => pictures.filter((picture) => picture.complete && picture.naturalWidth === 0).length)).toBe(0);
});

test('the start button stands in the first view of the lesson page', async ({ page }) => {
    for (const [width, height] of [[390, 844], [768, 1024], [1024, 768], [1366, 641], [1440, 900]]) {
        await page.setViewportSize({ width, height });
        await open(page, 'hard-lesson');

        for (const button of await page.locator('.dashboard-surface-header .min-h-11').all()) {
            await expect(button).toBeInViewport({ ratio: 1 });
            const [box, head] = [await button.boundingBox(), await page.locator('.dashboard-surface-header').boundingBox()];
            expect(width < 640 ? Math.round(head.width - box.width) : 0).toBeLessThanOrEqual(34);
        }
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
        const cards = page.locator('[data-lesson-card] img');

        await expect(cards).toHaveCount(12);
        expect(await cards.evaluateAll((pictures) => pictures.filter((picture) => !picture.getAttribute('width') || !picture.getAttribute('height')).length)).toBe(0);
        expect(await cards.evaluateAll((pictures) => pictures.map((picture) => picture.loading))).toEqual([...Array(4).fill('auto'), ...Array(8).fill('lazy')]);
        const wide = loaded.filter(([file]) => !file.includes('/cards/'));
        const visible = await cards.evaluateAll((pictures) => pictures
            .filter((picture) => picture.getBoundingClientRect().top < window.innerHeight)
            .map((picture) => new URL(picture.src).pathname));
        const first = loaded.filter(([file]) => visible.includes(file)).reduce((sum, [, bytes]) => sum + bytes, 0) / KB;

        expect(wide).toEqual([]);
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
