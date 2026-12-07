import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';

const read = (relative) => readFileSync(new URL(`../../${relative}`, import.meta.url), 'utf8');

// The gate module is concatenated rather than imported: this harness strips the script's
// imports, so its helpers have to exist in the same context.
const gateSource = read('resources/js/lib/guest-gate.js')
    .replace(/^import .*?;$/gm, '')
    .replace(/^export /gm, '');

const source = `${gateSource}\n${read('resources/tug-of-war/script.js').replace(/^import[\s\S]*?;\s*$/gm, '')}`;

function jsonResponse(status, body = {}) {
    const response = {
        ok: status >= 200 && status < 300,
        status,
        json: async () => body,
        clone: () => response,
    };

    return response;
}

const ORIGIN = 'https://edugames.uz';
const BASE = `${ORIGIN}/uz/games/tug-of-war/biology`;
const ROUND_A = 'a'.repeat(40);
const PLAY_A = 'b'.repeat(40);

function storedEntry(overrides = {}) {
    const id = overrides.id ?? 'c'.repeat(40);

    return {
        id,
        url: `${BASE}/results`,
        viewer: 'viewer-a',
        playToken: PLAY_A,
        roundToken: 'f'.repeat(40),
        payload: { winner: 'left', reason: 'rope', elapsed_ms: 4200, left_score: 5, right_score: 2, mode: 'quiz' },
        startedWallAt: 990_000,
        createdAt: 995_000,
        attempts: 1,
        restarted: false,
        ...overrides,
    };
}

function memoryStorage() {
    const items = new Map();

    return {
        items,
        get length() {
            return items.size;
        },
        key: (index) => [...items.keys()][index] ?? null,
        getItem: (key) => (items.has(key) ? items.get(key) : null),
        setItem: (key, value) => items.set(key, String(value)),
        removeItem: (key) => items.delete(key),
    };
}

function eventTarget(extra = {}) {
    const listeners = {};

    return {
        ...extra,
        listeners,
        addEventListener(type, listener) {
            (listeners[type] ??= []).push(listener);
        },
        dispatch(type) {
            (listeners[type] ?? []).forEach((listener) => listener({ type }));
        },
    };
}

function loadGame({
    clock = { now: 0, wall: 1_000_000 },
    storage = memoryStorage(),
    manualTimers = false,
    config = {},
} = {}) {
    clock.wall ??= 1_000_000;
    clock.timers ??= [];
    const meta = { content: 'csrf-old', getAttribute(name) { return this[name]; }, setAttribute(name, value) { this[name] = value; } };
    const notice = {
        hidden: true,
        dataset: {},
        text: { textContent: '' },
        pending: { textContent: '' },
        earlier: { textContent: '' },
        querySelector(selector) {
            if (selector.includes('pending')) return this.pending;

            return selector.includes('earlier') ? this.earlier : this.text;
        },
    };
    const window = eventTarget({
        __GAME_CONFIG__: {
            startRoundUrl: `${BASE}/rounds`,
            submitResultUrl: `${BASE}/results`,
            playTokenUrl: `${BASE}/play-token`,
            roundTtlSeconds: 7200,
            resultViewer: 'viewer-a',
            ...config,
        },
        localStorage: storage,
        location: { origin: ORIGIN },
    });
    const document = eventTarget({
        visibilityState: 'visible',
        querySelector: (selector) => (selector === 'meta[name="csrf-token"]' ? meta : null),
    });
    const context = {
        window,
        document,
        RESULT_OUTBOX_STORAGE_KEY: 'edugames:tug-of-war:result-outbox',
        Date: { now: () => clock.wall },
        URL,
        Uint8Array,
        crypto: globalThis.crypto,
        Math: Object.assign(Object.create(Math), { random: () => clock.random ?? 0.5 }),
        fetch: (...args) => clock.fetch?.(...args),
        setTimeout: (callback, delay = 0) => {
            (clock.delays ??= []).push(delay);

            if (manualTimers) {
                clock.timers.push({ callback, delay });

                return clock.timers.length;
            }

            clock.wall += delay;
            callback();

            return 0;
        },
        performance: { now: () => clock.now },
    };

    vm.runInNewContext(`${source}\nglobalThis.TugOfWarGame = TugOfWarGame;`, context);

    const game = Object.create(context.TugOfWarGame.prototype);

    game.elements = { winnerSaveNotice: notice };
    game.state = {
        playToken: 'play-1',
        roundToken: '',
        roundResultSubmitted: false,
        scores: { left: 5, right: 2 },
        mode: 'quiz',
    };

    return { game, meta, notice, clock, storage, window, document, context };
}

const OUTBOX_KEY = 'edugames:tug-of-war:result-outbox';

function storedOutbox(storage) {
    return Object.fromEntries([...storage.items.keys()]
        .filter((key) => key.startsWith(`${OUTBOX_KEY}:`))
        .map((key) => [key.slice(OUTBOX_KEY.length + 1), JSON.parse(storage.getItem(key))]));
}

function storeEntries(storage, entries) {
    entries.forEach((entry) => storage.setItem(`${OUTBOX_KEY}:${entry.id}`, JSON.stringify(entry)));
}

async function settle(rounds = 20) {
    for (let i = 0; i < rounds; i += 1) {
        await new Promise((resolve) => setImmediate(resolve));
    }
}

function script(game, handlers) {
    const calls = [];

    const respond = async (method, fullUrl, payload, options = {}) => {
        const parsed = new URL(fullUrl, ORIGIN);
        const url = `/${parsed.pathname.split('/').pop()}${parsed.search}`;
        calls.push({ method, url, payload, options, fullUrl });
        const path = url.split('?')[0];
        const handler = handlers[`${method} ${path}`];
        const queue = Array.isArray(handler) ? handler : [handler];
        const step = queue.length > 1 ? queue.shift() : queue[0];

        if (step === undefined) {
            throw new Error(`unexpected ${method} ${url}`);
        }

        return typeof step === 'function' ? step(payload, url) : step;
    };

    game.postJson = async (url, payload, options) => respond('POST', url, payload, options);
    game.getJson = async (url) => respond('GET', url, null);

    return calls;
}

const networkError = () => {
    throw new TypeError('Failed to fetch');
};

function failsUntilGiveUp(failure, limit = 60, success = jsonResponse(200, { ok: true, counted: true })) {
    let calls = 0;

    return () => {
        calls += 1;

        if (calls > limit) return success;

        return typeof failure === 'function' ? failure() : failure;
    };
}

const freshToken = jsonResponse(200, { ok: true, play_token: 'play-2', csrf_token: 'csrf-new' });
const result = { winnerSide: 'left', elapsedMs: 4200 };

async function startRound(game, token = 'round-1') {
    const calls = script(game, { 'POST /rounds': jsonResponse(200, { round_token: token, play_token: game.state.playToken }) });
    assert.equal(await game.beginRoundTracking(), true);

    return calls;
}

const recoverableResultRefusals = [
    { name: 'a refused play token', first: jsonResponse(403, { error: 'Invalid play token' }), refresh: true },
    { name: 'an expired CSRF token (419)', first: jsonResponse(419, { message: 'CSRF token mismatch.' }), refresh: true },
    { name: 'a network failure', first: networkError, refresh: false },
    { name: 'the submit cooldown or a lock wait (429)', first: jsonResponse(429, { error: 'Too many requests' }), refresh: false },
    { name: 'a server error (502)', first: jsonResponse(502), refresh: false },
    { name: 'a server error (503)', first: jsonResponse(503), refresh: false },
];

describe('tug-of-war result delivery', () => {
    it('saves a finished round on the first attempt', async () => {
        const { game, notice } = loadGame();
        await startRound(game);
        const calls = script(game, { 'POST /results': jsonResponse(200, { ok: true, counted: true, play_token: 'play-1' }) });

        assert.equal(await game.submitCompletedRound(result, 'rope'), true);
        assert.deepEqual(calls.map((call) => call.url), ['/results']);
        assert.equal(calls[0].payload.round_token, 'round-1');
        assert.equal(calls[0].payload.play_token, 'play-1');
        assert.equal(notice.hidden, true);
    });

    for (const refusal of recoverableResultRefusals) {
        it(`retries once after ${refusal.name} and saves the same round`, async () => {
            const { game, meta, notice } = loadGame();
            await startRound(game);
            const calls = script(game, {
                'POST /results': [refusal.first, jsonResponse(200, { ok: true, counted: true, play_token: 'play-2' })],
                'GET /play-token': freshToken,
            });

            assert.equal(await game.submitCompletedRound(result, 'rope'), true);

            const submits = calls.filter((call) => call.url.startsWith('/results'));
            assert.deepEqual(submits.map((call) => call.url), ['/results', '/results?retry=1']);
            assert.equal(submits[1].payload.round_token, 'round-1');
            assert.equal(submits[1].payload.left_score, 5);
            assert.equal(calls.some((call) => call.url === '/play-token'), refusal.refresh);

            if (refusal.refresh) {
                assert.equal(submits[1].payload.play_token, 'play-2');
                assert.equal(meta.content, 'csrf-new');
            }

            assert.equal(notice.hidden, true);
        });
    }

    for (const refusal of [
        { name: 'an invalid round token (409)', first: jsonResponse(409, { error: 'Invalid round token' }) },
        { name: 'a round that was never started (409)', first: jsonResponse(409, { error: 'Round not started' }) },
        { name: 'an invalid elapsed time (422)', first: jsonResponse(422, { error: 'Invalid elapsed time' }) },
    ]) {
        it(`restarts the round once after ${refusal.name} and tells the player when that is refused too`, async () => {
            const { game, notice } = loadGame();
            await startRound(game);
            const calls = script(game, {
                'POST /results': refusal.first,
                'POST /rounds': jsonResponse(403, { error: 'Forbidden' }),
            });

            assert.equal(await game.submitCompletedRound(result, 'rope'), false);
            assert.deepEqual(calls.map((call) => call.url), ['/results', '/rounds?retry=1']);
            assert.equal(notice.hidden, false);
            assert.equal(notice.dataset.state, 'failed');
            assert.equal(notice.text.textContent, 'resultSaveFailed');
        });

        it(`saves the result through a fresh round after ${refusal.name}`, async () => {
            const { game, notice } = loadGame();
            await startRound(game);
            const calls = script(game, {
                'POST /results': [refusal.first, jsonResponse(200, { ok: true, counted: true })],
                'POST /rounds': jsonResponse(200, { round_token: 'r'.repeat(40) }),
            });

            assert.equal(await game.submitCompletedRound(result, 'rope'), true);
            assert.deepEqual(calls.map((call) => call.url), ['/results', '/rounds?retry=1', '/results?retry=1']);
            assert.equal(calls[2].payload.round_token, 'r'.repeat(40));
            assert.equal(calls[2].payload.elapsed_ms, 0);
            assert.equal(calls[2].payload.left_score, 5);
            assert.equal(notice.hidden, true);
        });
    }

    for (const refusal of recoverableResultRefusals) {
        it(`tells the player when the retry after ${refusal.name} is refused too`, async () => {
            const { game, notice } = loadGame();
            await startRound(game);
            const calls = script(game, {
                'POST /results': [refusal.first, jsonResponse(409, { error: 'Round not started' })],
                'POST /rounds': jsonResponse(403, { error: 'Forbidden' }),
                'GET /play-token': freshToken,
            });

            assert.equal(await game.submitCompletedRound(result, 'rope'), false);
            assert.equal(calls.filter((call) => call.url.startsWith('/results')).length, 2);
            assert.equal(notice.hidden, false);
            assert.equal(notice.dataset.state, 'failed');
        });
    }

    it('keeps retrying while the token refresh fails and tells the player once the round expires', async () => {
        const { game, notice, storage } = loadGame();
        await startRound(game);
        const calls = script(game, {
            'POST /results': failsUntilGiveUp(jsonResponse(419, {})),
            'GET /play-token': networkError,
        });

        assert.equal(await game.submitCompletedRound(result, 'rope'), false);
        assert.ok(calls.filter((call) => call.url.startsWith('/results')).length > 2);
        assert.ok(calls.filter((call) => call.url.startsWith('/results')).length < 60);
        assert.equal(notice.hidden, false);
        assert.equal(notice.dataset.state, 'failed');
        assert.deepEqual(storedOutbox(storage), {});
    });

    it('falls back to a POST refresh when the server only accepts POST', async () => {
        const { game } = loadGame();
        await startRound(game);
        const calls = script(game, {
            'POST /results': [jsonResponse(403, { error: 'Invalid play token' }), jsonResponse(200, { ok: true })],
            'GET /play-token': jsonResponse(405),
            'POST /play-token': freshToken,
        });

        assert.equal(await game.submitCompletedRound(result, 'rope'), true);
        assert.deepEqual(calls.map((call) => `${call.method} ${call.url}`), [
            'POST /results',
            'GET /play-token',
            'POST /play-token',
            'POST /results?retry=1',
        ]);
    });

    it('still saves the finished round when Play Again starts the next one while the result is in flight', async () => {
        const { game, notice } = loadGame();
        await startRound(game, 'round-1');
        let release;
        const gate = new Promise((resolve) => {
            release = resolve;
        });
        const calls = script(game, {
            'POST /results': [async () => {
                await gate;

                return jsonResponse(403, { error: 'Invalid play token' });
            }, jsonResponse(200, { ok: true, counted: true })],
            'POST /rounds': jsonResponse(200, { round_token: 'round-2', play_token: 'play-1' }),
            'GET /play-token': freshToken,
        });

        const submitted = game.submitCompletedRound(result, 'rope');
        game.state.roundToken = '';
        game.state.roundResultSubmitted = false;
        game.state.scores = { left: 0, right: 0 };
        game.roundStart = null;
        assert.equal(await game.beginRoundTracking(), true);
        release();

        assert.equal(await submitted, true);

        const submits = calls.filter((call) => call.url.startsWith('/results'));
        assert.equal(submits.length, 2);
        assert.ok(submits.every((call) => call.payload.round_token === 'round-1'));
        assert.ok(submits.every((call) => call.payload.left_score === 5 && call.payload.right_score === 2));
        assert.equal(game.state.roundToken, 'round-2');
        assert.equal(notice.hidden, true);
    });

    for (const order of ['before', 'after']) {
        it(`never reports a previous round's failed save (${order} the next round saves) as the current round's`, async () => {
            const { game, notice } = loadGame();
            await startRound(game, 'round-1');
            let release;
            const gate = new Promise((resolve) => {
                release = resolve;
            });
            script(game, {
                'POST /results': [async () => {
                    await gate;

                    return jsonResponse(409, { error: 'Round not started' });
                }, jsonResponse(200, { ok: true, counted: true })],
                'POST /rounds': [jsonResponse(200, { round_token: 'round-2', play_token: 'play-1' }), jsonResponse(403, { error: 'Forbidden' })],
            });

            const previous = game.submitCompletedRound(result, 'rope');
            game.state.roundResultSubmitted = false;
            game.roundStart = null;
            assert.equal(await game.beginRoundTracking(), true);

            if (order === 'before') {
                release();
                assert.equal(await previous, false);
                assert.notEqual(notice.dataset.state, 'failed');
                assert.equal(await game.submitCompletedRound(result, 'score'), true);
            } else {
                const current = game.submitCompletedRound(result, 'score');
                await Promise.resolve();
                release();
                assert.equal(await current, true);
                assert.equal(await previous, false);
            }

            assert.equal(notice.dataset.state, 'earlier');
            assert.equal(notice.earlier.textContent, 'resultEarlierFailed');
            assert.equal(notice.text.textContent, '');
        });
    }

    it('hides a stale notice when the current round saves', async () => {
        const { game, notice } = loadGame();
        await startRound(game);
        notice.hidden = false;
        script(game, { 'POST /results': jsonResponse(200, { ok: true, counted: true }) });

        assert.equal(await game.submitCompletedRound(result, 'rope'), true);
        assert.equal(notice.hidden, true);
    });

    it('waits for a round start that is still in flight when the round ends', async () => {
        const { game } = loadGame();
        let release;
        const gate = new Promise((resolve) => {
            release = resolve;
        });
        const calls = script(game, {
            'POST /rounds': async () => {
                await gate;

                return jsonResponse(200, { round_token: 'round-slow', play_token: 'play-1' });
            },
            'POST /results': jsonResponse(200, { ok: true, counted: true }),
        });

        const tracking = game.beginRoundTracking();
        const submitted = game.submitCompletedRound(result, 'rope');
        release();

        assert.equal(await tracking, true);
        assert.equal(await submitted, true);
        assert.equal(calls.find((call) => call.url === '/results').payload.round_token, 'round-slow');
    });

    it('tells the player when the round could not be started at all', async () => {
        const { game, notice } = loadGame();
        const calls = script(game, {
            'POST /rounds': failsUntilGiveUp(jsonResponse(503), 90, jsonResponse(200, { round_token: 'r'.repeat(40) })),
            'POST /results': jsonResponse(200, { ok: true, counted: true }),
        });

        assert.equal(await game.beginRoundTracking(), false);
        assert.equal(await game.submitCompletedRound(result, 'rope'), false);
        assert.equal(calls.filter((call) => call.url.startsWith('/results')).length, 0);
        assert.ok(calls.length < 90);
        assert.equal(notice.hidden, false);
        assert.equal(notice.dataset.state, 'failed');
    });

    it('never claims more elapsed time than has passed since the server started the round', async () => {
        const { game, clock } = loadGame();
        clock.now = 1000;
        await startRound(game);
        clock.now = 31000;
        const calls = script(game, { 'POST /results': jsonResponse(200, { ok: true }) });

        assert.equal(await game.submitCompletedRound({ winnerSide: 'right', elapsedMs: 95000 }, 'time'), true);
        assert.equal(calls[0].payload.elapsed_ms, 30000);
    });

    it('submits a finished round only once', async () => {
        const { game } = loadGame();
        await startRound(game);
        const calls = script(game, { 'POST /results': jsonResponse(200, { ok: true }) });

        await Promise.all([game.submitCompletedRound(result, 'rope'), game.submitCompletedRound(result, 'rope')]);

        assert.equal(calls.length, 1);
    });
});

describe('tug-of-war round start', () => {
    for (const refusal of recoverableResultRefusals) {
        it(`retries once after ${refusal.name} and tracks the round`, async () => {
            const { game } = loadGame();
            const calls = script(game, {
                'POST /rounds': [refusal.first, jsonResponse(200, { round_token: 'round-1', play_token: 'play-2' })],
                'GET /play-token': freshToken,
            });

            assert.equal(await game.beginRoundTracking(), true);
            assert.equal(game.state.roundToken, 'round-1');
            assert.deepEqual(
                calls.filter((call) => call.url.startsWith('/rounds')).map((call) => call.url),
                ['/rounds', '/rounds?retry=1'],
            );
        });
    }

    it('keeps the newer round token when an older start answers late', async () => {
        const { game } = loadGame();
        let release;
        const gate = new Promise((resolve) => {
            release = resolve;
        });
        script(game, {
            'POST /rounds': [async () => {
                await gate;

                return jsonResponse(200, { round_token: 'round-old' });
            }, jsonResponse(200, { round_token: 'round-new' })],
        });

        const older = game.beginRoundTracking();
        await game.beginRoundTracking();
        release();
        await older;

        assert.equal(game.state.roundToken, 'round-new');
    });
});

describe('tug-of-war result outbox', () => {
    it('keeps an unconfirmed result across a reload and saves it from the next page', async () => {
        const storage = memoryStorage();
        const first = loadGame({ storage, manualTimers: true });
        first.game.state.playToken = PLAY_A;
        await startRound(first.game, ROUND_A);
        script(first.game, { 'POST /results': networkError });

        first.game.submitCompletedRound(result, 'rope');
        await settle();

        const entry = Object.values(storedOutbox(storage))[0];
        assert.equal(entry.url, `${BASE}/results`);
        assert.equal(entry.viewer, 'viewer-a');
        assert.equal(entry.roundToken, ROUND_A);
        assert.equal(entry.payload.round_token, undefined);
        assert.equal(entry.payload.left_score, 5);
        assert.equal(entry.playToken, PLAY_A);
        assert.equal(entry.startedWallAt, 1_000_000);
        assert.equal(first.notice.hidden, false);
        assert.equal(first.notice.dataset.state, 'pending');
        assert.equal(first.notice.pending.textContent, 'resultSaving');

        const next = loadGame({ storage, config: { submitResultUrl: `${ORIGIN}/uz/games/tug-of-war/math/results`, playTokenUrl: `${ORIGIN}/uz/games/tug-of-war/math/play-token` } });
        const calls = script(next.game, { 'POST /results': jsonResponse(200, { ok: true, counted: true }) });
        next.game.setupResultOutbox();
        await settle();

        assert.deepEqual(calls.map((call) => call.url), ['/results?retry=1']);
        assert.equal(calls[0].fullUrl, `${BASE}/results?retry=1`);
        assert.equal(calls[0].payload.round_token, ROUND_A);
        assert.equal(calls[0].payload.play_token, PLAY_A);
        assert.deepEqual(storedOutbox(storage), {});
        assert.equal(next.notice.hidden, true);
    });

    it('drops a stored result the server refuses for good without blaming the current page', async () => {
        const storage = memoryStorage();
        storeEntries(storage, [storedEntry()]);
        const { game, notice } = loadGame({ storage });
        const calls = script(game, {
            'POST /results': jsonResponse(409, { error: 'Round not started' }),
            'POST /rounds': jsonResponse(403, { error: 'Forbidden' }),
        });

        game.setupResultOutbox();
        await settle();

        assert.deepEqual(calls.map((call) => call.url), ['/results?retry=1', '/rounds?retry=1']);
        assert.deepEqual(storedOutbox(storage), {});
        assert.equal(notice.dataset.state, 'earlier');
        assert.equal(notice.text.textContent, '');
    });

    it('sends every unconfirmed result with keepalive when the page is hidden or left', async () => {
        for (const leave of ['pagehide', 'visibilitychange']) {
            const { game, storage, window, document } = loadGame({ manualTimers: true });
            await startRound(game);
            const calls = script(game, { 'POST /results': [networkError, jsonResponse(200, { ok: true, counted: true })] });
            game.setupResultOutbox();
            game.submitCompletedRound(result, 'rope');
            await settle();

            if (leave === 'pagehide') {
                window.dispatch('pagehide');
            } else {
                document.visibilityState = 'hidden';
                document.dispatch('visibilitychange');
            }

            await settle();

            const sent = calls.filter((call) => call.url.startsWith('/results'));
            assert.equal(sent.length, 2, leave);
            assert.equal(sent[1].options.keepalive, true, leave);
            assert.equal(sent[1].url, '/results?retry=1', leave);
            assert.equal(sent[1].payload.round_token, 'round-1', leave);
            assert.deepEqual(storedOutbox(storage), {}, leave);
        }
    });

    it('posts keepalive requests with the CSRF header', async () => {
        const { game, clock, context } = loadGame();
        const requests = [];
        clock.fetch = (url, init) => {
            requests.push({ url, init });

            return Promise.resolve(jsonResponse(200));
        };

        await context.TugOfWarGame.prototype.postJson.call(game, '/results', { round_token: 'round-1' }, { keepalive: true });

        assert.equal(requests[0].init.keepalive, true);
        assert.equal(requests[0].init.method, 'POST');
        assert.equal(requests[0].init.credentials, 'same-origin');
        assert.equal(requests[0].init.headers['X-CSRF-TOKEN'], 'csrf-old');
    });

    it('backs off 3 s, 10 s, 30 s, 60 s, 120 s and then 300 s between retries and then saves the round', async () => {
        const { game, clock, notice } = loadGame();
        await startRound(game);
        clock.delays = [];
        const calls = script(game, {
            'POST /results': [networkError, jsonResponse(503), networkError, jsonResponse(502), networkError, jsonResponse(504), networkError, jsonResponse(200, { ok: true, counted: true })],
        });

        assert.equal(await game.submitCompletedRound(result, 'rope'), true);
        assert.deepEqual(clock.delays.filter((delay) => delay !== 2200), [3000, 10000, 30000, 60000, 120000, 300000, 300000]);
        assert.equal(calls.length, 8);
        assert.ok(calls.slice(1).every((call) => call.url === '/results?retry=1'));
        assert.equal(notice.hidden, true);
    });

    for (const wake of ['online', 'visible', 'pageshow']) {
        it(`retries a waiting result at once when the page comes back (${wake})`, async () => {
            const { game, storage, window, document, clock } = loadGame({ manualTimers: true });
            await startRound(game);
            const calls = script(game, { 'POST /results': [networkError, jsonResponse(200, { ok: true, counted: true })] });
            game.setupResultOutbox();
            const submitted = game.submitCompletedRound(result, 'rope');
            await settle();
            assert.equal(calls.length, 1);
            clock.wall += 5000;

            if (wake === 'visible') {
                document.visibilityState = 'visible';
                document.dispatch('visibilitychange');
            } else {
                window.dispatch(wake);
            }

            assert.equal(await submitted, true);
            assert.equal(calls.length, 2);
            assert.deepEqual(storedOutbox(storage), {});
        });
    }

    it('keeps one request in flight per result however often it is flushed', async () => {
        const { game, window, document, clock } = loadGame({ manualTimers: true });
        await startRound(game);
        let release;
        const gate = new Promise((resolve) => {
            release = resolve;
        });
        const calls = script(game, {
            'POST /results': [networkError, async () => {
                await gate;

                return jsonResponse(200, { ok: true, counted: true });
            }],
        });
        game.setupResultOutbox();
        const submitted = game.submitCompletedRound(result, 'rope');
        await settle();
        clock.wall += 5000;

        window.dispatch('online');
        window.dispatch('online');
        document.dispatch('visibilitychange');
        window.dispatch('pageshow');
        await settle();
        release();

        assert.equal(await submitted, true);
        assert.equal(calls.length, 2);
    });

    it('tells the player once an unsent result outlives the round', async () => {
        const { game, notice, storage } = loadGame();
        await startRound(game);
        const calls = script(game, { 'POST /results': failsUntilGiveUp(networkError) });

        assert.equal(await game.submitCompletedRound(result, 'rope'), false);
        assert.ok(calls.length > 5 && calls.length < 60);
        assert.equal(notice.dataset.state, 'failed');
        assert.equal(notice.text.textContent, 'resultSaveFailed');
        assert.equal(notice.hidden, false);
        assert.deepEqual(storedOutbox(storage), {});
    });

    it('keeps retrying a round start that fails until it is tracked', async () => {
        const { game, clock } = loadGame();
        clock.delays = [];
        script(game, {
            'POST /rounds': [networkError, jsonResponse(502), networkError, jsonResponse(200, { round_token: 'round-1' })],
        });

        assert.equal(await game.beginRoundTracking(), true);
        assert.deepEqual(clock.delays, [3000, 10000, 30000]);
        assert.equal(game.state.roundToken, 'round-1');
    });

    it('shows the saving state while the round start is still pending at the end of the round', async () => {
        const { game, notice } = loadGame();
        let release;
        const gate = new Promise((resolve) => {
            release = resolve;
        });
        script(game, {
            'POST /rounds': async () => {
                await gate;

                return jsonResponse(200, { round_token: 'round-1' });
            },
            'POST /results': jsonResponse(200, { ok: true, counted: true }),
        });

        game.beginRoundTracking();
        const submitted = game.submitCompletedRound(result, 'rope');
        assert.equal(notice.dataset.state, 'pending');
        assert.equal(notice.hidden, false);
        release();

        assert.equal(await submitted, true);
        assert.equal(notice.hidden, true);
    });
});

describe('tug-of-war result outbox hardening', () => {
    async function flushStored(entries, handlers, options = {}) {
        const storage = memoryStorage();
        storeEntries(storage, entries);
        const loaded = loadGame({ storage, ...options });
        const calls = script(loaded.game, handlers);
        loaded.game.setupResultOutbox();
        await settle(60);

        return { ...loaded, calls, storage };
    }

    const saved = { 'POST /results': jsonResponse(200, { ok: true, counted: true }) };

    for (const [name, overrides] of [
        ['another origin', { url: 'https://evil.example/uz/games/tug-of-war/biology/results' }],
        ['a query string', { url: `${BASE}/results?_method=DELETE` }],
        ['a path outside tug-of-war results', { url: `${ORIGIN}/uz/profile/delete` }],
        ['a play-token path', { url: `${BASE}/play-token` }],
        ['an unknown winner', { payload: { ...storedEntry().payload, winner: 'nobody' } }],
        ['an elapsed time beyond the round', { payload: { ...storedEntry().payload, elapsed_ms: 99_000_000 } }],
        ['a malformed round token', { roundToken: 'x' }],
        ['a malformed play token', { playToken: '<script>' }],
        ['no viewer', { viewer: undefined }],
    ]) {
        it(`drops a stored result with ${name} without sending it`, async () => {
            const { calls, storage } = await flushStored([storedEntry(overrides)], saved);

            assert.equal(calls.length, 0);
            assert.deepEqual(storedOutbox(storage), {});
        });
    }

    it('sends only the allowlisted result fields of a stored entry', async () => {
        const entry = storedEntry({ payload: { ...storedEntry().payload, _method: 'DELETE', email: 'x@example.com' } });
        const { calls } = await flushStored([entry], saved);

        assert.equal(calls.length, 1);
        assert.deepEqual(Object.keys(calls[0].payload).sort(), ['elapsed_ms', 'left_score', 'mode', 'play_token', 'reason', 'right_score', 'round_token', 'winner']);
        assert.equal(calls[0].fullUrl, `${BASE}/results?retry=1`);
    });

    it('never lets a stored entry push its expiry anchor into the future', async () => {
        const { game, storage } = await flushStored([storedEntry({ startedWallAt: 9e15, createdAt: 9e15 })], { 'POST /results': jsonResponse(503) }, { manualTimers: true });
        const entry = game.outboxEntries().get('c'.repeat(40));

        assert.ok(entry.startedWallAt <= 1_000_000 && entry.createdAt <= 1_000_000);
        assert.ok(game.outboxCeiling(entry) <= 1_000_000 + 7_200_000 + 1_800_000);
        assert.ok(storedOutbox(storage)['c'.repeat(40)].startedWallAt <= 1_000_000);
    });

    it('drops a stored entry whose id is not its storage key', async () => {
        const storage = memoryStorage();
        storage.setItem(`${OUTBOX_KEY}:${'d'.repeat(40)}`, JSON.stringify(storedEntry()));
        const { game } = loadGame({ storage });
        const calls = script(game, saved);
        game.setupResultOutbox();
        await settle();

        assert.equal(calls.length, 0);
        assert.deepEqual(storedOutbox(storage), {});
    });

    it('flushes only the results of the viewer who played them', async () => {
        const mine = storedEntry();
        const theirs = storedEntry({ id: 'e'.repeat(40), viewer: 'viewer-b', roundToken: 'g'.repeat(40) });
        const { calls, storage } = await flushStored([mine, theirs], saved);

        assert.deepEqual(calls.map((call) => call.payload.round_token), [mine.roundToken]);
        assert.deepEqual(Object.keys(storedOutbox(storage)), [theirs.id]);
    });

    it('flushes results marked with a previous key after a key rotation', async () => {
        const rotated = storedEntry({ viewer: 'viewer-old' });
        const { calls, storage } = await flushStored([rotated], saved, { config: { resultViewer: 'viewer-new', previousResultViewers: ['viewer-old'] } });

        assert.equal(calls.length, 1);
        assert.deepEqual(storedOutbox(storage), {});
    });

    it('drains a backlog after an outage at the server cooldown without a single 429', async () => {
        let lastSaved = -Infinity;
        let refused = 0;
        const entries = ['1', '2', '3', '4'].map((digit) => storedEntry({ id: digit.repeat(40), attempts: 6, roundToken: `${digit}${'f'.repeat(39)}` }));
        const clock = { now: 0, wall: 1_000_000 };
        const { calls, storage } = await flushStored(entries, {
            'POST /results': () => {
                if (clock.wall - lastSaved < 2000) {
                    refused += 1;

                    return jsonResponse(429, { error: 'Too many requests' });
                }

                lastSaved = clock.wall;

                return jsonResponse(200, { ok: true, counted: true });
            },
        }, { clock });

        assert.deepEqual(storedOutbox(storage), {});
        assert.equal(refused, 0);
        assert.equal(calls.length, 4);
        assert.ok(clock.wall - 1_000_000 <= 15_000);
    });

    it('retries a cooldown refusal after about 3 s whatever the attempt count', async () => {
        const clock = { now: 0, wall: 1_000_000 };
        const { calls, storage } = await flushStored([storedEntry({ attempts: 6 })], {
            'POST /results': [jsonResponse(429, { error: 'Too many requests' }), jsonResponse(200, { ok: true, counted: true })],
        }, { clock });

        assert.equal(calls.length, 2);
        assert.ok(clock.delays.includes(3000));
        assert.ok(!clock.delays.some((delay) => delay > 3750));
        assert.deepEqual(storedOutbox(storage), {});
    });

    it('spreads retries by up to a quarter of each delay', async () => {
        const delaysFor = async (random) => {
            const clock = { now: 0, wall: 1_000_000, random };
            const { game } = loadGame({ clock });
            await startRound(game);
            clock.delays = [];
            script(game, { 'POST /results': [networkError, jsonResponse(200, { ok: true, counted: true })] });
            await game.submitCompletedRound(result, 'rope');

            return clock.delays[0];
        };

        assert.equal(await delaysFor(0), 2250);
        assert.equal(await delaysFor(0.999999), 3750);
    });

    it('waits the minimum spacing before an event-triggered retry of a just-tried result', async () => {
        const { game, window, clock } = loadGame({ manualTimers: true });
        await startRound(game);
        const calls = script(game, { 'POST /results': [networkError, jsonResponse(200, { ok: true, counted: true })] });
        game.setupResultOutbox();
        const submitted = game.submitCompletedRound(result, 'rope');
        await settle();

        window.dispatch('online');
        await settle();
        assert.equal(calls.length, 1);

        clock.wall += 3000;
        clock.timers.splice(0).forEach((timer) => timer.callback());
        assert.equal(await submitted, true);
        assert.equal(calls.length, 2);
    });
});

describe('tug-of-war result outbox zero-loss paths', () => {
    function gated() {
        let release;
        const gate = new Promise((resolve) => {
            release = resolve;
        });

        return { gate, release: (value) => release(value) };
    }

    it('stores the result before its first request is answered', async () => {
        const { game, storage } = loadGame();
        await startRound(game, ROUND_A);
        const { gate, release } = gated();
        script(game, { 'POST /results': async () => gate });

        const submitted = game.submitCompletedRound(result, 'rope');
        await settle();

        const stored = Object.values(storedOutbox(storage));
        assert.equal(stored.length, 1);
        assert.equal(stored[0].roundToken, ROUND_A);
        assert.equal(stored[0].payload.left_score, 5);

        release(jsonResponse(200, { ok: true, counted: true }));
        assert.equal(await submitted, true);
        assert.deepEqual(storedOutbox(storage), {});
    });

    it('stores the result before the round start answers', async () => {
        const { game, storage } = loadGame();
        const { gate, release } = gated();
        script(game, {
            'POST /rounds': async () => gate,
            'POST /results': jsonResponse(200, { ok: true, counted: true }),
        });

        game.beginRoundTracking();
        const submitted = game.submitCompletedRound(result, 'rope');
        await settle();

        const stored = Object.values(storedOutbox(storage));
        assert.equal(stored.length, 1);
        assert.equal(stored[0].roundToken, '');

        release(jsonResponse(200, { round_token: ROUND_A }));
        assert.equal(await submitted, true);
    });

    it('flushes stored results when the page initialises', async () => {
        const storage = memoryStorage();
        storeEntries(storage, [storedEntry()]);
        const { game } = loadGame({ storage });
        const calls = script(game, { 'POST /results': jsonResponse(200, { ok: true, counted: true }) });

        [
            'cacheElements', 'setupModeUi', 'setupSetupWizard', 'setupTeamNameInputs', 'setupEventListeners',
            'setupSecurityMeasures', 'disableCopyPaste', 'enableNativeSelection', 'setupViewControls',
            'warmUpFeedbackAudio', 'refreshI18nUi', 'showSetupDialog', 'resetGame', 'fitBoardToViewport',
            'autoFitAllProblemTexts',
        ].forEach((name) => {
            game[name] = () => {};
        });
        game.isSecurityEnabled = () => false;
        game.isMathMode = () => true;

        game.init();
        await settle();

        assert.deepEqual(calls.map((call) => call.url), ['/results?retry=1']);
        assert.deepEqual(storedOutbox(storage), {});
    });

    it('anchors the give-up time at the round start, not at the submit', async () => {
        const { game, clock, notice } = loadGame();
        await startRound(game);
        clock.wall += 3_600_000;
        script(game, { 'POST /results': failsUntilGiveUp(networkError) });

        assert.equal(await game.submitCompletedRound(result, 'rope'), false);
        assert.ok(clock.wall <= 1_000_000 + 7_200_000 + 1_800_000 + 300_000);
        assert.equal(notice.dataset.state, 'failed');
    });

    it('keeps trying after the device clock jumps past the give-up time and saves what the server accepts', async () => {
        const storage = memoryStorage();
        storeEntries(storage, [storedEntry()]);
        const clock = { now: 0, wall: 1_000_000 + 5 * 3_600_000 };
        const { game } = loadGame({ storage, clock });
        const calls = script(game, { 'POST /results': jsonResponse(200, { ok: true, counted: true }) });

        game.setupResultOutbox();
        await settle();

        assert.equal(calls.length, 1);
        assert.deepEqual(storedOutbox(storage), {});
    });

    it('keeps saving a finished round whose start still failed when Play Again began the next one', async () => {
        const { game, clock } = loadGame({ manualTimers: true });
        let starts = 0;
        const calls = script(game, {
            'POST /rounds': () => {
                starts += 1;

                if (starts === 2) return jsonResponse(200, { round_token: 'n'.repeat(40) });
                if (starts === 4) return jsonResponse(200, { round_token: 'o'.repeat(40) });

                throw new TypeError('Failed to fetch');
            },
            'POST /results': jsonResponse(200, { ok: true, counted: true }),
        });

        game.beginRoundTracking();
        const previous = game.submitCompletedRound(result, 'rope');
        await settle();

        game.state.roundResultSubmitted = false;
        game.state.scores = { left: 0, right: 0 };
        game.roundStart = null;
        assert.equal(await game.beginRoundTracking(), true);

        clock.timers.splice(0).forEach((timer) => timer.callback());
        assert.equal(await previous, true);

        const saved = calls.filter((call) => call.url.startsWith('/results'));
        assert.equal(saved.length, 1);
        assert.equal(saved[0].payload.round_token, 'o'.repeat(40));
        assert.equal(saved[0].payload.left_score, 5);
    });

    it('reports a previous round that can never be started as an earlier result, not the current one', async () => {
        const { game, notice, clock } = loadGame({ manualTimers: true });
        let starts = 0;
        script(game, {
            'POST /rounds': () => {
                starts += 1;

                if (starts === 1) throw new TypeError('Failed to fetch');
                if (starts === 2) return jsonResponse(200, { round_token: 'n'.repeat(40) });

                return jsonResponse(403, { error: 'Forbidden' });
            },
        });

        game.beginRoundTracking();
        const previous = game.submitCompletedRound(result, 'rope');
        await settle();
        game.state.roundResultSubmitted = false;
        game.roundStart = null;
        game.setResultSaveNotice('hidden');
        assert.equal(await game.beginRoundTracking(), true);

        clock.timers.splice(0).forEach((timer) => timer.callback());
        assert.equal(await previous, false);
        assert.equal(notice.dataset.state, 'earlier');
        assert.equal(notice.text.textContent, '');
    });

    it('never shows a previous round that is still saving as the current round saving', async () => {
        const { game, notice } = loadGame({ manualTimers: true });
        await startRound(game, 'round-1');
        script(game, {
            'POST /results': networkError,
            'POST /rounds': jsonResponse(200, { round_token: 'round-2' }),
        });

        game.submitCompletedRound(result, 'rope');
        game.state.roundResultSubmitted = false;
        game.roundStart = null;
        game.setResultSaveNotice('hidden');
        assert.equal(await game.beginRoundTracking(), true);
        await settle();

        assert.equal(notice.hidden, true);
    });

    it('keeps each outbox entry under its own key so two tabs never drop each other', async () => {
        const storage = memoryStorage();
        const tabA = loadGame({ storage });
        const tabB = loadGame({ storage });
        const realSet = storage.setItem;
        let interleaved = false;
        storage.setItem = (key, value) => {
            if (!interleaved) {
                interleaved = true;
                tabB.game.putOutboxEntry(storedEntry({ id: 'e'.repeat(40) }));
            }

            realSet(key, value);
        };

        tabA.game.putOutboxEntry(storedEntry());

        assert.deepEqual(Object.keys(storedOutbox(storage)).sort(), ['c'.repeat(40), 'e'.repeat(40)]);
        assert.ok([...storage.items.keys()].every((key) => key.startsWith(`${OUTBOX_KEY}:`)));
    });
});

describe('tug-of-war result outbox restart and replay bounds', () => {
    it('restarts a refused round only once', async () => {
        const { game, notice } = loadGame();
        await startRound(game);
        const calls = script(game, {
            'POST /results': jsonResponse(409, { error: 'Round not started' }),
            'POST /rounds': [
                jsonResponse(200, { round_token: 'r'.repeat(40) }),
                jsonResponse(200, { round_token: 's'.repeat(40) }),
                jsonResponse(200, { round_token: 't'.repeat(40) }),
                jsonResponse(403, { error: 'Forbidden' }),
            ],
        });

        assert.equal(await game.submitCompletedRound(result, 'rope'), false);
        assert.deepEqual(calls.map((call) => call.url), ['/results', '/rounds?retry=1', '/results?retry=1']);
        assert.equal(notice.dataset.state, 'failed');
    });

    it('sends a restarted round with an elapsed time of 0', async () => {
        const { game, clock } = loadGame();
        clock.now = 1000;
        await startRound(game);
        clock.now = 31000;
        const calls = script(game, {
            'POST /results': [jsonResponse(409, { error: 'Round not started' }), jsonResponse(200, { ok: true, counted: true })],
            'POST /rounds': jsonResponse(200, { round_token: 'r'.repeat(40) }),
        });

        assert.equal(await game.submitCompletedRound(result, 'rope'), true);

        const sent = calls.filter((call) => call.url.startsWith('/results'));
        assert.equal(sent[0].payload.elapsed_ms, 4200);
        assert.equal(sent[1].payload.elapsed_ms, 0);
    });

    it('sends a stored entry that starts its own round with an elapsed time of 0', async () => {
        const storage = memoryStorage();
        storeEntries(storage, [storedEntry({ roundToken: '' })]);
        const { game } = loadGame({ storage });
        const calls = script(game, {
            'POST /rounds': jsonResponse(200, { round_token: 'r'.repeat(40) }),
            'POST /results': jsonResponse(200, { ok: true, counted: true }),
        });

        game.setupResultOutbox();
        await settle();

        assert.deepEqual(calls.map((call) => call.url), ['/rounds?retry=1', '/results?retry=1']);
        assert.equal(calls[1].payload.elapsed_ms, 0);
        assert.equal(calls[1].payload.round_token, 'r'.repeat(40));
    });

    it('never resends an entry another tab already delivered', async () => {
        const storage = memoryStorage();
        storeEntries(storage, [storedEntry()]);
        const clock = { now: 0, wall: 1_000_000 };
        const tabB = loadGame({ storage, clock, manualTimers: true });
        const callsB = script(tabB.game, { 'POST /results': [networkError, jsonResponse(200, { ok: true, counted: true })] });
        tabB.game.setupResultOutbox();
        await settle();
        assert.equal(callsB.length, 1);

        clock.wall += 1000;
        const tabA = loadGame({ storage, clock });
        const callsA = script(tabA.game, { 'POST /results': jsonResponse(200, { ok: true, counted: true }) });
        tabA.game.setupResultOutbox();
        await settle();
        assert.equal(callsA.length, 1);
        assert.deepEqual(storedOutbox(storage), {});

        clock.wall += 5000;
        clock.timers.splice(0).forEach((timer) => timer.callback());
        await settle();

        assert.equal(callsB.length, 1);
        assert.equal(tabB.game.outboxEntries().size, 0);
    });
});
