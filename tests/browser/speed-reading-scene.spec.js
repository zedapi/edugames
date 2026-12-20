import { existsSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { BUILD_DIR, ROOT, viteTags } from './support/play-page.mjs';

/**
 * The reading board painted on the owner's illustrated scene, measured on the shipped
 * markup and the shipped declarations (tests/browser/support/speed-reading-board.fixture.json,
 * kept equal to the Blade render by SpeedReadingBoardFixtureTest). What it guards: the
 * page now ships media, so one plate per view and its byte budget are assertions, not
 * assumptions; and the text that used to sit on a flat field now sits over an
 * illustration, so its ground is asserted rather than eyeballed.
 */
const ORIGIN = 'https://speed-reading-scene.test';
const TYPES = { '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.png': 'image/png', '.webp': 'image/webp', '.woff2': 'font/woff2', '.woff': 'font/woff', '.mp3': 'audio/mpeg' };
const FIXTURE = JSON.parse(readFileSync(new URL('./support/speed-reading-board.fixture.json', import.meta.url), 'utf8'));

// The budget this page's media is held to, raw bytes, one plate per view.
const BUDGET = { wide: 60000, narrow: 50000 };
const SCENE = /\/images\/games\/speed-reading\/scene-[a-z-]+\.webp$/;

const page = (locale, theme) => `<!doctype html><html lang="${locale}" class="h-full${theme === 'dark' ? ' dark' : ''}"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="harness">
<title>reading scene harness</title>
${viteTags(FIXTURE.entries)}
${FIXTURE.scene}
</head><body class="h-full${theme === 'dark' ? ' dark bg-gray-900' : ''}">${FIXTURE.boards[locale]}</body></html>`;

const serve = (locale, theme, plates) => (route) => {
    const url = new URL(route.request().url());

    if (url.origin !== ORIGIN) {
        return route.abort();
    }

    if (url.pathname === '/' || url.pathname.startsWith('/uz/games/speed-reading')) {
        return route.fulfill({ status: 200, contentType: 'text/html', body: page(locale, theme) });
    }

    const file = url.pathname.startsWith('/build/')
        ? path.join(BUILD_DIR, url.pathname.slice('/build/'.length))
        : path.join(ROOT, 'public', url.pathname);

    if (existsSync(file) && statSync(file).isFile()) {
        const body = readFileSync(file);

        if (SCENE.test(url.pathname)) {
            plates.push({ path: url.pathname, bytes: body.length });
        }

        return route.fulfill({ status: 200, contentType: TYPES[path.extname(file)] || 'application/octet-stream', body });
    }

    return route.fulfill({ status: 404, body: '' });
};

async function open(page, { locale = 'uz', theme = 'light', width = 1280, height = 900 } = {}) {
    const plates = [];

    await page.setViewportSize({ width, height });
    await page.context().route('**/*', serve(locale, theme, plates));
    // The shipped page decides the theme in `partials.theme-boot` from this key, and
    // app.js keeps `html.dark` in step with it; a class written into the harness markup
    // alone is reverted the moment the bundle boots.
    await page.addInitScript((mode) => window.localStorage.setItem('edugames:theme', mode), theme);
    await page.emulateMedia({ colorScheme: theme });
    await page.goto(`${ORIGIN}/`);
    await page.waitForFunction(() => Boolean(document.querySelector('.sread-board')?._x_dataStack));
    await page.evaluate(() => document.fonts.ready);
    // The layer is painted from a custom property, so the request is made after style
    // resolution rather than during parsing.
    await page.waitForFunction(() => getComputedStyle(document.querySelector('.sread-board'), '::before').backgroundImage.includes('scene-'));

    return plates;
}

const layer = (page) => page.evaluate(() => {
    const style = getComputedStyle(document.querySelector('.sread-board'), '::before');

    return {
        image: style.backgroundImage,
        position: style.position,
        size: style.backgroundSize,
        zIndex: style.zIndex,
    };
});

for (const [theme, plate] of [['light', 'scene-day.webp'], ['dark', 'scene-night.webp']]) {
    test(`the wide board paints the ${theme} plate, once, inside its budget`, async ({ page }) => {
        const plates = await open(page, { theme });
        const painted = await layer(page);

        expect(painted.image).toContain(plate);
        expect(painted.image).not.toContain('-sm.webp');
        expect(painted.position).toBe('fixed');
        expect(painted.size).toBe('cover');

        expect(plates.map((entry) => entry.path)).toEqual([`/images/games/speed-reading/${plate}`]);
        expect(plates[0].bytes).toBeLessThanOrEqual(BUDGET.wide);
    });
}

for (const [theme, plate] of [['light', 'scene-day-sm.webp'], ['dark', 'scene-night-sm.webp']]) {
    test(`the phone board paints the ${theme} small plate, once, inside its budget`, async ({ page }) => {
        const plates = await open(page, { theme, width: 390, height: 844 });
        const painted = await layer(page);

        expect(painted.image).toContain(plate);
        expect(plates.map((entry) => entry.path)).toEqual([`/images/games/speed-reading/${plate}`]);
        expect(plates[0].bytes).toBeLessThanOrEqual(BUDGET.narrow);
    });
}

// The owner's composition puts one child against each edge of the plate, in its
// bottom band. A phone shows that band only if the plate is cropped nowhere
// horizontally and the band's top edge lands inside the viewport, so this measures
// the rendered geometry rather than asserting the file name.
const SCENE_BAND = 576 / 2560;

for (const [width, height] of [[320, 800], [360, 800], [390, 844], [430, 932]]) {
    test(`both children are on screen at ${width}x${height}`, async ({ page }) => {
        await open(page, { width, height });

        const painted = await page.evaluate(async (band) => {
            const style = getComputedStyle(document.querySelector('.sread-board'), '::before');
            const url = style.backgroundImage.slice(style.backgroundImage.indexOf('"') + 1, style.backgroundImage.lastIndexOf('"'));
            const plate = new Image();
            plate.src = url;
            await plate.decode();

            const view = { w: window.innerWidth, h: window.innerHeight };
            const scale = Math.max(view.w / plate.naturalWidth, view.h / plate.naturalHeight);
            const rendered = { w: plate.naturalWidth * scale, h: plate.naturalHeight * scale };

            return {
                anchor: style.backgroundPosition,
                sideCrop: Math.round(rendered.w - view.w),
                bandTop: Math.round(view.h - rendered.h * band),
            };
        }, SCENE_BAND);

        expect(painted.anchor).toBe('50% 100%');
        expect(painted.sideCrop).toBe(0);
        expect(painted.bandTop).toBeGreaterThanOrEqual(0);
    });
}

test('the board chrome stays above the scene', async ({ page }) => {
    await open(page);
    // The start dialog owns the `ready` phase and covers the board until it is answered.
    await page.evaluate(() => Object.assign(document.querySelector('.sread-board')._x_dataStack[0], { prepareOpen: false, phase: 'running' }));
    await page.waitForFunction(() => ! document.querySelector('[role="dialog"]:not([style*="display: none"])'));

    const stacking = await page.evaluate(() => {
        const read = (selector) => {
            const style = getComputedStyle(document.querySelector(selector));

            return { position: style.position, zIndex: style.zIndex };
        };
        const surface = document.querySelector('.sread-surface').getBoundingClientRect();
        const hit = document.elementFromPoint(surface.left + surface.width / 2, surface.top + surface.height / 2);

        return {
            layer: getComputedStyle(document.querySelector('.sread-board'), '::before').zIndex,
            stage: read('.sread-stage'),
            topbar: read('.game-play-topbar'),
            controls: read('.sread-controls'),
            overSurface: Boolean(hit?.closest('.sread-surface')),
        };
    });

    expect(stacking.layer).toBe('0');
    expect(stacking.stage).toEqual({ position: 'relative', zIndex: '1' });
    expect(Number(stacking.topbar.zIndex)).toBeGreaterThan(0);
    expect(Number(stacking.controls.zIndex)).toBeGreaterThan(0);
    expect(stacking.overSurface).toBe(true);
});

for (const theme of ['light', 'dark']) {
    test(`every line over the ${theme} scene carries its own ground`, async ({ page }) => {
        await open(page, { theme });
        await page.evaluate(() => {
            // The hint only exists while the reading runs.
            Object.assign(document.querySelector('.sread-board')._x_dataStack[0], { phase: 'running' });
        });
        await page.waitForFunction(() => {
            const hint = document.querySelector('.sread-hint');

            return hint && getComputedStyle(hint).display !== 'none';
        });

        const lines = await page.evaluate(() => {
            // Chromium serializes a color-mix() result as `color(srgb r g b / a)` with
            // 0-1 channels, and everything else as `rgb()`/`rgba()`: a parser that knows
            // only the second form reads the first channel as the alpha.
            const parse = (value) => {
                const numbers = (value.match(/-?[\d.]+(?:e-?\d+)?/g) || []).map(Number);
                const scale = value.startsWith('color(') ? 255 : 1;
                const [r, g, b] = numbers.slice(0, 3).map((channel) => channel * scale);

                return [r, g, b, numbers.length > 3 ? numbers[3] : 1];
            };
            const channel = (c) => {
                const v = c / 255;

                return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4;
            };
            const luminance = ([r, g, b]) => 0.2126 * channel(r) + 0.7152 * channel(g) + 0.0722 * channel(b);
            const ratio = (fg, bg) => {
                const [a, b] = [luminance(fg) + 0.05, luminance(bg) + 0.05].sort((x, y) => y - x);

                return a / b;
            };

            return ['.sread-notice', '.sread-hint'].map((selector) => {
                const node = document.querySelector(selector);
                const style = getComputedStyle(node);
                const bg = parse(style.backgroundColor);
                const fg = parse(style.color);

                return {
                    selector,
                    alpha: bg[3],
                    contrast: Math.round(ratio(fg, bg) * 100) / 100,
                };
            });
        });

        for (const line of lines) {
            expect(line, line.selector).toMatchObject({ alpha: 1 });
            expect(line.contrast, line.selector).toBeGreaterThanOrEqual(4.5);
        }
    });
}

test('the printed sheet carries the passage and nothing else', async ({ page }) => {
    await open(page);
    await page.emulateMedia({ media: 'print' });

    const sheet = await page.evaluate(() => {
        const hidden = (selector) => getComputedStyle(document.querySelector(selector)).display === 'none';

        return {
            layer: getComputedStyle(document.querySelector('.sread-board'), '::before').display,
            topbar: hidden('.game-play-topbar'),
            controls: hidden('.sread-controls'),
            paragraph: getComputedStyle(document.querySelector('.sread-paragraph')).display,
            word: getComputedStyle(document.querySelector('.sread-word')).backgroundImage,
        };
    });

    expect(sheet).toMatchObject({ layer: 'none', topbar: true, controls: true, paragraph: 'block', word: 'none' });
});

for (const locale of ['uz', 'de']) {
    test(`the scene adds no sideways scroll at 320px in ${locale}`, async ({ page }) => {
        await open(page, { locale, width: 320, height: 720 });
        await page.evaluate(() => {
            Object.assign(document.querySelector('.sread-board')._x_dataStack[0], { phase: 'running' });
        });

        const overflowing = await page.evaluate(() => [...document.querySelectorAll('.sread-board, .sread-board *')]
            .filter((node) => node.scrollWidth > node.clientWidth + 1 && getComputedStyle(node).overflowX === 'visible')
            .map((node) => `${node.className || node.tagName}: ${node.scrollWidth} > ${node.clientWidth}`));

        expect(overflowing).toEqual([]);
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
    });
}
