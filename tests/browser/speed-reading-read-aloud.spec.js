import { existsSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { BUILD_DIR, ROOT, viteTags } from './support/play-page.mjs';

/**
 * The read-aloud surfaces of the reading board, measured on the shipped markup
 * (tests/browser/support/speed-reading-board.fixture.json, kept equal to the Blade render
 * by SpeedReadingBoardFixtureTest). The defects this guards: a recording pill and a review
 * group added to a row that already holds a timer and two counters, which overflows the
 * narrowest phone; and a board that announces every word it hears to a screen reader. The
 * cookie notice stands in every rendering, because a first-time visitor's board is the one
 * the measurement has to hold for (retro-114).
 */
const ORIGIN = 'https://read-aloud-harness.test';
const TYPES = { '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.png': 'image/png', '.webp': 'image/webp', '.woff2': 'font/woff2', '.woff': 'font/woff', '.mp3': 'audio/mpeg' };
const FIXTURE = JSON.parse(readFileSync(new URL('./support/speed-reading-board.fixture.json', import.meta.url), 'utf8'));

const BOARD = { uz: 'uz_read_aloud', de: 'de_read_aloud' };
const page = (locale, dark) => `<!doctype html><html lang="${locale}" class="h-full${dark ? ' dark' : ''}"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="harness">
<title>read aloud harness</title>
${viteTags(FIXTURE.entries)}
</head><body class="h-full">${FIXTURE.consents[locale]}${FIXTURE.boards[BOARD[locale] ?? locale]}</body></html>`;

const serve = (locale, dark) => (route) => {
    const url = new URL(route.request().url());

    if (url.origin !== ORIGIN) {
        return route.abort();
    }

    if (url.pathname === '/' || url.pathname.startsWith('/uz/games/speed-reading')) {
        return route.fulfill({ status: 200, contentType: 'text/html', body: page(locale, dark) });
    }

    const file = url.pathname.startsWith('/build/')
        ? path.join(BUILD_DIR, url.pathname.slice('/build/'.length))
        : path.join(ROOT, 'public', url.pathname);

    if (existsSync(file) && statSync(file).isFile()) {
        return route.fulfill({ status: 200, contentType: TYPES[path.extname(file)] || 'application/octet-stream', body: readFileSync(file) });
    }

    return route.fulfill({ status: 404, body: '' });
};

async function open(target, locale, { dark = false } = {}) {
    await target.context().route('**/*', serve(locale, dark));
    await target.goto(`${ORIGIN}/`);
    await target.waitForFunction(() => Boolean(document.querySelector('.sread-board')?._x_dataStack));
    await target.evaluate(() => document.fonts.ready);
}

const drive = (target, state) => target.evaluate((next) => {
    Object.assign(document.querySelector('.sread-board')._x_dataStack[0], next);

    return new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));
}, state);

const RUNNING = { prepareOpen: false, phase: 'running', effectiveMode: 'read_aloud', readAloudChosen: true, remaining: 48, durationSeconds: 60 };
const REVIEW = { ...RUNNING, phase: 'review', capturing: false, cursor: 6, marks: { 0: { index: 0, state: 'correct' }, 1: { index: 1, state: 'correct' } } };

// A control is "shown" only when it has a box: Alpine's x-show sets display: none.
const shown = (target, selector) => target.evaluate((css) => {
    const node = document.querySelector(css);

    if (!node) {
        return false;
    }

    const box = node.getBoundingClientRect();

    return box.width > 0 && box.height > 0;
}, selector);


for (const viewport of [
    { name: 'desktop', width: 1280, height: 900 },
    { name: 'tablet', width: 768, height: 1024 },
    { name: 'phone', width: 390, height: 844 },
    { name: 'small phone', width: 360, height: 640 },
    { name: 'narrow phone', width: 320, height: 568 },
]) {
    for (const locale of ['uz', 'de']) {
        test.describe(`${viewport.name} (${viewport.width}px) in ${locale}`, () => {
            test.use({ viewport: { width: viewport.width, height: viewport.height } });

            test('the recording pill stands only while the microphone is open', async ({ page: target }) => {
                await open(target, locale);
                await drive(target, { ...RUNNING, capturing: true, micOff: false });

                expect(await shown(target, '.sread-recording-dot')).toBe(true);
                expect(await shown(target, '.sread-recording-dot--off')).toBe(false);

                await drive(target, { capturing: false, micOff: true, refusal: 'socket_lost' });

                expect(await shown(target, '.sread-recording-dot--off')).toBe(true);
                expect(await target.getAttribute('.sread-board', 'data-speech-refusal')).toBe('socket_lost');
            });

            test('the review opens on the mistake state with the reading already stopped', async ({ page: target }) => {
                await open(target, locale);
                await drive(target, REVIEW);

                const group = target.locator('.sread-review');
                await expect(group).toBeVisible();
                await expect(group.locator('[aria-pressed="true"]')).toHaveCount(1);
                await expect(group.getByRole('button', { pressed: true })).toHaveAttribute('aria-pressed', 'true');

                expect(await shown(target, '.sread-controls .sread-button--error')).toBe(false);
                expect(await shown(target, '.sread-credit')).toBe(true);
            });

            test('the brand stays centred while the microphone pill stands', async ({ page: target }) => {
                await open(target, locale);

                // The recording pill joins the start cell and the errors pill stands down from
                // the end cell: the swing in that balance is what moves the brand column.
                for (const state of [{ ...RUNNING, capturing: true, micOff: false }, { ...RUNNING, capturing: false, micOff: true }]) {
                    await drive(target, state);

                    const offset = await target.evaluate(() => {
                        const brand = document.querySelector('.game-play-topbar__brand');
                        const bar = document.querySelector('.game-play-topbar');

                        if (! brand || ! bar) {
                            return null;
                        }

                        const mark = brand.getBoundingClientRect();
                        const row = bar.getBoundingClientRect();

                        return Math.abs((mark.left + mark.width / 2) - (row.left + row.width / 2));
                    });

                    expect(offset).not.toBeNull();
                    expect(offset).toBeLessThanOrEqual(20);
                }
            });

            test('the microphone-off pill keeps its icon on the narrowest phone', async ({ page: target }) => {
                await open(target, locale);
                await drive(target, { ...RUNNING, capturing: false, micOff: true, refusal: 'socket_lost' });

                // Below 360px an untoned pill hides its icon, which left the board's only
                // answer to a closed microphone as a bare dot.
                const visible = await target.evaluate(() => {
                    const pill = document.querySelector('.game-play-topbar__pill--warning');
                    const glyph = pill ? pill.querySelector('svg') : null;

                    return glyph ? getComputedStyle(glyph).display !== 'none' && glyph.getBoundingClientRect().width > 0 : null;
                });

                expect(visible).toBe(true);
            });

            test('no read-aloud row scrolls sideways', async ({ page: target }) => {
                await open(target, locale);

                for (const state of [{ ...RUNNING, capturing: true }, REVIEW]) {
                    await drive(target, state);

                    const overflowing = await target.evaluate(() => [...document.querySelectorAll('.game-play-topbar, .game-play-topbar__start, .game-play-topbar__end, .sread-controls, .sread-review, .sread-credit, .sread-hint')]
                        .filter((node) => node.getBoundingClientRect().width > 0 && node.scrollWidth > node.clientWidth + 1)
                        .map((node) => `${node.className}:${node.scrollWidth}>${node.clientWidth}`));

                    expect(overflowing).toEqual([]);
                    expect(await target.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1)).toBe(true);
                }
            });
        });
    }
}

test.describe('the marked words are not announced word by word', () => {
    test.use({ viewport: { width: 390, height: 844 } });

    test('the passage is a polite-free region and the stop control carries a name', async ({ page: target }) => {
        await open(target, 'uz');
        await drive(target, { ...RUNNING, capturing: true });

        await expect(target.locator('.sread-text')).toHaveAttribute('aria-live', 'off');
        await expect(target.locator('.sread-text')).not.toHaveAttribute('role', /status|alert/);

        const stop = target.locator('.sread-controls button', { hasText: /./ }).filter({ has: target.locator('svg') });
        expect(await stop.count()).toBeGreaterThan(0);
    });
});

test.describe('dark mode keeps the new surfaces readable', () => {
    test.use({ viewport: { width: 390, height: 844 } });

    test('the recording dot and the credit line are painted in dark', async ({ page: target }) => {
        await open(target, 'uz', { dark: true });
        await drive(target, { ...RUNNING, capturing: true });

        const dot = await target.evaluate(() => getComputedStyle(document.querySelector('.sread-recording-dot')).backgroundColor);
        expect(dot).not.toBe('rgba(0, 0, 0, 0)');

        await drive(target, REVIEW);
        const credit = await target.evaluate(() => {
            const node = document.querySelector('.sread-credit');
            const style = getComputedStyle(node);

            return { color: style.color, opacity: Number(style.opacity) };
        });

        expect(credit.color).not.toBe('rgba(0, 0, 0, 0)');
        expect(credit.opacity).toBeGreaterThan(0.5);
    });
});
