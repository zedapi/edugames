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

// The budget this page's media is held to, raw bytes, one plate per view. Keyed on
// orientation, because that is what picks the plate: a 740px-wide landscape phone takes
// the wide plate and a width-keyed budget would score it against the portrait ceiling.
const BUDGET = { landscape: 60000, portrait: 50000 };
const SCENE = /\/images\/games\/speed-reading\/scene-[a-z-]+\.webp$/;

const page = (locale, theme) => `<!doctype html><html lang="${locale}" class="h-full${theme === 'dark' ? ' dark' : ''}"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="harness">
<title>reading scene harness</title>
${viteTags(FIXTURE.entries)}
${FIXTURE.scene}
</head><body class="h-full${theme === 'dark' ? ' dark bg-gray-900' : ''}">${FIXTURE.consents[locale]}${FIXTURE.boards[locale]}</body></html>`;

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

    // app.js owns the theme class, so a dark case that never got one would measure the
    // light board and pass for the wrong reason.
    expect(await page.evaluate(() => document.documentElement.classList.contains('dark'))).toBe(theme === 'dark');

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
        expect(painted.position).toBe('fixed');
        expect(painted.size).toBe('cover');

        expect(plates.map((entry) => entry.path)).toEqual([`/images/games/speed-reading/${plate}`]);
        expect(plates[0].bytes).toBeLessThanOrEqual(BUDGET.landscape);
    });
}

for (const [theme, plate] of [['light', 'scene-day-portrait.webp'], ['dark', 'scene-night-portrait.webp']]) {
    test(`the phone board paints the ${theme} small plate, once, inside its budget`, async ({ page }) => {
        const plates = await open(page, { theme, width: 390, height: 844 });
        const painted = await layer(page);

        expect(painted.image).toContain(plate);
        expect(plates.map((entry) => entry.path)).toEqual([`/images/games/speed-reading/${plate}`]);
        expect(plates[0].bytes).toBeLessThanOrEqual(BUDGET.portrait);
    });
}

// The owner's composition puts one child against each edge of the plate, in its bottom
// band, and the page's own action strip is opaque and sits on that same edge. So this
// measures the band against the strip, with the consent notice standing, which is the
// state a first-time visitor is in and the one the bottom-bar rules require (retro-114):
// a band that is on screen but behind the strip is the defect this plate exists to fix.
const PLATE = { w: 1024, h: 2560, scene: 576 };

for (const [width, height] of [[320, 800], [360, 800], [390, 844], [430, 932], [768, 1024], [820, 1180]]) {
    test(`both children clear the action strip at ${width}x${height}`, async ({ page }) => {
        await open(page, { width, height });
        await page.waitForFunction(() => {
            const notice = document.getElementById('cookieConsentBanner');

            return notice && ! notice.hidden && getComputedStyle(document.documentElement).getPropertyValue('--sread-controls-height').trim() !== '';
        });

        const painted = await page.evaluate(async (plate) => {
            const style = getComputedStyle(document.querySelector('.sread-board'), '::before');
            const url = style.backgroundImage.slice(style.backgroundImage.indexOf('"') + 1, style.backgroundImage.lastIndexOf('"'));
            const image = new Image();
            image.src = url;
            await image.decode();

            // The layer stops where the strip starts, so the box it covers is the viewport
            // minus that band; everything below is painted by the opaque strip itself.
            const lift = parseFloat(style.bottom) || 0;
            const box = { w: window.innerWidth, h: window.innerHeight - lift };
            const scale = Math.max(box.w / image.naturalWidth, box.h / image.naturalHeight);
            const band = image.naturalHeight * scale * (plate.scene / plate.h);

            return {
                natural: [image.naturalWidth, image.naturalHeight],
                anchor: style.backgroundPosition,
                sideCrop: Math.round(image.naturalWidth * scale - box.w),
                bandTop: Math.round(box.h - band),
                bandBottom: Math.round(box.h),
                stripTop: Math.round(document.querySelector('.sread-controls').getBoundingClientRect().top),
                noticeStanding: ! document.getElementById('cookieConsentBanner').hidden,
            };
        }, PLATE);

        // The band fraction above is a fact about the shipped file; a re-export at another
        // size would make it measure a band that is not there.
        expect(painted.natural).toEqual([PLATE.w, PLATE.h]);
        expect(painted.noticeStanding).toBe(true);
        expect(painted.anchor).toBe('50% 100%');
        expect(painted.sideCrop).toBe(0);
        expect(painted.bandTop).toBeGreaterThanOrEqual(0);
        expect(painted.bandBottom).toBeLessThanOrEqual(painted.stripTop);
    });
}

// Once the notice is acknowledged the strip shrinks to its own height, and that is the
// state the screen spends its life in: the scene then has to be where the reader can
// actually see it, which means clear of the passage card as well as of the strip.
for (const [width, height] of [[360, 800], [390, 844], [430, 932]]) {
    test(`the scene is visible between the card and the strip at ${width}x${height}`, async ({ page }) => {
        await open(page, { width, height });
        // The notice's own accept control, through its own handler. The hit test is not
        // the subject here and the banner animates in, so the event is dispatched rather
        // than aimed; what is measured is the layout the handler leaves behind.
        await page.locator('[data-cookie-consent="accept"]').dispatchEvent('click');
        await page.waitForFunction(() => document.getElementById('cookieConsentBanner').hidden);
        // The strip publishes its height from a ResizeObserver, so the layer follows the
        // dismissal one frame later; measuring before that reads the first-visit layout.
        await page.waitForFunction(() => {
            const published = parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--sread-controls-height'));

            return Math.abs(published - document.querySelector('.sread-controls').getBoundingClientRect().height) < 1.5;
        });

        const painted = await page.evaluate(async (scene) => {
            const style = getComputedStyle(document.querySelector('.sread-board'), '::before');
            const url = style.backgroundImage.slice(style.backgroundImage.indexOf('"') + 1, style.backgroundImage.lastIndexOf('"'));
            const image = new Image();
            image.src = url;
            await image.decode();

            const lift = parseFloat(style.bottom) || 0;
            const box = { w: window.innerWidth, h: window.innerHeight - lift };
            const scale = Math.max(box.w / image.naturalWidth, box.h / image.naturalHeight);

            return {
                bandTop: Math.round(box.h - image.naturalHeight * scale * scene),
                cardBottom: Math.round(document.querySelector('.sread-surface').getBoundingClientRect().bottom),
                stripTop: Math.round(document.querySelector('.sread-controls').getBoundingClientRect().top),
            };
        }, 576 / 2560);

        expect(painted.bandTop).toBeGreaterThanOrEqual(painted.cardBottom);
        expect(painted.bandTop).toBeLessThan(painted.stripTop);
    });
}

// Portrait is what crops this composition, not width: the plate the page returns to in
// landscape is the one the composition was drawn for, and a landscape phone keeps it.
test('a landscape phone keeps the wide plate, centred', async ({ page }) => {
    const plates = await open(page, { width: 740, height: 360 });
    const painted = await layer(page);

    expect(painted.image).toContain('scene-day.webp');
    expect(painted.image).not.toContain('-portrait.webp');
    expect(painted.position).toBe('fixed');
    expect(plates.map((entry) => entry.path)).toEqual(['/images/games/speed-reading/scene-day.webp']);
    expect(plates[0].bytes).toBeLessThanOrEqual(BUDGET.landscape);
});

// Fullscreen is the one state the layer could leave: `requestFullscreen()` on an element
// puts that element in the top layer and nothing outside it is painted. The page asks for
// it on `documentElement`, so the layer is inside by construction - executed here rather
// than argued, because the brief's criterion 7 claims it.
for (const [theme, plate] of [['light', 'scene-day.webp'], ['dark', 'scene-night.webp']]) {
    test(`the ${theme} scene survives fullscreen`, async ({ page }) => {
        await open(page, { theme });

        await page.evaluate(() => document.querySelector('.sread-board')._x_dataStack[0].toggleFullscreen());
        await page.waitForFunction(() => document.fullscreenElement === document.documentElement);

        const painted = await layer(page);

        expect(painted.image).toContain(plate);
        expect(painted.position).toBe('fixed');
        expect(painted.zIndex).toBe('0');
    });
}

test('the board chrome stays above the scene', async ({ page }) => {
    await open(page);
    // The start dialog owns the `ready` phase and covers the board until it is answered.
    await page.evaluate(() => Object.assign(document.querySelector('.sread-board')._x_dataStack[0], { prepareOpen: false, phase: 'running' }));
    await page.waitForFunction(() => ! document.querySelector('[role="dialog"]:not([style*="display: none"], [hidden])'));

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
