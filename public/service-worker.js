const LEGACY_SCRIPT_PATH = '/service-worker.js';
const LEGACY_CACHE_PREFIX = 'edugames-static-';
const CURRENT_SITE_PATH = /^\/(?:en|uz|ru|de|es|email|admin|admin-media|auth|impersonation|api|filament|livewire(?:-[0-9a-f]+)?|broadcasting|session-token|sitemap\.xml|up|internal|avatar|storage)(?:\/|$)/;

const pathOf = (value) => {
    try {
        return new URL(String(value)).pathname;
    } catch (_) {
        return '';
    }
};

const replacesCurrentWorker = () => [self.registration.active, self.registration.waiting]
    .some((worker) => worker && pathOf(worker.scriptURL) !== LEGACY_SCRIPT_PATH);

self.addEventListener('install', (event) => {
    if (replacesCurrentWorker()) {
        event.waitUntil(Promise.reject(new Error('legacy worker retired')));

        return;
    }

    event.waitUntil(self.skipWaiting());
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches
            .keys()
            .then((keys) => Promise.all(keys
                .filter((key) => key.startsWith(LEGACY_CACHE_PREFIX))
                .map((key) => caches.delete(key))))
            .then(() => self.registration.unregister())
            .then(() => self.clients.matchAll({ type: 'window' }))
            .then((clients) => Promise.all(clients
                .filter((client) => !CURRENT_SITE_PATH.test(pathOf(client.url)))
                .map((client) => client.navigate(client.url).catch(() => null))))
            .catch(() => null),
    );
});
