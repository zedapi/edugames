import assert from 'node:assert/strict';
import { afterEach, describe, it } from 'node:test';

import { createPlayTokenStore, isRefusedPlayToken } from '../../resources/free-games/shared/play-token.js';

const originalFetch = globalThis.fetch;

afterEach(() => {
    globalThis.fetch = originalFetch;
});

describe('play token recovery', () => {
    it('treats an expired or unrecognised play token as recoverable and nothing else', () => {
        assert.equal(isRefusedPlayToken(403, { error: 'Play token expired' }), true);
        assert.equal(isRefusedPlayToken(403, { error: 'Invalid play token' }), true);
        assert.equal(isRefusedPlayToken(403, { error: 'Invalid round token' }), false);
        assert.equal(isRefusedPlayToken(409, { error: 'Invalid play token' }), false);
        assert.equal(isRefusedPlayToken(403, null), false);
    });

    it('mints one fresh token for concurrent refusals', async () => {
        let calls = 0;

        globalThis.fetch = async () => {
            calls += 1;

            return { ok: true, json: async () => ({ ok: true, play_token: 'fresh' }) };
        };

        const tokens = createPlayTokenStore({ endpoint: '/play-token', csrfToken: 'csrf', initial: 'stale' });
        const results = await Promise.all([tokens.refresh(), tokens.refresh()]);

        assert.deepEqual(results, [true, true]);
        assert.equal(calls, 1);
        assert.equal(tokens.value, 'fresh');
    });

    it('reports a failed mint so the caller shows its error instead of retrying', async () => {
        globalThis.fetch = async () => ({ ok: false, json: async () => ({ ok: false }) });

        const tokens = createPlayTokenStore({ endpoint: '/play-token', csrfToken: 'csrf', initial: 'stale' });

        assert.equal(await tokens.refresh(), false);
        assert.equal(tokens.value, 'stale');
    });
});
