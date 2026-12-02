import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { mediaStateUrl, pendingPreview, watchTemporaryImage } from '../../resources/js/lib/media-upload-state.js';

const TEMPLATE = 'https://edugames.test/uz/games/temp-media/__MEDIA__/state';
const UUID = '11111111-1111-4111-8111-111111111111';

const withTimers = async (run) => {
    const original = globalThis.window;
    globalThis.window = { setTimeout: (fn) => fn() };

    try {
        return await run();
    } finally {
        globalThis.window = original;
    }
};

const replies = (...sequence) => {
    const queue = [...sequence];
    const calls = [];

    const request = async (url) => {
        calls.push(url);
        const next = queue.shift() ?? { response: { ok: true, status: 200 }, payload: { data: { state: 'processing' } } };

        return next;
    };

    return { request, calls };
};

const watch = async (sequence, options = {}) => withTimers(async () => {
    const { request, calls } = replies(...sequence);
    globalThis.window.edugamesRequestJson = request;

    const result = await watchTemporaryImage(TEMPLATE, UUID, {}, { delayMs: 0, attempts: 4, ...options });

    return { result, calls };
});

const ok = (state, extra = {}) => ({
    response: { ok: true, status: 200 },
    payload: { data: { state, ...extra } },
});

const status = (code) => ({ response: { ok: false, status: code }, payload: null });

describe('watchTemporaryImage', () => {
    it('names the asset in the url it polls', () => {
        assert.equal(mediaStateUrl(TEMPLATE, UUID), `https://edugames.test/uz/games/temp-media/${UUID}/state`);
        assert.equal(mediaStateUrl('', UUID), '');
        assert.equal(mediaStateUrl(TEMPLATE, ''), '');
    });

    it('answers ready with the preview url the server wrote', async () => {
        const { result } = await watch([ok('processing'), ok('ready', { preview_url: 'https://cdn.test/f/x.webp' })]);

        assert.deepEqual(result, { state: 'ready', previewUrl: 'https://cdn.test/f/x.webp', message: '' });
    });

    it('answers a refusal with the message the server wrote', async () => {
        const { result } = await watch([ok('refused', { message: 'Rasm mavjud emas' })]);

        assert.deepEqual(result, { state: 'refused', previewUrl: '', message: 'Rasm mavjud emas' });
    });

    /**
     * Regression: a refused poll is not an answer about the upload. Reporting `processing` on a 429
     * stopped the watch on the first rate-limited request, so a picture the CDN had already
     * finished was reported unfinished.
     */
    it('retries a rate-limited or failing poll instead of reporting a state it never read', async () => {
        const { result, calls } = await watch([
            status(429),
            status(503),
            ok('ready', { preview_url: 'https://cdn.test/f/y.webp' }),
        ]);

        assert.equal(result.state, 'ready');
        assert.equal(calls.length, 3);
    });

    it('stops asking on a refusal it can read, such as a 404', async () => {
        const { result, calls } = await watch([status(404), ok('ready')]);

        assert.deepEqual(result, { state: 'processing', previewUrl: '', message: '' });
        assert.equal(calls.length, 1);
    });

    it('spends no more than its attempt budget and then leaves the slot to the save', async () => {
        const { result, calls } = await watch([], { attempts: 3 });

        assert.deepEqual(result, { state: 'processing', previewUrl: '', message: '' });
        assert.equal(calls.length, 3);
    });
});

describe('pendingPreview', () => {
    const withUrlStub = (run) => {
        const createObjectURL = URL.createObjectURL;
        const revokeObjectURL = URL.revokeObjectURL;
        const revoked = [];
        let counter = 0;

        URL.createObjectURL = () => `blob:edugames/${++counter}`;
        URL.revokeObjectURL = (url) => revoked.push(url);

        try {
            return run(revoked);
        } finally {
            URL.createObjectURL = createObjectURL;
            URL.revokeObjectURL = revokeObjectURL;
        }
    };

    it('stands in for an upload the CDN has not finished, and releases exactly once', () => {
        withUrlStub((revoked) => {
            const preview = pendingPreview({ name: 'a.webp' });

            assert.equal(preview.url, 'blob:edugames/1');

            preview.release();
            preview.release();

            assert.deepEqual(revoked, ['blob:edugames/1']);
            assert.equal(preview.url, 'blob:edugames/1');
        });
    });

    it('holds nothing when the browser cannot make a url, and releasing is still safe', () => {
        const createObjectURL = URL.createObjectURL;
        const revokeObjectURL = URL.revokeObjectURL;
        const revoked = [];

        URL.createObjectURL = () => {
            throw new Error('unsupported');
        };
        URL.revokeObjectURL = (url) => revoked.push(url);

        try {
            const preview = pendingPreview({ name: 'a.webp' });

            assert.equal(preview.url, '');
            preview.release();
            assert.deepEqual(revoked, []);
        } finally {
            URL.createObjectURL = createObjectURL;
            URL.revokeObjectURL = revokeObjectURL;
        }
    });

    it('survives a browser that refuses to revoke', () => {
        const createObjectURL = URL.createObjectURL;
        const revokeObjectURL = URL.revokeObjectURL;

        URL.createObjectURL = () => 'blob:edugames/x';
        URL.revokeObjectURL = () => {
            throw new Error('unsupported');
        };

        try {
            const preview = pendingPreview({ name: 'a.webp' });

            assert.doesNotThrow(() => preview.release());
        } finally {
            URL.createObjectURL = createObjectURL;
            URL.revokeObjectURL = revokeObjectURL;
        }
    });
});

describe('watchTemporaryImage transport failures', () => {
    it('treats a dropped connection as one unread poll and never rejects', async () => {
        const original = globalThis.window;
        globalThis.window = { setTimeout: (fn) => fn() };

        const calls = [];
        globalThis.window.edugamesRequestJson = async (url) => {
            calls.push(url);

            if (calls.length < 3) {
                throw new TypeError('Failed to fetch');
            }

            return { response: { ok: true, status: 200 }, payload: { data: { state: 'ready', preview_url: 'https://cdn.test/f/z.webp' } } };
        };

        try {
            let result = null;

            await assert.doesNotReject(async () => {
                result = await watchTemporaryImage(TEMPLATE, UUID, {}, { delayMs: 0, attempts: 5 });
            }, 'a dropped connection must not reject out of the watcher');

            assert.deepEqual(result, { state: 'ready', previewUrl: 'https://cdn.test/f/z.webp', message: '' });
            assert.equal(calls.length, 3);
        } finally {
            globalThis.window = original;
        }
    });

    it('answers processing when every poll fails, so the slot is left to the save', async () => {
        const original = globalThis.window;
        globalThis.window = { setTimeout: (fn) => fn() };
        globalThis.window.edugamesRequestJson = async () => {
            throw new TypeError('Failed to fetch');
        };

        try {
            let result = null;

            await assert.doesNotReject(async () => {
                result = await watchTemporaryImage(TEMPLATE, UUID, {}, { delayMs: 0, attempts: 3 });
            }, 'every poll failing must not reject out of the watcher');

            assert.deepEqual(result, { state: 'processing', previewUrl: '', message: '' });
        } finally {
            globalThis.window = original;
        }
    });
});
