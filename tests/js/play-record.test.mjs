import assert from 'node:assert/strict';
import { afterEach, describe, it } from 'node:test';

import { recordPlay } from '../../resources/js/lib/play-record.js';

const originalFetch = globalThis.fetch;

afterEach(() => {
    globalThis.fetch = originalFetch;
});

function reply(status, body) {
    return {
        ok: status >= 200 && status < 300,
        status,
        json: async () => body,
        clone() {
            return reply(status, body);
        },
    };
}

function scriptedFetch(replies) {
    const calls = [];

    globalThis.fetch = async (url, options = {}) => {
        calls.push({ url: String(url), method: options.method || 'GET', headers: options.headers || {}, body: options.body });

        return replies.shift();
    };

    return calls;
}

const boot = {
    url: '/api/v1/games/set/plays',
    token_url: '/api/v1/games/set/play-token?game=true-false',
    game: 'true-false',
    token: 'page-token',
    csrf: 'page-csrf',
};

describe('page play count', () => {
    for (const [label, refusal] of [
        ['an already used play token', reply(403, { success: false, code: 'invalid_play_token' })],
        ['an expired CSRF token', reply(419, { message: 'CSRF token mismatch.' })],
    ]) {
        it(`mints a replacement and resends once with retry=1 after ${label}`, async () => {
            const calls = scriptedFetch([
                refusal,
                reply(200, { data: { play_token: 'fresh-token', csrf_token: 'fresh-csrf' } }),
                reply(200, { data: { counted: true } }),
            ]);

            assert.equal(await recordPlay(boot), true);
            assert.deepEqual(calls.map((call) => `${call.method} ${call.url}`), [
                'POST /api/v1/games/set/plays',
                'GET /api/v1/games/set/play-token?game=true-false',
                'POST /api/v1/games/set/plays?retry=1',
            ]);
            assert.equal(JSON.parse(calls[2].body).play_token, 'fresh-token');
            assert.equal(calls[2].headers['X-CSRF-TOKEN'], 'fresh-csrf');
        });
    }

    it('does not resend a refusal a new token cannot fix', async () => {
        const calls = scriptedFetch([reply(403, { success: false, code: 'browser_context_required' })]);

        assert.equal(await recordPlay(boot), false);
        assert.equal(calls.length, 1);
    });

    it('gives up after one replacement attempt', async () => {
        const calls = scriptedFetch([
            reply(403, { success: false, code: 'invalid_play_token' }),
            reply(200, { data: { play_token: 'fresh-token', csrf_token: 'fresh-csrf' } }),
            reply(403, { success: false, code: 'invalid_play_token' }),
        ]);

        assert.equal(await recordPlay(boot), false);
        assert.equal(calls.length, 3);
    });
});

describe('page play count delivery', () => {
    for (const [label, first] of [
        ['a dropped connection', null],
        ['a server error', reply(500, {})],
        ['a throttled request', reply(429, {})],
    ]) {
        it(`resends the same play token once with retry=1 after ${label}`, async () => {
            const calls = [];
            const replies = [first, reply(200, { data: { counted: true } })];

            globalThis.fetch = async (url, options = {}) => {
                calls.push({ url: String(url), body: options.body });
                const next = replies.shift();

                if (next === null) throw new TypeError('Failed to fetch');

                return next;
            };

            assert.equal(await recordPlay(boot, { delay: async () => {} }), true);
            assert.deepEqual(calls.map((call) => call.url), ['/api/v1/games/set/plays', '/api/v1/games/set/plays?retry=1']);
            assert.equal(JSON.parse(calls[1].body).play_token, 'page-token');
        });
    }
});

describe('the guest gate on the page-counted rail', () => {
    afterEach(() => {
        delete globalThis.__guestGate;
        delete globalThis.__guestGateBuffer;
    });

    it('hands a successful body to the gate, so the soft arm exists on this rail at all', async () => {
        globalThis.__guestGateBuffer = [];
        globalThis.fetch = async () => reply(200, {
            data: { counted: true, guest_gate: { variant: 'soft', show_modal: true, blocked: false } },
        });

        assert.equal(await recordPlay(boot), true);
        assert.deepEqual(
            globalThis.__guestGateBuffer.map((entry) => [entry.status, entry.data.data.guest_gate.variant]),
            [[200, 'soft']]
        );
    });

    it('hands the refusal body to the gate and never refreshes the play token for it', async () => {
        globalThis.__guestGateBuffer = [];

        const calls = [];

        globalThis.fetch = async (url) => {
            calls.push(String(url));

            return reply(403, { code: 'guest_round_quota', data: { guest_gate: { variant: 'hard', blocked: true } } });
        };

        assert.equal(await recordPlay(boot), false);
        assert.deepEqual(calls, ['/api/v1/games/set/plays']);
        assert.equal(globalThis.__guestGateBuffer[0].data.code, 'guest_round_quota');
    });
});
