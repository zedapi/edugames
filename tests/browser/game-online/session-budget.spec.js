import { expect, test } from '@playwright/test';

// O-58 in docs/ai/owner-decisions.md, answered 2026-09-10: O-50's per-session
// media ceiling binds the online game too. O-50 caps a game session at 2 MB and
// allows exactly one thing above it — the background music the owner keeps
// default-on (mono 64 kbps, ≈1.1 MB, `preload="none"`, fetched on the first real
// play and never at Start). The figure these bounds answer is the ARCH-02 row of
// reports/legacy-traffic-brief/2026-09-08-audit.md, counted the way this spec
// counts: every byte the browser pulls across one whole session.
//
// How far a session can be driven here: the lobby and its first gesture, and no
// further. Every `showRoom()` call in resources/game-online/script.js sits inside
// a socket acknowledgement (`room:create`, `room:join`, `room:watch:join`,
// `handleRoomState`), and `ensureBackgroundMusicPlayback()` returns early unless
// `state.roomState.status === "active"`, so without the Node realtime server
// `#roomShell` never renders, the win clip and the sound effects are never
// warmed, and the music never starts playing. The track a session would play is
// therefore added to the total at its served length, measured out of band, unless
// the page already pulled it by itself. The room phase's media is a fixed set —
// six clips under public/assets/game-online/sound and one of the two win clips —
// measured the same way, so the last case below holds the whole session and not
// only the lobby. O-58 is settled: the owner raised this game's session ceiling to
// 3 MiB on 2026-09-19 rather than spend image quality on the win clip, and the clips
// ship at source quality. The fixed set still does not name the content-dependent
// question and option images a room fetches; the headroom below is what a room has
// for them.
//
// No `page.route()` in this file. Interception disables the HTTP cache, which is
// what made the 2026-09-08 numbers wrong; the origin is the Range-honouring
// static server wired in playwright.config.js, which mirrors the committed
// deploy/nginx/cache.conf TTLs and deploy/nginx/gzip.conf compression.
//
// "Before any gesture, no audio request" is asserted in lobby-audio.spec.js and
// is not repeated here; this file carries the same rule across the whole session,
// the first gesture included.

const LOBBY_URL = '/uz/games/online';
const MEDIA_FILE = /\.(mp4|mp3|wav)$/;
const MUSIC_FILE = /^audio(-1)?\.mp3$/;
const WIN_VIDEO = /^win_(blue|red)\.mp4$/;
const VIEW_SETTINGS_KEY = 'edugames:game-online:view-settings';

// The room phase's fixed set, enumerated from the code rather than from a
// directory listing: resources/game-online/script.js createSoundFx() names these
// six clips and showWinVideo() warms one of the two win videos through
// warmMedia(). A room loads every clip and exactly one win video, so the larger
// of the two is what a session can cost.
const ROOM_SOUND_CLIPS = ['intro.mp3', 'join.mp3', 'puntos.mp3', 'fallo.mp3', 'winner.mp3', 'game_over.mp3'];
const ROOM_WIN_VIDEOS = ['/assets/tug-of-war/win_blue.mp4', '/assets/tug-of-war/win_red.mp4'];

// resources/views/pages/games/online.blade.php:41-51 lists `classic` first and
// resources/game-online/script.js normalizeMusicTrackId() falls back to the first
// track for an empty stored preference, so a session that never touched the
// picker plays `classic`.
const DEFAULT_TRACK = 'audio.mp3';
const OPT_IN_TRACK = 'audio-1.mp3';

// O-50's "2 MB" is read as 2 MiB because the brief's own figures are binary: it
// called the 849 874-byte rope loop 830 KB. The owner's word settles the unit
// (2026-09-09-qa-02.md QA-06).
//
// **3 MiB, not 2, and only here** (O-58, 2026-09-19). O-50 was written for
// tug-of-war, which ships neither the arena's rope loop nor a win clip. The owner
// restored the win clips at source quality after the re-encode read as blurred, and
// at the clip's own resolution no encode reaches a 2 MiB session — CRF 28 is not
// distinguishable from the source and is still 5.6x the allowance a 2 MiB base
// leaves. So the ceiling moved rather than the media.
// tests/browser/tug-of-war/session-budget.spec.js keeps 2 MiB; this is not a
// precedent for it.
const SESSION_BUDGET_BYTES = 3 * 1024 * 1024;

// O-50 fixes the allowance itself: the music the owner keeps default-on, mono
// 64 kbps, ≈1.1 MB. The bound takes that figure and not the file that happens to
// ship, so a larger encode cannot widen it. On this page the cap is not inert —
// the opt-in track is above it (2026-09-10-qa.md QA-01/QA-03).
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
    // aborted request is recorded too: a media element that buffers a file and
    // then drops the connection still spent every byte it received.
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

async function openLobby(page) {
    await page.goto(LOBBY_URL, { waitUntil: 'domcontentloaded' });
    await page.locator('#lobbyShell').waitFor();
    await page.waitForTimeout(4_000);
}

// The lobby heading is the one always-visible target that is not a link, so the
// click is a user gesture and not a navigation. `bindAudioUnlock()` binds
// `warmSoundFxClips` to `#roomShell`, which is hidden here, and
// `markAudioUserActivated` to `window`, which this reaches.
async function firstGesture(page) {
    await page.locator('#lobbyShell h1').first().click();
    await page.keyboard.press('Tab');
    await page.waitForTimeout(4_000);
}

function readMusicElement(page) {
    return page.evaluate(() => {
        const element = document.getElementById('backgroundMusic');

        return element ? { src: element.currentSrc || element.src, preload: element.preload } : null;
    });
}

// An out-of-band `APIRequestContext`, so the probe is not one of the browser
// context's requests and never lands in the counts above.
async function servedLengthOf(request, url) {
    const response = await request.head(url);

    expect(response.status(), `HEAD ${url}`).toBe(200);

    return Number(response.headers()['content-length'] || 0);
}

function expectOneFetchPerMediaFile(summary, label) {
    const duplicated = Object.entries(summary.mediaCounts).filter(([, count]) => count !== 1);

    expect(duplicated, report(label, summary)).toEqual([]);
    expect(summary.mediaCounts['main.mp4'], label).toBe(1);
    expect(summary.media.filter((entry) => WIN_VIDEO.test(entry.file)), label).toEqual([]);
}

test('a default online session stays inside the brief, and a repeat visit costs no media', async ({ page, request }) => {
    const context = page.context();
    const tracker = trackTransfer(context);

    await openLobby(page);
    await firstGesture(page);

    const cold = summarise(await tracker.settle());
    const music = await readMusicElement(page);

    // The second visit runs in a fresh page of the same context, not a
    // re-navigation: Chromium serves a re-navigated page's media out of the page
    // cache whatever the origin sent, so only a new page can observe
    // deploy/nginx/cache.conf:44 — the `max-age=86400` this origin mirrors. That
    // channel reddens under `no-store` (2026-09-09-qa-02.md QA-01).
    tracker.reset();
    await page.close();
    const warmPage = await context.newPage();
    await openLobby(warmPage);
    const warm = summarise(await tracker.settle());

    expect(music, 'the page ships no background music element').not.toBeNull();
    expect(fileNameOf(music.src), 'a session that never touched the picker plays the first track').toBe(DEFAULT_TRACK);
    expect(fileNameOf(music.src), 'the opt-in track is never the default').not.toBe(OPT_IN_TRACK);
    expect(music.preload).toBe('none');

    // O-50: the music is fetched on the first real play and never at Start.
    // lobby-audio.spec.js holds the pre-gesture half of this; the gesture above
    // is what this adds.
    expect(cold.media.filter((entry) => MUSIC_FILE.test(entry.file)), report('default', cold)).toEqual([]);

    // Each file the session needs is fetched once, and the room's media stays
    // cold while the lobby is the only surface a session can reach.
    expectOneFetchPerMediaFile(cold, 'default');

    // A repeat visit inside the day pays nothing for media: daily egress scales
    // with devices, not with games (2026-09-09-qa.md).
    expect(warm.mediaBytes, report('warm', warm)).toBe(0);

    // O-58/O-50: the whole session, plus the track it would play once a room
    // opens, against the 2 MB ceiling and the single allowance above it. The
    // allowance is capped at O-50's figure, so a smaller file tightens the bound
    // and a larger one cannot widen it.
    const trackServed = await servedLengthOf(request, music.src);
    const trackFetched = cold.media.some((entry) => entry.file === fileNameOf(music.src));
    const sessionWithMusic = cold.bytes + (trackFetched ? 0 : trackServed);
    const allowance = Math.min(MUSIC_ALLOWANCE, trackServed);

    expect(sessionWithMusic, `${report('default', cold)} track ${fileNameOf(music.src)} served ${trackServed} B`)
        .toBeLessThanOrEqual(SESSION_BUDGET_BYTES + allowance);
});

test('the opt-in dynamic track stays cold at Start', async ({ page }) => {
    // O-50/O-58: the music is fetched on the first real play and never at Start,
    // and a stored picker preference is not a play. lobby-audio.spec.js holds the
    // pre-gesture half; the first gesture below is what this adds.
    await page.addInitScript((key) => {
        try {
            window.localStorage.setItem(key, JSON.stringify({ selectedMusicTrackId: 'dynamic' }));
        } catch (_) {}
    }, VIEW_SETTINGS_KEY);

    const tracker = trackTransfer(page.context());

    await openLobby(page);
    await firstGesture(page);

    const cold = summarise(await tracker.settle());
    const music = await readMusicElement(page);

    expect(fileNameOf(music.src), 'the stored picker preference selects the opt-in track').toBe(OPT_IN_TRACK);
    expect(cold.media.filter((entry) => MUSIC_FILE.test(entry.file)), report('dynamic', cold)).toEqual([]);

    expectOneFetchPerMediaFile(cold, 'dynamic');
});

test('the opt-in dynamic track session stays inside the brief', async ({ page, request }) => {
    // `audio-1.mp3` is 1 258 336 B since the 2026-10-31 re-encode (48 kbps mono,
    // was 1 677 732 B), still 104 902 B above O-50's 1 153 434 B allowance, so
    // `Math.min` is still the binding term and opting into the longer track buys no
    // extra budget. From 2026-09-10 this case asserted the excess that left
    // (3 412 003 B against 3 250 586 B); the 3 MiB ceiling of O-58 absorbs it, so it
    // is inverted back to the bound rather than deleted. Shortening the track is no
    // longer a precondition for anything.
    await page.addInitScript((key) => {
        try {
            window.localStorage.setItem(key, JSON.stringify({ selectedMusicTrackId: 'dynamic' }));
        } catch (_) {}
    }, VIEW_SETTINGS_KEY);

    const tracker = trackTransfer(page.context());

    await openLobby(page);
    await firstGesture(page);

    const cold = summarise(await tracker.settle());
    const music = await readMusicElement(page);

    // O-58/O-50: the whole session, plus the track it would play once a room
    // opens, against the 2 MB ceiling and the single allowance above it; opting
    // into the longer track buys no extra budget.
    const trackServed = await servedLengthOf(request, music.src);
    const trackFetched = cold.media.some((entry) => entry.file === OPT_IN_TRACK);
    const sessionWithMusic = cold.bytes + (trackFetched ? 0 : trackServed);
    const allowance = Math.min(MUSIC_ALLOWANCE, trackServed);

    expect(sessionWithMusic, `${report('dynamic', cold)} track ${OPT_IN_TRACK} served ${trackServed} B`)
        .toBeLessThanOrEqual(SESSION_BUDGET_BYTES + allowance);
});

test('a whole default session, room phase included, stays inside the brief', async ({ page, request }) => {
    // O-58's residual, as an executed assertion rather than the arithmetic a comment used to
    // carry. `showRoom()` needs the Node realtime server, so the room's fixed set is measured
    // out of band through the same Range-honouring origin and added to the lobby session this
    // file can drive. This case carried the known excess between 2026-09-10 and the owner's
    // 2026-09-19 ceiling; it is inverted back rather than deleted, so the bound is asserted
    // again and the headroom is what a room has left for question and option images.
    const tracker = trackTransfer(page.context());

    await openLobby(page);
    await firstGesture(page);

    const cold = summarise(await tracker.settle());
    const music = await readMusicElement(page);

    const trackServed = await servedLengthOf(request, music.src);
    const trackFetched = cold.media.some((entry) => entry.file === fileNameOf(music.src));
    const allowance = Math.min(MUSIC_ALLOWANCE, trackServed);

    let clips = 0;
    for (const file of ROOM_SOUND_CLIPS) {
        clips += await servedLengthOf(request, `/assets/game-online/sound/${file}`);
    }

    const winVideos = [];
    for (const url of ROOM_WIN_VIDEOS) {
        winVideos.push(await servedLengthOf(request, url));
    }

    // The larger clip, not the sum: a room reveals one winner, and tug-of-war's
    // session-budget.spec.js asserts the loser's clip is never fetched.
    const winVideo = Math.max(...winVideos);
    const session = cold.bytes + (trackFetched ? 0 : trackServed) + clips + winVideo;

    expect(session, `${report('default', cold)} track ${fileNameOf(music.src)} ${trackServed} B`
        + ` + sound fx ${clips} B + win clip ${winVideo} B`)
        .toBeLessThanOrEqual(SESSION_BUDGET_BYTES + allowance);
});
