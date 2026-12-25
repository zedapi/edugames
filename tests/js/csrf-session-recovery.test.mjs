import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';

const read = (path) => readFileSync(new URL(path, import.meta.url), 'utf8');

const libSource = read('../../resources/js/lib/csrf-session.js').replace(/^export /gm, '');
const appSource = read('../../resources/js/app.js');
const tugOfWarEntrySource = read('../../resources/js/tug-of-war.js').replace(/^import[\s\S]*?;\s*$/gm, '');

const between = (from, to) => appSource.slice(appSource.indexOf(from), appSource.indexOf(to));

const source = [
    libSource,
    between(
        "const csrfReloadStorageKey = 'edugames:csrf-reload';",
        'const firstPayloadError = (payload) => {',
    ),
    between(
        'const canAutoReloadForCsrf = () => {',
        'const submitFormWithFreshCsrfToken = async (form) => {',
    ),
    'globalThis.requestJsonWithSessionRecovery = requestJsonWithSessionRecovery;',
    'globalThis.watchCsrfTokenIdleRefresh = watchCsrfTokenIdleRefresh;',
].join('\n');

const SESSION_TOKEN_URL = '/session-token';
const DRAFT_URL = 'https://edugames.test/uz/games/drafts';
const IDLE_THRESHOLD_MS = 45 * 60 * 1000;

function jsonResponse(status, body = {}) {
    return {
        ok: status >= 200 && status < 300,
        status,
        json: async () => body,
    };
}

const csrfRefusal = jsonResponse(419, { message: 'CSRF token mismatch.' });
const saved = jsonResponse(200, { ok: true });
const freshToken = jsonResponse(200, { token: 'csrf-new' });
const networkError = () => {
    throw new TypeError('Failed to fetch');
};

function stubPage(handlers, clock) {
    const calls = [];
    const listeners = { window: {}, document: {} };
    const reloads = [];
    const meta = {
        content: 'csrf-old',
        setAttribute(name, value) {
            if (name === 'content') {
                this.content = value;
            }
        },
    };
    const store = new Map();
    const timers = [];
    const window = {
        setTimeout: (callback, delay) => timers.push({ callback, delay }),
        clearTimeout: (id) => {
            timers[id - 1] = null;
        },
        addEventListener: (type, handler) => {
            (listeners.window[type] ||= []).push(handler);
        },
        location: { pathname: '/uz/games/create', search: '', reload: () => reloads.push(clock.now) },
        sessionStorage: {
            getItem: (key) => (store.has(key) ? store.get(key) : null),
            setItem: (key, value) => store.set(key, String(value)),
        },
    };
    const document = {
        addEventListener: (type, handler) => {
            (listeners.document[type] ||= []).push(handler);
        },
        visibilityState: 'visible',
        querySelector: (selector) => (selector === 'meta[name="csrf-token"]' ? meta : null),
        querySelectorAll: () => [],
    };

    return {
        calls,
        timers,
        listeners,
        reloads,
        meta,
        context: {
            window,
            document,
            AbortController,
            Date: { now: () => clock.now },
            fetch: async (url, options = {}) => {
                const target = String(url) === SESSION_TOKEN_URL ? SESSION_TOKEN_URL : DRAFT_URL;
                calls.push({ url: target, token: options.headers?.['X-CSRF-TOKEN'] ?? null });
                const handler = handlers[target];
                const queue = Array.isArray(handler) ? handler : [handler];
                const step = queue.length > 1 ? queue.shift() : queue[0];

                if (step === undefined) {
                    throw new Error(`unexpected fetch ${target}`);
                }

                return typeof step === 'function' ? step(options) : step;
            },
        },
    };
}

function loadRecovery(handlers = {}) {
    const clock = { now: 1_000_000 };
    const page = stubPage(handlers, clock);

    vm.runInNewContext(source, page.context);
    page.context.watchCsrfTokenIdleRefresh();

    const fire = (target, type, event = {}) => (page.listeners[target][type] || [])
        .forEach((handler) => handler({ type, ...event }));

    const draftWrite = (overrides = {}) => page.context.requestJsonWithSessionRecovery(DRAFT_URL, {
        method: 'PUT',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': page.meta.content,
        },
        body: '{}',
        ...overrides,
    }, { onCsrfMismatch: 'refresh' });

    return {
        calls: page.calls,
        timers: page.timers,
        clock,
        meta: page.meta,
        reloads: page.reloads,
        draftWrite,
        request: page.context.requestJsonWithSessionRecovery,
        idle(ms) {
            clock.now += ms;
        },
        wake() {
            fire('document', 'visibilitychange');
        },
        reconnect() {
            fire('window', 'online');
        },
        restore() {
            fire('window', 'pageshow', { persisted: true });
        },
    };
}

const refreshCalls = (calls) => calls.filter((call) => call.url === SESSION_TOKEN_URL);
const draftCalls = (calls) => calls.filter((call) => call.url === DRAFT_URL);

const settle = () => new Promise((resolve) => setImmediate(resolve));

describe('builder draft autosave after the session was recycled', () => {
    // The defect this closes: the autosave asked for a full page reload, which the
    // builder's unsaved-changes guard turns into a "Leave site?" prompt, so the server
    // copy silently stopped advancing while the author kept typing.
    it('refreshes the token and reposts the draft instead of reloading the page', async () => {
        const harness = loadRecovery({
            [DRAFT_URL]: [csrfRefusal, saved],
            [SESSION_TOKEN_URL]: freshToken,
        });

        const { response, csrfMismatch } = await harness.draftWrite();

        assert.equal(response.status, 200);
        assert.equal(csrfMismatch, false);
        assert.deepEqual(draftCalls(harness.calls).map((call) => call.token), ['csrf-old', 'csrf-new']);
        assert.equal(refreshCalls(harness.calls).length, 1);
        assert.deepEqual(harness.reloads, []);
        assert.equal(harness.meta.content, 'csrf-new');
    });

    it('gives up on a token refresh that never answers', async () => {
        const hung = ({ signal }) => new Promise((resolve, reject) => {
            signal.addEventListener('abort', () => reject(new Error('aborted')));
        });
        const harness = loadRecovery({ [DRAFT_URL]: csrfRefusal, [SESSION_TOKEN_URL]: hung });
        const pending = harness.draftWrite();
        await settle();

        const [timer] = harness.timers.filter(Boolean);
        assert.equal(timer.delay, 15000);
        timer.callback();

        assert.equal((await pending).response.status, 419);
        assert.equal(draftCalls(harness.calls).length, 1);
    });

    it('never reloads and stops refreshing for a browser that stores no session cookie', async () => {
        const harness = loadRecovery({
            [DRAFT_URL]: csrfRefusal,
            [SESSION_TOKEN_URL]: freshToken,
        });

        for (let attempt = 0; attempt < 6; attempt += 1) {
            const { csrfMismatch } = await harness.draftWrite();
            assert.equal(csrfMismatch, true);
        }

        assert.deepEqual(harness.reloads, []);
        assert.equal(refreshCalls(harness.calls).length, 2);
        assert.equal(draftCalls(harness.calls).length, 8);
    });

    it('clears the bound on any accepted write, not only on one that followed a refresh', async () => {
        const harness = loadRecovery({
            [DRAFT_URL]: [csrfRefusal, csrfRefusal, csrfRefusal, csrfRefusal, saved, csrfRefusal, saved],
            [SESSION_TOKEN_URL]: freshToken,
        });

        await harness.draftWrite();
        await harness.draftWrite();
        assert.equal(refreshCalls(harness.calls).length, 2);

        assert.equal((await harness.draftWrite()).response.status, 200);
        assert.equal((await harness.draftWrite()).response.status, 200);

        assert.equal(refreshCalls(harness.calls).length, 3);
        assert.deepEqual(harness.reloads, []);
    });

    it('does not spend a refresh on a keepalive write sent while the page is unloading', async () => {
        const harness = loadRecovery({ [DRAFT_URL]: csrfRefusal });

        const { csrfMismatch } = await harness.draftWrite({ keepalive: true });

        assert.equal(csrfMismatch, true);
        assert.equal(refreshCalls(harness.calls).length, 0);
        assert.deepEqual(harness.reloads, []);
    });

    it('leaves the reload path untouched for callers that still ask for it', async () => {
        const harness = loadRecovery({ [DRAFT_URL]: csrfRefusal });

        await harness.request(DRAFT_URL, { method: 'DELETE' }, { onCsrfMismatch: 'reload' });

        assert.equal(refreshCalls(harness.calls).length, 0);
        assert.equal(harness.reloads.length, 1);
    });
});

describe('pre-emptive token refresh when a tab wakes up', () => {
    it('refreshes once the page has been idle longer than the threshold', async () => {
        const harness = loadRecovery({ [SESSION_TOKEN_URL]: freshToken });

        harness.idle(IDLE_THRESHOLD_MS);
        harness.wake();
        await settle();

        assert.equal(refreshCalls(harness.calls).length, 1);
        assert.equal(harness.meta.content, 'csrf-new');
    });

    it('costs nothing on an ordinary tab switch inside the threshold', async () => {
        const harness = loadRecovery({ [SESSION_TOKEN_URL]: freshToken });

        harness.idle(IDLE_THRESHOLD_MS - 1000);

        for (let switches = 0; switches < 5; switches += 1) {
            harness.wake();
            harness.restore();
            harness.reconnect();
        }

        await settle();

        assert.deepEqual(harness.calls, []);
    });

    it('sends one request when two wake events arrive before it answers', async () => {
        const harness = loadRecovery({ [SESSION_TOKEN_URL]: freshToken });

        harness.idle(IDLE_THRESHOLD_MS);
        harness.wake();
        harness.restore();
        harness.reconnect();
        await settle();

        assert.equal(refreshCalls(harness.calls).length, 1);
    });

    it('counts a dropped refresh, so a flapping connection cannot retry on every wake', async () => {
        const harness = loadRecovery({ [SESSION_TOKEN_URL]: networkError });

        harness.idle(IDLE_THRESHOLD_MS);
        harness.wake();
        await settle();
        assert.equal(refreshCalls(harness.calls).length, 1);

        for (let flaps = 0; flaps < 4; flaps += 1) {
            harness.reconnect();
            await settle();
        }

        assert.equal(refreshCalls(harness.calls).length, 1);

        harness.idle(IDLE_THRESHOLD_MS);
        harness.reconnect();
        await settle();

        assert.equal(refreshCalls(harness.calls).length, 2);
    });

    it('counts a completed request as contact, so the next wake-up is free', async () => {
        const harness = loadRecovery({
            [DRAFT_URL]: saved,
            [SESSION_TOKEN_URL]: freshToken,
        });

        harness.idle(IDLE_THRESHOLD_MS);
        await harness.draftWrite();
        harness.wake();
        await settle();

        assert.equal(refreshCalls(harness.calls).length, 0);
    });

    it('asks a guest page only once, however often it is woken', async () => {
        const harness = loadRecovery({ [SESSION_TOKEN_URL]: jsonResponse(401, { message: 'Unauthenticated.' }) });

        for (let wakes = 0; wakes < 4; wakes += 1) {
            harness.idle(IDLE_THRESHOLD_MS);
            harness.wake();
            await settle();
        }

        assert.equal(refreshCalls(harness.calls).length, 1);
    });

    it('refreshes after a back-forward cache restore', async () => {
        const harness = loadRecovery({ [SESSION_TOKEN_URL]: freshToken });

        harness.idle(IDLE_THRESHOLD_MS * 4);
        harness.restore();
        await settle();

        assert.equal(refreshCalls(harness.calls).length, 1);
    });
});

// The quiz wheel and tug-of-war are standalone Vite entries: neither page loads app.js,
// so each has to start the watcher itself or the pre-emptive refresh never runs on the
// two surfaces that produce most of the 419s.
describe('the tug-of-war entry starts the idle refresh watcher', () => {
    it('registers the wake-up listeners and refreshes an idle tab', async () => {
        const clock = { now: 1_000_000 };
        const page = stubPage({ [SESSION_TOKEN_URL]: freshToken }, clock);

        page.context.createContentProtection = () => ({ start: () => {} });
        page.context.window.__EDUGAMES_SECURITY__ = { enabled: false };

        vm.runInNewContext(`${libSource}\n${tugOfWarEntrySource}`, page.context);

        assert.equal((page.listeners.document.visibilitychange || []).length, 1);
        assert.equal((page.listeners.window.pageshow || []).length, 1);
        assert.equal((page.listeners.window.online || []).length, 1);

        clock.now += IDLE_THRESHOLD_MS;
        page.listeners.document.visibilitychange[0]({ type: 'visibilitychange' });
        await settle();

        assert.equal(refreshCalls(page.calls).length, 1);
        assert.equal(page.meta.content, 'csrf-new');
    });
});
