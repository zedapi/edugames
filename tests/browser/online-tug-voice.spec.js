import { readFileSync } from 'node:fs';
import { expect, test } from '@playwright/test';
import { startStand } from './support/online-stand/stand.mjs';

test.use({ launchOptions: { args: ['--use-fake-device-for-media-stream', '--use-fake-ui-for-media-stream'] } });

const HARNESS = `<!doctype html>
<meta charset="utf-8">
<script type="importmap">{"imports":{"socket.io-client":"/__voice/socket.io.js"}}</script>
<script type="module">
import { createConnection } from '/__voice/net/socket.js';
import { reduce, initialState } from '/__voice/room/state.js';
import { createVoice } from '/__voice/room/voice.js';

window.begin = (config) => {
    let state = initialState();
    const audio = new Audio();
    const changes = [];
    const connection = createConnection({
        url: config.socketUrl,
        path: config.socketPath,
        token: config.authToken,
        tokenRefreshUrl: config.tokenRefreshUrl,
        csrfToken: config.csrfToken,
        roomCode: () => state.code,
    });
    const voice = createVoice({
        connection,
        mySide: () => state.mySide,
        audioElement: audio,
        onChange: (next) => changes.push(next),
    });
    const dispatch = (type, payload) => {
        state = reduce(state, { type, payload, at: Date.now() });
        voice.roomChanged(state);
    };
    connection.onEvent((type, payload) => {
        dispatch(type, payload);
        if (type === 'voice:presence') voice.presence(payload);
        if (type === 'voice:signal') voice.signal(payload);
    });
    connection.onStatus((status) => dispatch('connection', { status }));
    window.page = {
        voice,
        changes,
        audio,
        async sit(event, payload) {
            await connection.connect();
            const answer = event === 'room:create' ? await connection.createRoom(payload) : await connection.request(event, payload);
            dispatch(event, answer);
            return { ok: answer.ok, error: answer.error_code, code: state.code };
        },
    };
};
</script>`;

const FILES = {
    'socket.io.js': 'node_modules/socket.io-client/dist/socket.io.esm.min.js',
    'net/socket.js': 'resources/game-online/net/socket.js',
    'net/clock.js': 'resources/game-online/net/clock.js',
    'net/request.js': 'resources/game-online/net/request.js',
    'room/state.js': 'resources/game-online/room/state.js',
    'room/voice.js': 'resources/game-online/room/voice.js',
};

let stand;

test.beforeAll(async () => {
    test.setTimeout(150_000);
    stand = await startStand();
});

test.afterAll(async () => {
    await stand?.stop();
});

async function player(browser, as) {
    const opened = await stand.open(browser, { as, path: '/games/online/new' });
    const { page } = opened;
    const config = await page.evaluate(() => window.__GAME_ONLINE__);
    const origin = new URL(page.url()).origin;

    await page.route(`${origin}/__voice/**`, (route) => {
        const name = new URL(route.request().url()).pathname.slice('/__voice/'.length);

        return name === ''
            ? route.fulfill({ contentType: 'text/html', body: HARNESS })
            : route.fulfill({ contentType: 'text/javascript', body: readFileSync(FILES[name], 'utf8') });
    });
    await page.goto(`${origin}/__voice/`);
    await page.waitForFunction(() => window.begin);
    await page.evaluate((given) => window.begin(given), config);

    return opened;
}

const sit = (page, event, payload) => page.evaluate(([name, given]) => window.page.sit(name, given), [event, payload]);
const voiceState = (page) => page.evaluate(() => window.page.voice.state());
const toggle = (page) => page.evaluate(() => window.page.voice.toggle());
const tracks = (page) => page.evaluate(() => (window.page.audio.srcObject?.getAudioTracks() ?? []).map((track) => track.readyState));

test('two signed in players switch voice on and hear each other', async ({ browser }) => {
    const host = await player(browser, 'host');
    const guest = await player(browser, 'guest');
    const made = await sit(host.page, 'room:create', {
        mode: 'math',
        teamName: 'Anvar',
        timeLimitSec: 180,
        opponentType: 'human',
        language: 'uz',
        visibility: 'private',
        math: { operations: ['add'], difficulty: '1' },
    });
    expect(made).toMatchObject({ ok: true });
    expect(await sit(guest.page, 'room:join', { code: made.code, teamName: 'Malika', ready: true })).toMatchObject({ ok: true });

    for (const { page } of [host, guest]) {
        await expect.poll(async () => (await voiceState(page)).allowed).toBe(true);
    }
    await toggle(host.page);
    await expect.poll(async () => (await voiceState(host.page)).status).toBe('waiting');
    await toggle(guest.page);

    for (const { page } of [host, guest]) {
        await expect.poll(async () => voiceState(page), { timeout: 20_000 }).toMatchObject({ status: 'on', remote: true });
        expect(await page.evaluate(() => window.page.changes.some((change) => change.remote))).toBe(true);
        expect(await tracks(page)).toEqual(['live']);
    }

    await toggle(guest.page);
    await expect.poll(async () => voiceState(host.page)).toMatchObject({ status: 'waiting', remote: false });
    expect(await tracks(host.page)).toEqual([]);

    await toggle(guest.page);
    for (const { page } of [host, guest]) {
        await expect.poll(async () => voiceState(page), { timeout: 20_000 }).toMatchObject({ status: 'on', remote: true });
    }

    await host.context.close();
    await guest.context.close();
});
