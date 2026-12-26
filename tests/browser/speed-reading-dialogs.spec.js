import { existsSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { BUILD_DIR, ROOT, viteTags } from './support/play-page.mjs';

/**
 * The reading screen's start dialog and result window, measured on the shipped markup
 * (tests/browser/support/speed-reading-board.fixture.json, kept equal to the Blade
 * render by SpeedReadingBoardFixtureTest). The defect this guards: the shared dialog
 * gives an icon prop its own column and squeezed the result's numbers into a narrow
 * strip against the right edge, which no PHP assertion can see.
 */
const ORIGIN = 'https://speed-reading-harness.test';
const TYPES = { '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.png': 'image/png', '.webp': 'image/webp', '.woff2': 'font/woff2', '.woff': 'font/woff', '.mp3': 'audio/mpeg' };
const FIXTURE = JSON.parse(readFileSync(new URL('./support/speed-reading-board.fixture.json', import.meta.url), 'utf8'));
const page = (locale) => `<!doctype html><html lang="${locale}" class="h-full"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="harness">
<title>reading board harness</title>
${viteTags(FIXTURE.entries)}
</head><body class="h-full">${FIXTURE.boards[locale]}</body></html>`;

const RESULT = {
    saved: true,
    wcpm: 115,
    accuracy: 100,
    words_read: 21,
    correct_count: 21,
    errors_count: 0,
    elapsed_seconds: 11,
    reader_name: 'Anvar Karimov',
};

const serve = (locale) => (route) => {
    const url = new URL(route.request().url());

    if (url.origin !== ORIGIN) {
        return route.abort();
    }

    if (url.pathname === '/' || url.pathname.startsWith('/uz/games/speed-reading')) {
        return route.fulfill({ status: 200, contentType: 'text/html', body: page(locale) });
    }

    const file = url.pathname.startsWith('/build/')
        ? path.join(BUILD_DIR, url.pathname.slice('/build/'.length))
        : path.join(ROOT, 'public', url.pathname);

    if (existsSync(file) && statSync(file).isFile()) {
        return route.fulfill({ status: 200, contentType: TYPES[path.extname(file)] || 'application/octet-stream', body: readFileSync(file) });
    }

    return route.fulfill({ status: 404, body: '' });
};

async function open(page, locale) {
    await page.context().route('**/*', serve(locale));
    await page.goto(`${ORIGIN}/`);
    await page.waitForFunction(() => Boolean(document.querySelector('.sread-board')?._x_dataStack));
    await page.evaluate(() => document.fonts.ready);
}

const board = async (page, mutate) => {
    await page.evaluate((state) => {
        const data = document.querySelector('.sread-board')._x_dataStack[0];

        Object.assign(data, state);
    }, mutate);

    // The shared dialog enters on a scale transition; a box read mid-enter is not the
    // box the user sees.
    await settled(page);
};

// Two agreeing reads one frame apart: the dialog has stopped moving.
const settled = (page) => page.waitForFunction(() => new Promise((resolve) => {
    const read = () => {
        const node = document.querySelector('[role="dialog"]:not([style*="display: none"], [hidden])');

        return node ? Math.round(node.getBoundingClientRect().width) : -1;
    };
    const first = read();

    requestAnimationFrame(() => requestAnimationFrame(() => resolve(first > 0 && read() === first)));
}));

// A dialog whose body hugs one edge is the defect; the body has to use the panel it is in.
const measureDialog = (selector) => (page) => page.evaluate((bodySelector) => {
    const body = document.querySelector(bodySelector);
    const panel = body.closest('[role="dialog"]');
    // the padded row the dialog lays its body out in
    const row = body.closest('.items-start') ?? panel;
    const bodyBox = body.getBoundingClientRect();
    const panelBox = panel.getBoundingClientRect();
    const rowStyle = getComputedStyle(row);
    const inner = row.getBoundingClientRect().width
        - Number.parseFloat(rowStyle.paddingLeft)
        - Number.parseFloat(rowStyle.paddingRight);

    return {
        ratio: bodyBox.width / inner,
        offCentre: Math.abs((bodyBox.left + bodyBox.width / 2) - (panelBox.left + panelBox.width / 2)),
        overflowsRight: bodyBox.right > panelBox.right + 1,
        panelInViewport: panelBox.top >= -1 && panelBox.bottom <= window.innerHeight + 1,
    };
}, selector);

const measurePrepare = measureDialog('.game-setup__body');

for (const viewport of [
    { name: 'desktop', width: 1280, height: 900 },
    { name: 'phone', width: 390, height: 844 },
    // the narrowest phone the project supports, where a row has the least room
    { name: 'narrow phone', width: 320, height: 568 },
]) {
    // uz is the owner's locale; de carries the longest row labels of the five
    for (const locale of ['uz', 'de']) {
    test.describe(`${viewport.name} (${viewport.width}px) in ${locale}`, () => {
        test.use({ viewport: { width: viewport.width, height: viewport.height } });

        test('the start dialog fills its panel and shows every control', async ({ page }) => {
            await open(page, locale);

            const dialog = page.locator('.game-setup__body');
            await expect(dialog).toBeVisible();
            await settled(page);

            const metrics = await measurePrepare(page);
            expect(metrics.ratio, 'the body uses the panel it sits in').toBeGreaterThan(0.9);
            expect(metrics.offCentre, 'the body is centred in the panel').toBeLessThanOrEqual(8);
            expect(metrics.overflowsRight, 'the body stays inside the panel').toBe(false);

            // four reading lengths and the two sound choices
            await expect(dialog.locator('.game-setup__option')).toHaveCount(6);

            for (const control of await dialog.locator('.game-setup__option').all()) {
                await expect(control).toBeVisible();
            }

            await expect(page.locator('[data-modal-actions] button, [data-modal-actions] a').first()).toBeVisible();
        });
    });
    }
}

const NAMED = { ...RESULT, probe_id: 'probe', reader_name: 'Abdurahmonova Shahzodaxon', time_is_limit: true };

for (const state of ['de_read_aloud', 'ru_read_aloud']) {
    test(`the result keeps its number and every action on the screen in ${state}`, async ({ page }) => {
        await open(page, state);
        await board(page, { prepareOpen: false, phase: 'finished', effectiveMode: 'read_aloud', durationSeconds: 60, result: NAMED, resultOpen: true });
        await page.locator('#speedReadingResult .game-result__window').evaluate((node) => Promise.all(node.getAnimations().map((animation) => animation.finished)).then(() => null));

        for (const [width, height] of [[320, 568], [390, 664], [390, 844], [568, 320], [740, 360], [768, 1024], [1024, 600], [1366, 641], [1366, 768], [1920, 1080]]) {
            await page.setViewportSize({ width, height });

            const layout = await page.locator('#speedReadingResult').evaluate((root) => {
                const free = (node) => {
                    const box = node.getBoundingClientRect();

                    return box.top >= 0 && box.left >= 0 && box.right <= window.innerWidth && box.bottom <= window.innerHeight
                        && [box.top + 3, box.bottom - 3].every((y) => node.contains(document.elementFromPoint(box.left + box.width / 2, y)));
                };
                const actions = [...root.querySelectorAll('.game-result__action')].filter((node) => node.getClientRects().length > 0);

                return {
                    actions: actions.map(free),
                    score: free(root.querySelector('[data-result-score]')),
                    close: free(root.querySelector('[data-result-close]')),
                    scroll: root.scrollHeight - root.clientHeight,
                    small: actions.filter((node) => node.offsetHeight < 44 || Number.parseFloat(getComputedStyle(node).fontSize) < 13).length,
                    spill: [...root.querySelectorAll('.game-result__action, .game-result__fact, .game-result__fact *, .sread-result__line')]
                        .filter((node) => node.scrollWidth > node.clientWidth + 1 && getComputedStyle(node).display !== 'inline').length,
                };
            });

            expect(layout, `${width}x${height}`).toEqual({ actions: [true, true, true], score: true, close: true, scroll: 0, small: 0, spill: 0 });
        }
    });
}

test('a guest result says it was not kept and offers the way to keep it', async ({ page }) => {
    await open(page, 'uz');
    await board(page, { prepareOpen: false, phase: 'finished', durationSeconds: 60, result: { ...RESULT, saved: false, reader_name: null }, resultOpen: true });

    const result = page.locator('#speedReadingResult');
    await expect(result.locator('.sread-result__line:visible')).toHaveCount(1);
    await expect(result.locator('[data-sread-line="unsaved"]')).toBeVisible();
    await expect(result.locator('.game-result__fact:visible')).toHaveCount(5);
    await expect(result.locator('.game-result__action:visible')).toHaveText([/Qaytadan boshlash/, /Kirish/]);

    await result.locator('[data-result-close]').click({ delay: 300 });
    expect(await result.isHidden()).toBe(true);
    await expect(page.locator('[data-sread-result]')).toBeFocused();
    await board(page, { result: RESULT, resultOpen: true });
    await expect(result.locator('[data-result-fact="reader"]')).toHaveText('Anvar Karimov');
    await expect(result.locator('[data-result-detail]')).toBeHidden();
});

// The owner's report, 2026-12-23: the start dialog read as a phone dialog on a computer. The
// panel owns its own width from `lg` up, so what is measured here is the panel, not the
// utility class that used to cap it.
const panelBox = (bodySelector) => (page) => page.evaluate((selector) => {
    const panel = document.querySelector(selector).closest('[role="dialog"]');
    const box = panel.getBoundingClientRect();

    return {
        width: Math.round(box.width),
        height: Math.round(box.height),
        ratio: box.width / box.height,
        insideViewport: box.top >= -1 && box.bottom <= window.innerHeight + 1,
        columns: getComputedStyle(document.querySelector(selector)).gridTemplateColumns.split(' ').length,
    };
}, bodySelector);

for (const viewport of [
    { name: 'laptop', width: 1280, height: 800 },
    { name: 'desktop', width: 1440, height: 900 },
    { name: 'wide', width: 1920, height: 1080 },
    // the narrowest viewport the wide rule applies at, and the shortest it is measured on
    { name: 'tablet landscape', width: 1024, height: 768 },
]) {
    test.describe(`${viewport.name} (${viewport.width}x${viewport.height})`, () => {
        test.use({ viewport: { width: viewport.width, height: viewport.height } });

        test('the start dialog carries the screen at sixteen by nine or taller', async ({ page }) => {
            await open(page, 'uz');
            await settled(page);

            const box = await panelBox('.game-setup__body')(page);

            expect(box.width, 'the panel is wider than the phone cap it used to carry').toBeGreaterThan(512);
            expect(box.ratio, 'no wider than sixteen by nine').toBeLessThanOrEqual(16 / 9 + 0.01);
            expect(box.insideViewport, 'the whole dialog is on screen').toBe(true);
            expect(box.columns, 'the controls stand in two columns, not one scrolling stack').toBe(2);
        });
    });
}

test.describe('phone (390x844)', () => {
    test.use({ viewport: { width: 390, height: 844 } });

    test('a phone gives the start dialog the whole screen', async ({ page }) => {
        await open(page, 'uz');
        await settled(page);

        const box = await panelBox('.game-setup__body')(page);

        expect(box.width).toBe(390);
        expect(box.height).toBe(844);
        expect(box.columns, 'one column on a phone').toBe(1);
    });
});

for (const viewport of [
    { width: 320, height: 640 },
    { width: 390, height: 844 },
    { width: 844, height: 390 },
    { width: 768, height: 1024 },
    { width: 1440, height: 900 },
]) {
    test.describe(`the start dialog design holds at ${viewport.width}x${viewport.height}`, () => {
        test.use({ viewport });

        test('one solid action, whole artwork, whole words, and focus off Cancel', async ({ page }) => {
            await open(page, 'de');
            await settled(page);

            const design = await page.evaluate(() => {
                const panel = document.querySelector('.game-setup');
                const scroller = panel.querySelector('[data-modal-body]').getBoundingClientRect();
                const art = panel.querySelector('.game-setup__art');
                const artBox = art.getBoundingClientRect();
                const start = panel.querySelector('.game-setup__start');
                const solid = getComputedStyle(start).backgroundColor;
                const startBox = start.getBoundingClientRect();
                const lines = (node) => {
                    const range = document.createRange();
                    range.selectNodeContents(node);

                    return new Set([...range.getClientRects()].map((box) => Math.round(box.top))).size;
                };

                return {
                    solid: [...panel.querySelectorAll('button')].filter((node) => getComputedStyle(node).backgroundColor === solid).length,
                    artClipped: artBox.width > 0 && (artBox.top < scroller.top - 1 || artBox.right > scroller.right + 1),
                    artLoaded: artBox.width === 0 || art.naturalWidth > 0,
                    brokenFacts: [...panel.querySelectorAll('.game-setup__meta span')].filter((node) => lines(node) > 1).length,
                    focusOnOption: document.activeElement.matches('.game-setup__option[aria-pressed="true"]'),
                    startOnScreen: startBox.top >= 0 && startBox.bottom <= window.innerHeight,
                    smallTargets: [...panel.querySelectorAll('button, input')].filter((node) => {
                        const box = node.getBoundingClientRect();

                        return box.width > 0 && (box.width < 44 || box.height < 44);
                    }).length,
                };
            });

            expect(design).toEqual({
                solid: 1,
                artClipped: false,
                artLoaded: true,
                brokenFacts: 0,
                focusOnOption: true,
                startOnScreen: true,
                smallTargets: 0,
            });
        });
    });
}

for (const viewport of [{ width: 320, height: 568 }, { width: 390, height: 844 }, { width: 844, height: 390 }, { width: 1366, height: 641 }]) {
    test.describe(`the start dialog states at ${viewport.width}x${viewport.height}`, () => {
        test.use({ viewport });

        test('a refused start says why without scrolling', async ({ page }) => {
            await open(page, 'uz_read_aloud');
            await board(page, { message: 'Internet aloqasini tekshirib, qayta boshlang.' });

            await expect(page.locator('.game-setup__alert')).toBeInViewport({ ratio: 1 });
            await expect(page.locator('.game-setup__start')).toBeInViewport({ ratio: 1 });
        });

        for (const state of ['uz_locked', 'uz_spent_long_title']) {
            test(`${state} keeps its closed mode on one line and says so`, async ({ page }) => {
                await open(page, state);
                await settled(page);

                const mode = page.locator('[data-sread-read-aloud]');
                await expect(mode).toHaveAttribute('data-sread-read-aloud', state.split('_')[1]);
                expect((await mode.boundingBox()).height).toBeLessThanOrEqual(54);

                if (state.startsWith('uz_spent')) {
                    await expect(mode).toHaveAttribute('aria-disabled', 'true');
                }
            });
        }
    });
}

test.describe('laptop (1366x641)', () => {
    test.use({ viewport: { width: 1366, height: 641 } });

    for (const state of ['uz_read_aloud', 'de_read_aloud', 'ru_read_aloud', 'en_read_aloud', 'es_read_aloud', 'uz_spent_long_title']) {
        test(`the start dialog fits without scrolling in ${state}`, async ({ page }) => {
            await open(page, state);
            await settled(page);

            const hidden = await page.locator('.game-setup').evaluate((panel) => {
                const body = panel.querySelector('[data-modal-body]');
                const wrapper = panel.parentElement;

                return [body.scrollHeight - body.clientHeight, wrapper.scrollHeight - wrapper.clientHeight, body.scrollWidth - body.clientWidth];
            });

            expect(Math.max(...hidden)).toBeLessThanOrEqual(1);
        });
    }
});

test.describe('a start the server never answered', () => {
    test.use({ viewport: { width: 390, height: 844 } });

    test('brings the dialog back with the reason in view, not a lost result', async ({ page }) => {
        await open(page, 'uz_read_aloud');
        await settled(page);
        await page.route('**/start', (route) => route.abort());
        await page.locator('.game-setup__start').click();
        await expect(page.locator('.sread-countdown:not(.sread-countdown--listening)')).toBeVisible();

        const alert = page.locator('.game-setup__alert');
        await expect(alert).toBeInViewport({ ratio: 1, timeout: 10000 });
        await expect(alert).toContainText("O'qishni boshlab bo'lmadi.");
    });

    test('the typed name reaches the board', async ({ page }) => {
        await open(page, 'uz_read_aloud');
        await page.locator('#speed-reading-reader').fill('Anvar');

        expect(await page.evaluate(() => document.querySelector('.sread-board')._x_dataStack[0].readerName)).toBe('Anvar');
    });
});

test.describe('phone with browser bars (390x664)', () => {
    test.use({ viewport: { width: 390, height: 664 } });

    for (const state of ['uz_read_aloud', 'de_read_aloud', 'ru_read_aloud', 'en_read_aloud', 'es_read_aloud']) {
        test(`the fold shows that more settings follow in ${state}`, async ({ page }) => {
            await open(page, state);
            await settled(page);

            const peek = await page.evaluate(() => document.querySelector('[data-modal-actions]:has(.game-setup__start)').getBoundingClientRect().top
                - document.querySelector('.game-setup__label--sound').getBoundingClientRect().top);

            expect(peek).toBeGreaterThanOrEqual(16);
        });
    }

    test('the fold shows that more settings follow with the voice mode chosen', async ({ page }) => {
        await open(page, 'uz_read_aloud');
        await settled(page);
        await page.locator('.game-setup__options--pair .game-setup__option').nth(1).click();
        await expect(page.locator('.game-setup__options--pair .game-setup__option').nth(1)).toHaveAttribute('aria-pressed', 'true');

        const peek = await page.evaluate(() => document.querySelector('[data-modal-actions]:has(.game-setup__start)').getBoundingClientRect().top
            - document.querySelector('.game-setup__label--sound').getBoundingClientRect().top);

        expect(peek).toBeGreaterThanOrEqual(32);
    });
});

for (const state of ['uz_read_aloud', 'de_read_aloud', 'ru_read_aloud', 'en_read_aloud', 'es_read_aloud', 'uz_locked', 'uz_spent_long_title']) {
    test(`no length stands alone and no label breaks at any screen in ${state}`, async ({ page }) => {
        await open(page, state);
        await settled(page);

        for (const [width, height] of [[480, 320], [568, 320], [667, 375], [740, 360], [780, 360], [820, 390], [844, 390], [932, 430], [600, 960], [768, 1024], [820, 1180], [1024, 600], [1024, 768], [1100, 800], [1280, 720], [1440, 900]]) {
            await page.setViewportSize({ width, height });

            const layout = await page.locator('.game-setup__options--time').evaluate((group) => {
                const rows = {};
                [...group.children].forEach((node) => {
                    const top = Math.round(node.getBoundingClientRect().top);
                    rows[top] = (rows[top] || 0) + 1;
                });

                const broken = [...document.querySelectorAll('.game-setup__option, .game-setup__cancel, .game-setup__start')].filter((control) => {
                    const walker = document.createTreeWalker(control, NodeFilter.SHOW_TEXT);
                    const tops = new Set();
                    while (walker.nextNode()) {
                        const range = document.createRange();
                        range.selectNodeContents(walker.currentNode);
                        [...range.getClientRects()].filter((box) => box.width > 1).forEach((box) => tops.add(Math.round(box.top)));
                    }

                    return tops.size > 1;
                }).map((control) => control.textContent.trim());

                return { uneven: new Set(Object.values(rows)).size, spill: group.scrollWidth - group.clientWidth, broken };
            });

            expect(layout, `${width}x${height}`).toEqual({ uneven: 1, spill: 0, broken: [] });
        }
    });
}

test.describe('a guest on a computer (1440x900)', () => {
    test.use({ viewport: { width: 1440, height: 900 } });

    test('a group without a neighbour takes the whole row', async ({ page }) => {
        await open(page, 'uz_locked');
        await settled(page);

        const widths = await page.locator('.game-setup__body').evaluate((body) => [body.firstElementChild, body.lastElementChild]
            .map((node) => Math.round(node.getBoundingClientRect().width)));

        expect(widths[1]).toBe(widths[0]);
    });
});
