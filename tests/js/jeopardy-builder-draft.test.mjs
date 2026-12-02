import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';

/**
 * The board builder is a DOM-bound IIFE, so its autosave runs here as a source slice.
 * What is under test is the recovery it asks for: the shared helper's reload lands on
 * the `beforeunload` unsaved-changes guard this builder registers, so a recycled
 * session has to be recovered by refreshing the token in place instead.
 */

const source = readFileSync(new URL('../../resources/jeopardy/builder.js', import.meta.url), 'utf8');
const persistSlice = source.slice(
    source.indexOf('  async function persistDraftToServer(payload, options = {}) {'),
    source.indexOf('  function flushServerDraft(options = {}) {'),
);

const DRAFT_URL = 'https://edugames.test/uz/games/drafts';

function loadAutosave({ reply = { response: { ok: true, status: 200 }, payload: {} } } = {}) {
    const writes = [];
    const context = {
        draftSyncUrl: DRAFT_URL,
        contentSetUuid: null,
        boot: { gameKey: 'jeopardy' },
        csrfToken: () => 'csrf-old',
        state: {
            isSubmitting: false,
            serverDraftSuperseded: false,
            lastServerDraftSignature: '',
            pendingServerDraftPayload: null,
            pendingServerDraftSignature: '',
            serverDraftWrites: new Set(),
        },
        draftPayloadSignature: (payload) => JSON.stringify(payload),
        stopServerDraftSync: () => {},
        requestJson: async (url, options, config) => {
            writes.push({ url, keepalive: options.keepalive === true, token: options.headers['X-CSRF-TOKEN'], config });

            return reply;
        },
    };

    vm.runInNewContext(persistSlice, context);

    return { context, writes };
}

describe('jeopardy board autosave after the session was recycled', () => {
    it('asks for a token refresh rather than a page reload', async () => {
        const { context, writes } = loadAutosave();

        await context.persistDraftToServer({ title: 'Yangi doska' });

        assert.equal(writes.length, 1);
        assert.equal(writes[0].url, DRAFT_URL);
        assert.equal(writes[0].config.onCsrfMismatch, 'refresh');
    });

    // The token was captured once at boot, so a token the wake-up refresh wrote into the
    // meta tag never reached the autosave and the first attempt was stale by construction.
    it('reads the token at request time instead of the one captured at boot', async () => {
        const { context, writes } = loadAutosave();
        let current = 'csrf-old';
        context.csrfToken = () => current;

        await context.persistDraftToServer({ title: 'Birinchi' });
        current = 'csrf-new';
        await context.persistDraftToServer({ title: 'Ikkinchi' });

        assert.deepEqual(writes.map((write) => write.token), ['csrf-old', 'csrf-new']);
    });
});
