import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';

const ORIGIN = 'https://edugames.uz';
const workerSource = readFileSync(new URL('../../public/service-worker.js', import.meta.url), 'utf8');
const reloadSource = readFileSync(new URL('../../public/legacy-reload.js', import.meta.url), 'utf8');
const NON_LOCALE_SITE_PATHS = [
    '/email/unsubscribe/1/news',
    '/admin',
    '/admin/login',
    '/admin/users/1/edit',
    '/admin-media/users/1/avatar/2',
    '/auth/google/redirect',
    '/auth/google/callback',
    `/impersonation/enter/${'a'.repeat(64)}`,
    '/api/search',
    '/api/v1/geo/regions',
    '/filament/exports/1/download',
    '/livewire-53ac0bbe/livewire.js',
    '/broadcasting/auth',
    '/session-token',
    '/sitemap.xml',
    '/up',
    '/internal/health',
    '/avatar/a.webp',
    '/storage/a.png',
];
const LEGACY_PATHS = [
    '/',
    '/dashboard',
    '/game/arqon',
    '/games/colors',
    '/pricing',
    '/payments',
    '/settings',
    '/support/tickets',
    '/privacy',
    '/login',
    '/subjects/1',
    '/emails',
    '/upload',
    '/administrator',
];

function bootWorker({ active = `${ORIGIN}/service-worker.js`, waiting = null, clientUrls = [] } = {}) {
    const listeners = {};
    const state = {
        cacheNames: ['edugames-static-v1', 'edugames-static-v0', 'edugames-shell-v2', 'unrelated'],
        deleted: [],
        navigated: [],
        skipWaiting: 0,
        unregistered: 0,
        matchAllOptions: null,
    };
    const self = {
        location: new URL(`${ORIGIN}/service-worker.js`),
        registration: {
            active: active ? { scriptURL: active } : null,
            waiting: waiting ? { scriptURL: waiting } : null,
            unregister: async () => {
                state.unregistered += 1;

                return true;
            },
        },
        skipWaiting: async () => {
            state.skipWaiting += 1;
        },
        clients: {
            matchAll: async (options) => {
                state.matchAllOptions = options;

                return clientUrls.map((url) => ({
                    url,
                    navigate: async (target) => {
                        state.navigated.push(target);

                        return null;
                    },
                }));
            },
        },
        addEventListener: (type, handler) => {
            listeners[type] = handler;
        },
    };
    const caches = {
        keys: async () => state.cacheNames.slice(),
        delete: async (name) => {
            state.deleted.push(name);

            return true;
        },
    };

    vm.runInNewContext(workerSource, { self, caches, URL, Promise });

    const dispatch = async (type) => {
        const pending = [];

        listeners[type]?.({ waitUntil: (promise) => pending.push(promise) });

        return Promise.allSettled(pending);
    };

    return { listeners, state, dispatch };
}

function runReload({ pathname, top = null, stored = {}, storageThrows = false }) {
    const state = { reloads: 0, stored: { ...stored } };
    const sessionStorage = {
        getItem: (key) => {
            if (storageThrows) {
                throw new Error('denied');
            }

            return Object.hasOwn(state.stored, key) ? state.stored[key] : null;
        },
        setItem: (key, value) => {
            if (storageThrows) {
                throw new Error('denied');
            }

            state.stored[key] = String(value);
        },
    };
    const self = {
        location: {
            pathname,
            reload: () => {
                state.reloads += 1;
            },
        },
        sessionStorage,
    };

    self.top = top ?? self;
    self.self = self;

    vm.runInNewContext(reloadSource, { window: self, self, location: self.location, sessionStorage });

    return state;
}

describe('legacy service worker kill switch', () => {
    it('registers no fetch handler', () => {
        const { listeners } = bootWorker();

        assert.equal(Object.hasOwn(listeners, 'fetch'), false);
        assert.deepEqual(Object.keys(listeners).sort(), ['activate', 'install']);
    });

    it('takes over immediately when the registration still runs the legacy script', async () => {
        const { state, dispatch } = bootWorker();
        const results = await dispatch('install');

        assert.deepEqual(results.map((result) => result.status), ['fulfilled']);
        assert.equal(state.skipWaiting, 1);
    });

    it('refuses to install over the current worker', async () => {
        for (const registration of [
            { active: `${ORIGIN}/sw.js` },
            { active: null, waiting: `${ORIGIN}/sw.js` },
        ]) {
            const { state, dispatch } = bootWorker(registration);
            const results = await dispatch('install');

            assert.deepEqual(results.map((result) => result.status), ['rejected']);
            assert.equal(state.skipWaiting, 0);
        }
    });

    it('installs on a fresh registration made by a stale legacy page', async () => {
        const { state, dispatch } = bootWorker({ active: null });
        const results = await dispatch('install');

        assert.deepEqual(results.map((result) => result.status), ['fulfilled']);
        assert.equal(state.skipWaiting, 1);
    });

    it('deletes only legacy static caches, unregisters, and reloads legacy windows once', async () => {
        const { state, dispatch } = bootWorker({
            clientUrls: [
                `${ORIGIN}/dashboard`,
                `${ORIGIN}/game/arqon`,
                `${ORIGIN}/uz/games`,
                `${ORIGIN}/en`,
            ],
        });

        await dispatch('activate');

        assert.deepEqual(state.deleted.sort(), ['edugames-static-v0', 'edugames-static-v1']);
        assert.equal(state.unregistered, 1);
        assert.equal(JSON.stringify(state.matchAllOptions), JSON.stringify({ type: 'window' }));
        assert.deepEqual(state.navigated, [`${ORIGIN}/dashboard`, `${ORIGIN}/game/arqon`]);
    });

    for (const path of NON_LOCALE_SITE_PATHS) {
        it(`leaves the current-site page ${path} unreloaded`, async () => {
            const { state, dispatch } = bootWorker({ clientUrls: [`${ORIGIN}${path}?a=1`] });

            await dispatch('activate');

            assert.equal(state.unregistered, 1);
            assert.deepEqual(state.navigated, []);
        });
    }

    it('still reloads every legacy path', async () => {
        const clientUrls = LEGACY_PATHS.map((path) => `${ORIGIN}${path}`);
        const { state, dispatch } = bootWorker({ clientUrls });

        await dispatch('activate');

        assert.deepEqual(state.navigated, clientUrls);
    });
});

describe('legacy page reload script', () => {
    it('reloads a legacy page once and records the path', () => {
        const state = runReload({ pathname: '/dashboard' });

        assert.equal(state.reloads, 1);
        assert.deepEqual(Object.values(state.stored), ['/dashboard']);
    });

    it('does not reload the same legacy path twice in one tab session', () => {
        const first = runReload({ pathname: '/settings' });
        const second = runReload({ pathname: '/settings', stored: first.stored });

        assert.equal(first.reloads, 1);
        assert.equal(second.reloads, 0);
    });

    it('never reloads a page of the current site', () => {
        for (const pathname of ['/uz', '/uz/', '/en/games/tug-of-war', '/ru/dashboard', '/de', '/es/pricing']) {
            assert.equal(runReload({ pathname }).reloads, 0, pathname);
        }
    });

    for (const pathname of NON_LOCALE_SITE_PATHS) {
        it(`never reloads the current-site page ${pathname}`, () => {
            assert.equal(runReload({ pathname }).reloads, 0);
        });
    }

    it('still reloads every legacy path once', () => {
        for (const pathname of LEGACY_PATHS) {
            assert.equal(runReload({ pathname }).reloads, 1, pathname);
        }
    });

    it('does nothing when session storage is unavailable', () => {
        assert.equal(runReload({ pathname: '/dashboard', storageThrows: true }).reloads, 0);
    });

    it('does nothing when the top window is cross-origin', () => {
        const top = {};

        Object.defineProperty(top, 'location', {
            get() {
                throw new Error('cross-origin');
            },
        });

        assert.equal(runReload({ pathname: '/game/arqon', top }).reloads, 0);
    });
});
