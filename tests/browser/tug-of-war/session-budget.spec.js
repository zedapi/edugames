import { expect, test } from '@playwright/test';

// O-50 in docs/ai/owner-decisions.md: the owner's brief caps a tug-of-war game
// session at 2 MB, and the single allowance above it is the background music the
// owner keeps default-on (mono 64 kbps, `preload="none"`, fetched on the first
// real play). The figure it answers is the ARCH-02 row of
// reports/legacy-traffic-brief/2026-09-08-audit.md — 6.9 MB per session, revised
// to 4.9 MB of media by 2026-09-09-qa.md — counted the same way this spec does:
// every byte the browser pulls across one whole session.
//
// No `page.route()` in this file. Interception disables the HTTP cache, which is
// what made the 2026-09-08 numbers wrong; the origin is the Range-honouring
// static server wired in playwright.config.js, which mirrors the committed
// deploy/nginx/cache.conf TTLs and deploy/nginx/gzip.conf compression.

const PAGES = { chemistry: '/uz/games/tug-of-war/chemistry', mathematics: '/uz/games/tug-of-war/math' };
const MEDIA_FILE = /\.(mp4|mp3)$/;
const WIN_VIDEO = /^win_(blue|red)\.mp4$/;
const BACKGROUND_MUSIC = /^audio(-1)?\.mp3$/;
const SETTINGS_KEY = 'edugames:tug-of-war:settings';

// O-50's "2 MB" is read as 2 MiB because the brief's own figures are binary: it
// called the 849 874-byte rope loop 830 KB. Under a decimal reading the muted
// worst case is over, so the owner's word settles the unit
// (2026-09-09-qa-02.md QA-06).
const SESSION_BUDGET_BYTES = 2 * 1024 * 1024;

// O-50 fixes the allowance itself: the music the owner keeps default-on, mono
// 64 kbps, ≈1.1 MB. The bound below takes this figure and not the file that
// happens to ship, so a larger re-encode cannot widen it (QA-02).
const MUSIC_ALLOWANCE = Math.round(1.1 * 1024 * 1024);

// The content hash in a media filename is cache-busting, not identity: the
// budgets and the per-file counts below are about the clip, not its revision.
function fileNameOf(url) {
    return url
        .split('/')
        .pop()
        .split('?')[0]
        .replace(/\.[0-9a-f]{8}(\.[a-z0-9]+)$/i, '$1');
}

function trackTransfer(context) {
    let entries = [];
    let pending = [];

    // `request.sizes()` reports what the connection actually carried, so a 206
    // counts its partial body and a 304 counts its headers alone. A failed or
    // aborted request is recorded too: an abort-and-resume is a second fetch of
    // the same file, and the counts below have to see it.
    const record = (request, failed) => {
        pending.push((async () => {
            const response = await request.response().catch(() => null);
            let sizes = null;

            try {
                sizes = await request.sizes();
            } catch (_) {}

            const headers = response ? response.headers() : {};
            const total = /\/(\d+)$/.exec(headers['content-range'] || '');

            entries.push({
                file: fileNameOf(request.url()),
                failed,
                status: response ? response.status() : 0,
                servedLength: total ? Number(total[1]) : Number(headers['content-length'] || 0),
                bytes: sizes ? (sizes.responseBodySize || 0) + (sizes.responseHeadersSize || 0) : 0,
            });
        })());
    };

    context.on('requestfinished', (request) => record(request, false));
    context.on('requestfailed', (request) => record(request, true));

    return {
        async settle() {
            for (let i = 0; i < 3; i++) {
                await Promise.all(pending);
                await new Promise((resolve) => setTimeout(resolve, 250));
            }

            return entries.slice();
        },
        reset() {
            entries = [];
            pending = [];
        },
    };
}

function summarise(entries) {
    const media = entries.filter((entry) => MEDIA_FILE.test(entry.file));
    const sum = (rows) => rows.reduce((total, row) => total + row.bytes, 0);
    const counts = {};
    for (const entry of media) counts[entry.file] = (counts[entry.file] || 0) + 1;

    return {
        requests: entries.length,
        bytes: sum(entries),
        mediaRequests: media.length,
        mediaBytes: sum(media),
        mediaCounts: counts,
        media,
    };
}

function report(label, summary) {
    const files = summary.media.map((entry) => `${entry.file} ${entry.status} ${entry.bytes}`).join(', ');

    return `${label}: ${summary.requests} requests / ${summary.bytes} B`
        + ` (media ${summary.mediaRequests} / ${summary.mediaBytes} B) [${files}]`;
}

async function openDemo(page, url) {
    await page.goto(url, { waitUntil: 'domcontentloaded' });
    await page.locator('#startScreen').waitFor();
}

async function startRound(page) {
    for (let step = 0; step < 6; step++) {
        const next = page.locator('#setupNextBtn');
        if (!(await next.isVisible().catch(() => false))) break;
        await next.click();
        await page.waitForTimeout(200);
    }

    await page.locator('#startGameBtn').click();
    await expect(page.locator('#startScreen')).toBeHidden();
}

async function answerSum(page) {
    const [, a, b] = (await page.locator('#leftProblemText').textContent()).match(/(\d+) \+ (\d+)/) ?? [];

    if (a === undefined) return;

    for (const digit of String(Number(a) + Number(b))) {
        await page.locator(`#leftMathKeypad [data-value="${digit}"]`).click({ timeout: 1500 }).catch(() => {});
    }

    await page.locator('#leftMathKeypad [data-action="submit"]').click({ timeout: 1500 }).catch(() => {});
}

async function playUntilGameOver(page, budgetMs) {
    const deadline = Date.now() + budgetMs;
    const isOver = () => page.evaluate(() => document.body.classList.contains('is-tug-game-over'));

    while (Date.now() < deadline && !(await isOver())) {
        if (await page.locator('#leftMathKeypad').isVisible()) {
            await answerSum(page);
            await page.waitForTimeout(1000);
            continue;
        }

        const options = page.locator('#leftQuizKeypad .quiz-btn:not([disabled])');
        const count = await options.count();

        if (count === 0) {
            await page.waitForTimeout(300);
            continue;
        }

        // The board turns `inert` at game over, so an unbounded click hangs.
        await options.nth(Math.floor(Math.random() * count)).click({ timeout: 1500 }).catch(() => {});
        await page.waitForTimeout(700);
    }

    return isOver();
}

function readWinnerClip(page) {
    return page.evaluate(() => {
        if (document.getElementById('blueWinVideo')?.style.display === 'block') return 'win_blue.mp4';
        if (document.getElementById('redWinVideo')?.style.display === 'block') return 'win_red.mp4';

        return '';
    });
}

async function playWholeSession(page, url, tracker) {
    await openDemo(page, url);
    await page.waitForTimeout(2000);

    expect(summarise(await tracker.settle()).media).toEqual([]);

    await startRound(page);

    expect(await playUntilGameOver(page, 150_000)).toBe(true);

    await expect
        .poll(() => readWinnerClip(page), { timeout: 20_000, message: 'the winner clip never became visible' })
        .toMatch(WIN_VIDEO);

    return readWinnerClip(page);
}

function expectOneFetchPerMediaFile(summary, winner, label) {
    const duplicated = Object.entries(summary.mediaCounts).filter(([, count]) => count !== 1);

    expect(duplicated, report(label, summary)).toEqual([]);
    expect(summary.mediaCounts['main.mp4'], label).toBe(1);
    expect(summary.mediaCounts[winner], label).toBe(1);
    expect(summary.mediaCounts[winner === 'win_blue.mp4' ? 'win_red.mp4' : 'win_blue.mp4'], label).toBeUndefined();
}

for (const [name, url] of Object.entries(PAGES)) {
    test(`a default ${name} session stays inside the brief, and a repeat visit costs no film or feedback sound`, async ({ page }) => {
        const context = page.context();
        const tracker = trackTransfer(context);

        const winner = await playWholeSession(page, url, tracker);
        const cold = summarise(await tracker.settle());

        // The second visit runs in a fresh page of the same context, not a
        // re-navigation: Chromium serves a re-navigated page's media out of the page
        // cache whatever the origin sent, so only a new page can observe
        // deploy/nginx/cache.conf:44 — the `max-age=86400` this origin mirrors. That
        // channel reddens under `no-store` (2026-09-09-qa-02.md QA-01).
        tracker.reset();
        await page.close();
        const warmPage = await context.newPage();
        await openDemo(warmPage, url);
        await startRound(warmPage);
        await expect.poll(() => warmPage.locator('#ropeVideo').evaluate((video) => video.currentTime)).toBeGreaterThan(0);
        await warmPage.waitForTimeout(3000);
        const warm = summarise(await tracker.settle());

        const music = cold.media.find((entry) => BACKGROUND_MUSIC.test(entry.file));
        expect(music, report('default-on', cold)).toBeTruthy();

        // Each file the session needs is fetched once: no abort and resume, no
        // second warm, no loser's clip (2026-09-08-audit.md ARCH-01, QA-01).
        expectOneFetchPerMediaFile(cold, winner, 'default-on');

        // A repeat visit inside the day pays nothing for the film and the feedback
        // sounds: daily egress scales with devices, not with games (2026-09-09-qa.md).
        // The music is left out, because the first visit may close before it has all
        // of it.
        const repeated = warm.media.filter((entry) => !BACKGROUND_MUSIC.test(entry.file));
        expect(repeated.reduce((total, entry) => total + entry.bytes, 0), report('warm', warm)).toBe(0);

        // O-50: the music the owner keeps default-on is the single allowance above
        // the 2 MB ceiling, capped at the figure O-50 states; a smaller file served
        // tightens the bound, a larger one cannot widen it.
        const allowance = Math.min(MUSIC_ALLOWANCE, music.servedLength);

        expect(cold.bytes, `${report('default-on', cold)} music served ${music.servedLength} B`)
            .toBeLessThanOrEqual(SESSION_BUDGET_BYTES + allowance);
    });

    test(`a muted ${name} session stays inside the brief with no music at all`, async ({ page }) => {
        await page.addInitScript((key) => {
            try {
                window.localStorage.setItem(key, JSON.stringify({ isMuted: true }));
            } catch (_) {}
        }, SETTINGS_KEY);

        const tracker = trackTransfer(page.context());

        const winner = await playWholeSession(page, url, tracker);
        const session = summarise(await tracker.settle());

        expect(session.media.filter((entry) => BACKGROUND_MUSIC.test(entry.file))).toEqual([]);

        expectOneFetchPerMediaFile(session, winner, 'muted');

        // O-50: with the music opted out there is no allowance, so the whole session
        // has to fit the brief's 2 MB ceiling.
        expect(session.bytes, report('muted', session)).toBeLessThanOrEqual(SESSION_BUDGET_BYTES);
    });
}
