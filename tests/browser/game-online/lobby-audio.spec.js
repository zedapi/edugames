import { expect, test } from '@playwright/test';

// The online lobby renders without the Node realtime server; the socket just
// fails to connect. Every clip is built with preload="none"
// (`resources/game-online/script.js` makeClip) and the background music
// element ships preload="none", so opening the page must not fetch a single
// audio file — warmMedia() only runs once a room is entered.

const LOBBY_URL = '/uz/games/online';
const VIEW_SETTINGS_KEY = 'edugames:game-online:view-settings';
const AUDIO_REQUEST = /\.(mp3|wav)(\?|$)/i;

test('the lobby issues no audio requests before a room is entered', async ({ page }) => {
    const audioRequests = [];
    page.on('request', (request) => {
        const url = request.url();
        if (AUDIO_REQUEST.test(url.split('#')[0])) audioRequests.push(url);
    });

    await page.goto(LOBBY_URL, { waitUntil: 'domcontentloaded' });
    await page.locator('#lobbyShell').waitFor();
    await page.waitForTimeout(3_000);

    expect(audioRequests, 'audio must stay cold until a room is entered').toEqual([]);

    const music = await page.evaluate(() => {
        const element = document.getElementById('backgroundMusic');

        return element
            ? { preload: element.preload, readyState: element.readyState, networkState: element.networkState }
            : null;
    });

    expect(music).not.toBeNull();
    expect(music.preload).toBe('none');
    expect(music.readyState).toBe(0);
});

// O-50 in docs/ai/owner-decisions.md, extended to this page by O-58 (answered
// 2026-09-10): the music is fetched on the first real play, never at load. A
// stored picker preference is not a play, so the selected track must reach the
// element without a byte on the wire.
test('a stored non-default music track stays cold until a room is entered', async ({ page }) => {
    await page.addInitScript((key) => {
        try {
            window.localStorage.setItem(key, JSON.stringify({ selectedMusicTrackId: 'dynamic' }));
        } catch (_) {}
    }, VIEW_SETTINGS_KEY);

    const audioRequests = [];
    page.on('request', (request) => {
        const url = request.url();
        if (AUDIO_REQUEST.test(url.split('#')[0])) audioRequests.push(url);
    });

    await page.goto(LOBBY_URL, { waitUntil: 'domcontentloaded' });
    await page.locator('#lobbyShell').waitFor();
    await page.waitForTimeout(3_000);

    expect(audioRequests, 'a stored track must stay cold until a room is entered').toEqual([]);

    const music = await page.evaluate(() => {
        const element = document.getElementById('backgroundMusic');

        return element
            ? {
                preload: element.preload,
                readyState: element.readyState,
                networkState: element.networkState,
                src: element.currentSrc || element.src,
            }
            : null;
    });

    expect(music).not.toBeNull();
    expect(music.preload).toBe('none');
    expect(music.readyState).toBe(0);
    // The content hash in the filename is cache-busting, not identity.
    expect(
        music.src.split('/').pop().split('?')[0].replace(/\.[0-9a-f]{8}(\.[a-z0-9]+)$/i, '$1'),
        'the stored preference is applied without fetching',
    ).toBe('audio-1.mp3');
});
