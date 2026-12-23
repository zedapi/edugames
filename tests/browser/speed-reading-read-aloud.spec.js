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

const BOARD = { uz: 'uz_read_aloud', de: 'de_read_aloud', ru: 'ru_read_aloud', en: 'en_read_aloud', es: 'es_read_aloud' };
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
    // The app bundle rewrites the root class from the stored theme on boot, so a dark
    // measurement that only ships the class renders in light and proves nothing.
    await target.addInitScript((theme) => window.localStorage.setItem('edugames:theme', theme), dark ? 'dark' : 'light');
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
    { name: 'laptop', width: 1024, height: 768 },
    { name: 'tablet', width: 768, height: 1024 },
    { name: 'phone', width: 390, height: 844 },
    { name: 'small phone', width: 360, height: 640 },
    { name: 'narrow phone', width: 320, height: 568 },
]) {
    // AC-4 and AC-13 both say every locale: uz and ru clip first, and the other three are
    // measured rather than assumed to be shorter.
    for (const locale of ['uz', 'de', 'ru', 'en', 'es']) {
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
            });

            // The three states are one row, not a two-column grid that drops the third onto a
            // second one: that made the group taller than the buttons beside it and the sticky
            // bar's own padding cut the last state off the bottom of the viewport.
            // The child who has read the last word is finished: the run must not hold the
            // microphone open and the clock running until an adult presses Stop.
            test('the run ends itself when the passage does', async ({ page: target }) => {
                await open(target, locale);
                await drive(target, { ...RUNNING, capturing: true });

                const total = await target.evaluate(() => document.querySelector('.sread-board')._x_dataStack[0].wordTotal);
                expect(total).toBeGreaterThan(0);

                await target.evaluate((last) => {
                    const board = document.querySelector('.sread-board')._x_dataStack[0];

                    board.applyHeard([...Array(last).keys()], [], last);

                    return new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));
                }, total);

                const state = await target.evaluate(() => {
                    const board = document.querySelector('.sread-board')._x_dataStack[0];

                    return { phase: board.phase, capturing: board.capturing };
                });

                expect(state.phase).toBe('review');
                expect(state.capturing).toBe(false);
                await expect(target.locator('.sread-review')).toBeVisible();
            });

            test('the three review states stand on one row, inside the viewport', async ({ page: target }) => {
                await open(target, locale);
                await drive(target, REVIEW);

                const options = target.locator('.sread-review .sread-duration__option');
                await expect(options).toHaveCount(3);

                const rows = await options.evaluateAll((nodes) => [...new Set(nodes.map((node) => Math.round(node.getBoundingClientRect().top)))]);
                expect(rows).toHaveLength(1);

                const clipped = await target.evaluate(() => {
                    const bar = document.querySelector('.sread-controls');
                    const last = [...document.querySelectorAll('.sread-review .sread-duration__option')].pop();

                    return last.getBoundingClientRect().bottom > bar.getBoundingClientRect().bottom + 1;
                });

                expect(clipped).toBe(false);
            });

            test('the brand stays centred while the microphone pill stands', async ({ page: target }) => {
                await open(target, locale);

                // The recording pill joins the start cell and the errors pill stands down from
                // the end cell: the swing in that balance is what moves the brand column.
                for (const state of [
                    { ...RUNNING, capturing: true, micOff: false },
                    { ...RUNNING, capturing: false, micOff: true },
                    { ...REVIEW, micOff: true, refusal: 'socket_lost' },
                    // A refusal at run open leaves the reading in tap with micOff standing.
                    { ...RUNNING, effectiveMode: 'tap', capturing: false, micOff: true, refusal: 'token_failed' },
                ]) {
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

            test('the end cell never holds the microphone pill and the errors counter at once', async ({ page: target }) => {
        await open(target, locale);

        for (const state of [
            { ...RUNNING, capturing: false, micOff: true },
            { ...RUNNING, effectiveMode: 'tap', capturing: false, micOff: true, refusal: 'token_failed' },
            { ...REVIEW, micOff: true, refusal: 'socket_lost' },
        ]) {
            await drive(target, state);

            const pills = await target.evaluate(() => [...document.querySelectorAll('.game-play-topbar__end .game-play-topbar__pill')]
                .filter((node) => node.getBoundingClientRect().height > 0).length);

            expect(pills).toBeLessThanOrEqual(1);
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

                for (const state of [
                    { ...RUNNING, capturing: true },
                    REVIEW,
                    { ...REVIEW, micOff: true, refusal: 'socket_lost' },
                    { ...RUNNING, effectiveMode: 'tap', capturing: false, micOff: true, refusal: 'token_failed' },
                ]) {
                    await drive(target, state);

                    const overflowing = await target.evaluate(() => [...document.querySelectorAll('.game-play-topbar, .game-play-topbar__start, .game-play-topbar__end, .sread-controls, .sread-review, .sread-hint')]
                        .filter((node) => node.getBoundingClientRect().width > 0 && node.scrollWidth > node.clientWidth + 1)
                        .map((node) => `${node.className}:${node.scrollWidth}>${node.clientWidth}`));

                    expect(overflowing).toEqual([]);
                    expect(await target.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1)).toBe(true);
                }
            });
        });
    }
}

test.describe('a tap reading keeps its passage readable', () => {
    test.use({ viewport: { width: 390, height: 844 } });

    const TAP = { prepareOpen: false, phase: 'running', effectiveMode: 'tap', readAloudChosen: false, cursor: 3, remaining: 48, durationSeconds: 60 };

    for (const dark of [false, true]) {
        test(`a word the reader has not reached is not dimmed or dashed in ${dark ? 'dark' : 'light'}`, async ({ page: target }) => {
            await open(target, 'uz', { dark });

            // Every word but the cursor is disabled in tap mode, so a treatment keyed on
            // :disabled would dim the whole passage a child is reading.
            for (const state of [TAP, { ...TAP, phase: 'ready', prepareOpen: false }]) {
                await drive(target, state);

                const word = await target.evaluate(() => {
                    const node = [...document.querySelectorAll('.sread-word')][8];
                    const style = getComputedStyle(node);
                    const rgb = (value) => value.match(/\d+(\.\d+)?/g).slice(0, 3).map(Number);
                    const channel = (c) => (c / 255 <= 0.03928 ? c / 255 / 12.92 : (((c / 255) + 0.055) / 1.055) ** 2.4);
                    const luminance = (value) => {
                        const [r, g, b] = rgb(value);

                        return 0.2126 * channel(r) + 0.7152 * channel(g) + 0.0722 * channel(b);
                    };
                    const text = luminance(style.color);
                    const plate = luminance(style.backgroundColor);

                    return {
                        borderStyle: style.borderTopStyle,
                        locked: node.classList.contains('sread-word--locked'),
                        contrast: (Math.max(text, plate) + 0.05) / (Math.min(text, plate) + 0.05),
                    };
                });

                expect(word.locked).toBe(false);
                expect(word.borderStyle).not.toBe('dashed');
                expect(word.contrast).toBeGreaterThanOrEqual(4.5);
            }
        });
    }

    test('a read-aloud review marks the words beyond the cursor as locked, and no others', async ({ page: target }) => {
        await open(target, 'uz');
        await drive(target, { ...REVIEW, cursor: 4 });

        const marked = await target.evaluate(() => [...document.querySelectorAll('.sread-word')].map((node) => node.classList.contains('sread-word--locked')));

        expect(marked.slice(0, 5).every((locked) => locked === false)).toBe(true);
        expect(marked.slice(5).every((locked) => locked === true)).toBe(true);
    });
});

test.describe('the spoken word is marked apart from the word the reader is on', () => {
    test.use({ viewport: { width: 390, height: 844 } });

    for (const dark of [false, true]) {
        test(`the cue is a rendered difference, not a second brand tint, in ${dark ? 'dark' : 'light'}`, async ({ page: target }) => {
            await open(target, 'uz', { dark });
            await drive(target, { ...RUNNING, capturing: true, cursor: 3, speaking: 'uch', speakingIndex: 3 });

            // The spoken word usually is the current word, so the cue has to differ from
            // what that word already wears.
            const pair = await target.evaluate(() => {
                const words = [...document.querySelectorAll('.sread-word')];
                const read = (node) => {
                    const style = getComputedStyle(node);

                    return `${style.outlineStyle}|${style.outlineWidth}|${style.backgroundColor}`;
                };

                return { spoken: read(words[3]), plain: read(words[5]), marked: words[3].classList.contains('sread-word--speaking') };
            });

            expect(pair.marked).toBe(true);
            expect(pair.spoken).not.toBe(pair.plain);
            expect(pair.spoken.startsWith('dashed|')).toBe(true);
        });
    }
});

test.describe('the refused mode option states its own state', () => {
    test.use({ viewport: { width: 390, height: 844 } });

    test('the blocked option carries a valid pressed token and a disabled state', async ({ page: target }) => {
        await open(target, 'uz');
        await drive(target, { prepareOpen: true, micRefusedHere: true, readAloudChosen: false });

        const option = target.locator('[data-sread-read-aloud]');

        if (await option.count() === 0) {
            test.skip(true, 'this fixture renders no read-aloud option');
        }

        // Alpine keeps aria-pressed when the expression is falsy, so binding null writes
        // the string "null" into the attribute.
        await expect(option).toHaveAttribute('aria-pressed', 'false');
        await expect(option).toHaveAttribute('aria-disabled', 'true');
        expect(await option.getAttribute('aria-label')).toBeTruthy();
    });
});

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

    test('the recording dot is painted in dark', async ({ page: target }) => {
        await open(target, 'uz', { dark: true });
        await drive(target, { ...RUNNING, capturing: true });

        const dot = await target.evaluate(() => getComputedStyle(document.querySelector('.sread-recording-dot')).backgroundColor);
        expect(dot).not.toBe('rgba(0, 0, 0, 0)');
    });

    test('the result states who marked the words, on its own neutral plate', async ({ page: target }) => {
        await open(target, 'uz');
        await drive(target, { ...REVIEW, phase: 'finished', resultOpen: true, result: { saved: true, wcpm: 60, accuracy: 90, words_read: 10, errors_count: 1, correct_count: 9, elapsed_seconds: 30, reader_name: null } });

        // The guest notice is a warning and keeps its own selector; this one is a fact.
        const note = target.locator('.sread-result__provenance');
        await expect(note).toBeVisible();
        await expect(target.locator('.sread-result__notice')).toHaveCount(1);
        expect((await note.textContent()).trim().length).toBeGreaterThan(10);
    });

});

// AC-14: the start dialog fits with the mode group standing, at the two viewports the
// criterion names and in all five locales. The dialogs spec measures the same panel
// without the mode group, at 1280/390/320 in two locales, so neither covers the other.
// The panel is 600px tall against a 568px viewport, so ~15px of the header's padding
// bleeds off each end by design: what is asserted is that no control and no text leaves
// the viewport with it, and that the body scrolls rather than clipping.
for (const viewport of [{ width: 320, height: 568 }, { width: 390, height: 640 }]) {
    for (const locale of ['uz', 'de', 'ru', 'en', 'es']) {
        test.describe(`the start dialog fits at ${viewport.width}×${viewport.height} in ${locale}`, () => {
            test.use({ viewport });

            test('the mode group stands, every control is reachable, and nothing is clipped away', async ({ page: target }) => {
                await open(target, locale);

                const fit = await target.evaluate(() => {
                    const dialog = document.querySelector('.sread-prepare');
                    const panel = dialog.closest('[role="dialog"]');
                    const group = dialog.querySelector('[aria-labelledby="speed-reading-mode-label"]') || dialog;
                    const scroller = [dialog, ...dialog.querySelectorAll('*')]
                        .find((node) => node.scrollHeight > node.clientHeight + 1 && getComputedStyle(node).overflowY !== 'visible');
                    const box = (node) => node.getBoundingClientRect();
                    const standing = (node) => box(node).width > 0 && box(node).height > 0;
                    const inViewport = (node) => box(node).top >= -1
                        && box(node).bottom <= window.innerHeight + 1
                        && box(node).left >= -1
                        && box(node).right <= window.innerWidth + 1;

                    const controls = [...panel.querySelectorAll('button, a, input, select, textarea')].filter(standing);
                    const start = controls.find((node) => node.closest('[data-modal-actions]'));

                    return {
                        groupStanding: standing(group),
                        modeOptions: group.querySelectorAll('.sread-duration__option').length,
                        // Clipped away means the content outgrew its box and no ancestor
                        // scrolls it: then the reader cannot reach the bottom at all.
                        clipped: dialog.scrollHeight > dialog.clientHeight + 1 && scroller === undefined,
                        // A control inside the scrolling body is below the fold at rest by
                        // design; unreachable means it is still outside after being scrolled to.
                        outside: controls.filter((node) => {
                            if (inViewport(node)) {
                                return false;
                            }

                            node.scrollIntoView({ block: 'center' });

                            return !inViewport(node);
                        }).map((node) => `${node.tagName}.${String(node.className).slice(0, 32)}`),
                        // The board's own controls only. The shared modal's close button is
                        // 36×36 across every dialog in the application, which is this
                        // component's standing decision and not this board's to change.
                        tooSmall: controls
                            .filter((node) => node.closest('.sread-prepare') !== null)
                            .filter((node) => box(node).width < 40 || box(node).height < 40)
                            .map((node) => `${node.tagName}.${String(node.className).slice(0, 32)}`),
                        startReachable: start !== undefined && inViewport(start),
                        overflowsSideways: [...panel.querySelectorAll('*')]
                            .some((node) => node.scrollWidth > node.clientWidth + 1),
                    };
                });

                expect(fit.groupStanding, 'the mode group is laid out').toBe(true);
                expect(fit.modeOptions, 'both mode options stand').toBe(2);
                expect(fit.clipped, 'the body scrolls rather than clipping').toBe(false);
                expect(fit.outside, 'every control is reachable inside the viewport').toEqual([]);
                expect(fit.tooSmall, 'every control keeps the project tap floor').toEqual([]);
                expect(fit.startReachable, 'Start is reachable').toBe(true);
                expect(fit.overflowsSideways, 'no row inside the panel clips sideways').toBe(false);
            });
        });
    }
}

// The owner's report, 2026-12-23: only three or four words answered a tap and the rest of
// the passage was dead. A tap in a read-aloud run plays the word, so the whole passage
// answers it; the marks stay the recognizer's until Stop opens the review.
test.describe('every word of the passage answers a tap while the reading runs', () => {
    test.use({ viewport: { width: 1280, height: 800 } });

    test('no word of a running read-aloud reading is disabled or locked', async ({ page: target }) => {
        await open(target, 'uz');
        await drive(target, { ...RUNNING, cursor: 2 });

        const words = await target.evaluate(() => [...document.querySelectorAll('.sread-word')].map((node) => ({
            disabled: node.disabled,
            locked: node.classList.contains('sread-word--locked'),
        })));

        expect(words.length).toBeGreaterThan(10);
        expect(words.filter((word) => word.disabled)).toHaveLength(0);
        expect(words.filter((word) => word.locked)).toHaveLength(0);
    });

    test('a click on the last word of the passage asks for that word, not for the cursor', async ({ page: target }) => {
        await open(target, 'uz');
        await target.evaluate(() => {
            window.spoken = [];
            const board = document.querySelector('.sread-board')._x_dataStack[0];

            board.speech = {
                speak: async (word) => {
                    window.spoken.push(word);

                    return true;
                },
                warm: async () => 0,
            };
        });
        await drive(target, { ...RUNNING, cursor: 1 });

        const words = target.locator('.sread-word');
        const last = words.nth(await words.count() - 1);
        const text = (await last.getAttribute('aria-label')) ?? '';

        await last.click();

        const spoken = await target.evaluate(() => window.spoken);
        expect(spoken).toHaveLength(1);
        expect(text.startsWith(spoken[0])).toBe(true);
    });

    test('a word the microphone passed over wears the error ground', async ({ page: target }) => {
        await open(target, 'uz');
        await drive(target, {
            ...RUNNING,
            cursor: 4,
            marks: { 0: { index: 0, state: 'correct' }, 1: { index: 1, state: 'error' }, 2: { index: 2, state: 'correct' } },
        });

        const classes = await target.evaluate(() => [...document.querySelectorAll('.sread-word')]
            .slice(0, 3)
            .map((node) => (node.classList.contains('sread-word--error') ? 'error' : (node.classList.contains('sread-word--correct') ? 'correct' : 'plain'))));

        expect(classes).toEqual(['correct', 'error', 'correct']);
    });
});

// The same reach on the surface a child actually reads from, through touch input.
test.describe('a phone reaches the whole passage too', () => {
    test.use({ viewport: { width: 390, height: 844 }, hasTouch: true });

    test('a tap on the last word of the passage plays that word', async ({ page: target }) => {
        await open(target, 'uz');
        await target.evaluate(() => {
            window.spoken = [];
            const board = document.querySelector('.sread-board')._x_dataStack[0];

            board.speech = {
                speak: async (word) => {
                    window.spoken.push(word);

                    return true;
                },
                warm: async () => 0,
            };
        });
        await drive(target, { ...RUNNING, cursor: 1 });

        const words = target.locator('.sread-word');
        const last = words.nth(await words.count() - 1);

        await last.scrollIntoViewIfNeeded();
        await last.tap();

        expect(await target.evaluate(() => window.spoken)).toHaveLength(1);
    });
});
