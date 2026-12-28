import assert from 'node:assert/strict';
import { afterEach, describe, it } from 'node:test';

import { normalizePlayerName } from '../../resources/free-games/shared/player-name.js';
import { createPlayTokenStore, isRefusedUsername, usernameRefusal } from '../../resources/free-games/shared/play-token.js';
import { createRoundProgressReporter } from '../../resources/free-games/shared/round-progress.js';
import { sendFreeGameRequest } from '../../resources/free-games/shared/round-request.js';

const originalFetch = globalThis.fetch;

afterEach(() => {
    globalThis.fetch = originalFetch;
});

function reply(status, body) {
    return {
        ok: status >= 200 && status < 300,
        status,
        text: async () => JSON.stringify(body),
        json: async () => body,
    };
}

function scriptedFetch(replies) {
    const calls = [];

    globalThis.fetch = async (url, options = {}) => {
        calls.push({ url: String(url), method: options.method || 'GET', headers: options.headers || {}, body: options.body });

        const next = replies.shift();

        if (next instanceof Error) {
            throw next;
        }

        return typeof next === 'function' ? next(url, options) : next;
    };

    return calls;
}

function tokens(initial = 'page-token', csrf = 'page-csrf') {
    return createPlayTokenStore({ endpoint: '/play-token', csrfToken: csrf, initial });
}

const noDelay = async () => {};

describe('free-game round request', () => {
    for (const [label, first] of [
        ['a refused play token', reply(403, { ok: false, error: 'Invalid play token' })],
        ['an expired play token', reply(403, { ok: false, error: 'Play token expired' })],
        ['an expired CSRF token', reply(419, { message: 'CSRF token mismatch.' })],
    ]) {
        it(`refreshes and resends once with retry=1 after ${label}`, async () => {
            const calls = scriptedFetch([
                first,
                reply(200, { ok: true, play_token: 'fresh-token', csrf_token: 'fresh-csrf' }),
                reply(200, { ok: true, round_token: 'round', play_token: 'fresh-token' }),
            ]);
            const store = tokens();

            const { response, data } = await sendFreeGameRequest({ url: '/rounds', playTokens: store, fields: () => ({ level: 1 }), delay: noDelay });

            assert.equal(response.status, 200);
            assert.equal(data.round_token, 'round');
            assert.deepEqual(calls.map((call) => `${call.method} ${call.url}`), ['POST /rounds', 'GET /play-token', 'POST /rounds?retry=1']);
            assert.equal(JSON.parse(calls[2].body).play_token, 'fresh-token');
            assert.equal(calls[2].headers['X-CSRF-TOKEN'], 'fresh-csrf');
        });
    }

    for (const [label, first] of [
        ['a dropped connection', new TypeError('Failed to fetch')],
        ['a busy round lock', reply(429, { ok: false, error: 'Too many requests' })],
        ['a server error', reply(502, {})],
    ]) {
        it(`waits and resends once with retry=1 after ${label}`, async () => {
            const calls = scriptedFetch([first, reply(200, { ok: true, updated: true })]);
            let waited = 0;

            const { response } = await sendFreeGameRequest({
                url: '/rankings',
                playTokens: tokens(),
                fields: () => ({ score: 4 }),
                delay: async () => {
                    waited += 1;
                },
            });

            assert.equal(response.status, 200);
            assert.equal(waited, 1);
            assert.deepEqual(calls.map((call) => call.url), ['/rankings', '/rankings?retry=1']);
        });
    }

    it('never sends a third attempt and never retries a refusal a resend cannot fix', async () => {
        const repeated = scriptedFetch([reply(502, {}), reply(502, {}), reply(502, {})]);
        const failed = await sendFreeGameRequest({ url: '/rankings', playTokens: tokens(), fields: () => ({}), delay: noDelay });

        assert.equal(failed.response.status, 502);
        assert.equal(repeated.length, 2);

        const refused = scriptedFetch([reply(422, { ok: false, error: 'Score exceeds verified progress' })]);
        const final = await sendFreeGameRequest({ url: '/rankings', playTokens: tokens(), fields: () => ({}), delay: noDelay });

        assert.equal(final.response.status, 422);
        assert.equal(refused.length, 1);
    });

    it('keeps the play token a saved result answers with', async () => {
        scriptedFetch([reply(200, { ok: true, play_token: 'same-or-new' })]);
        const store = tokens();

        await sendFreeGameRequest({ url: '/rankings', playTokens: store, fields: () => ({}), delay: noDelay });

        assert.equal(store.value, 'same-or-new');
    });
});

describe('free-game request deadline', () => {
    function stalledFetch() {
        const calls = [];

        globalThis.fetch = (url, options = {}) => {
            calls.push(String(url));

            return new Promise((resolve, reject) => {
                options.signal?.addEventListener('abort', () => reject(new DOMException('Aborted', 'AbortError')));
            });
        };

        return calls;
    }

    it('gives up on a stalled request, resends once and then reports the failure', { timeout: 2000 }, async () => {
        const calls = stalledFetch();

        const { response } = await sendFreeGameRequest({ url: '/rankings', playTokens: tokens(), fields: () => ({}), delay: noDelay, timeoutMs: 20 });

        assert.equal(response, null);
        assert.deepEqual(calls, ['/rankings', '/rankings?retry=1']);
    });

    it('lets a progress flush finish when a progress post stalls', { timeout: 2000 }, async () => {
        stalledFetch();
        const progress = createRoundProgressReporter({ endpoint: '/progress', csrfToken: 'csrf', timeoutMs: 20 });

        progress.report('round', 3);
        await progress.flush('round');

        assert.ok(true);
    });
});

describe('play token refresh', () => {
    it('refreshes through GET and adopts the CSRF token it returns', async () => {
        const calls = scriptedFetch([reply(200, { ok: true, play_token: 'fresh', csrf_token: 'fresh-csrf' })]);
        const store = tokens('stale', 'stale-csrf');

        assert.equal(await store.refresh(), true);
        assert.equal(store.value, 'fresh');
        assert.equal(store.csrf, 'fresh-csrf');
        assert.equal(calls[0].method, 'GET');
    });

    it('falls back to POST when the server predates the GET refresh', async () => {
        const calls = scriptedFetch([reply(405, {}), reply(200, { ok: true, play_token: 'fresh' })]);
        const store = tokens('stale', 'kept-csrf');

        assert.equal(await store.refresh(), true);
        assert.deepEqual(calls.map((call) => call.method), ['GET', 'POST']);
        assert.equal(calls[1].headers['X-CSRF-TOKEN'], 'kept-csrf');
        assert.equal(store.csrf, 'kept-csrf');
    });

    it('sends progress with the CSRF token current at send time', async () => {
        const calls = scriptedFetch([reply(200, { ok: true })]);
        let csrf = 'old';
        const progress = createRoundProgressReporter({ endpoint: '/progress', csrfToken: () => csrf });

        csrf = 'refreshed';
        await progress.report('round', 3);

        assert.equal(calls[0].headers['X-CSRF-TOKEN'], 'refreshed');
    });
});

describe('player name', () => {
    const refused = [
        '\u3164\uffa0\u115f\u1160','/', ',', '!!!?', '  ', '<b></b>', '😀', '@@@', '#$%', '<3 Ali', '<'];
    const accepted = [
        ['Ali', 'Ali'],
        ['abdurashid', 'abdurashid'],
        ['Nurtaas', 'Nurtaas'],
        ['77777', '77777'],
        ['.', '.'],
        ['O‘g‘il', 'Ogil'],
        ['Тимур', 'Тимур'],
        ['Ali / Vali', 'Ali  Vali'],
        ['  Geo   Player ', 'Geo Player'],
        ['a < b', 'a  b'],
        ['Ali <3', 'Ali'],
        ['x<y>z', 'xz'],
        ['a <<b>> c', 'a c'],
    ];

    for (const name of refused) {
        it(`treats ${JSON.stringify(name)} as a name the server would refuse`, () => {
            assert.equal(normalizePlayerName(name), '');
        });
    }

    for (const [name, expected] of accepted) {
        it(`keeps ${JSON.stringify(name)} as the server would`, () => {
            assert.equal(normalizePlayerName(name), expected);
        });
    }

    it('names the refusal after the server error, not the client rule', () => {
        assert.equal(usernameRefusal(422, { error: 'Username is required' }), 'invalid');
        assert.equal(usernameRefusal(422, { error: 'Username contains forbidden words' }), 'forbidden');
        assert.equal(usernameRefusal(422, { error: 'Invalid settings' }), '');
    });

    it('recognises the two username refusals and nothing else', () => {
        assert.equal(isRefusedUsername(422, { error: 'Username is required' }), true);
        assert.equal(isRefusedUsername(422, { error: 'Username contains forbidden words' }), true);
        assert.equal(isRefusedUsername(422, { error: 'Invalid settings' }), false);
        assert.equal(isRefusedUsername(403, { error: 'Username is required' }), false);
    });
});
