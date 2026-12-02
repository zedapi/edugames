/* EduGames.uz service worker — minimal, safe navigation cache for offline + installability. */
const CACHE = 'edugames-shell-v2';
const PUBLIC_SHELL_PATH = /^\/(?:en|uz|ru|de|es)\/?$/;
const DEFAULT_NOTIFICATION_TITLE = 'EduGames.uz';
const DEFAULT_NOTIFICATION_ICON = '/images/pwa/icon-192.png';
const DEFAULT_NOTIFICATION_BADGE = '/images/pwa/badge-96.png';

const isPublicShellRequest = (request) => {
    const url = new URL(request.url);

    return url.origin === self.location.origin
        && request.method === 'GET'
        && request.mode === 'navigate'
        && PUBLIC_SHELL_PATH.test(url.pathname);
};

const mayStore = (response) => {
    if (!response || !response.ok || response.type !== 'basic') {
        return false;
    }

    const cacheControl = String(response.headers.get('Cache-Control') || '').toLowerCase();

    return !cacheControl.includes('no-store') && !cacheControl.includes('private');
};

const sameOriginNotificationUrl = (value) => {
    try {
        const url = new URL(String(value || '/'), self.location.origin);

        if (url.origin !== self.location.origin) {
            return `${self.location.origin}/`;
        }

        return url.toString();
    } catch (_) {
        return `${self.location.origin}/`;
    }
};

const notificationPayload = (event) => {
    if (!event.data) {
        return {};
    }

    try {
        return event.data.json() || {};
    } catch (_) {
        const body = event.data.text();

        return body ? { body } : {};
    }
};

self.addEventListener('install', () => {
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches
            .keys()
            .then((keys) => Promise.all(keys.filter((key) => key !== CACHE).map((key) => caches.delete(key))))
            .then(() => self.clients.claim()),
    );
});

self.addEventListener('fetch', (event) => {
    const request = event.request;

    // Authenticated and sensitive navigations are always network-only.
    if (!isPublicShellRequest(request)) {
        return;
    }

    event.respondWith(
        fetch(request)
            .then((response) => {
                if (mayStore(response)) {
                    const copy = response.clone();
                    caches.open(CACHE).then((cache) => cache.put(request, copy)).catch(() => {});
                }

                return response;
            })
            .catch(() => caches.match(request)),
    );
});

self.addEventListener('push', (event) => {
    const payload = notificationPayload(event);
    const title = typeof payload.title === 'string' && payload.title.trim() !== ''
        ? payload.title.trim()
        : DEFAULT_NOTIFICATION_TITLE;
    const body = typeof payload.body === 'string' ? payload.body.trim() : '';
    const url = sameOriginNotificationUrl(payload?.data?.url || payload?.url || '/');

    event.waitUntil(
        self.registration.showNotification(title, {
            body,
            icon: typeof payload.icon === 'string' && payload.icon.trim() !== ''
                ? payload.icon.trim()
                : DEFAULT_NOTIFICATION_ICON,
            badge: typeof payload.badge === 'string' && payload.badge.trim() !== ''
                ? payload.badge.trim()
                : DEFAULT_NOTIFICATION_BADGE,
            tag: typeof payload.tag === 'string' && payload.tag.trim() !== ''
                ? payload.tag.trim()
                : undefined,
            data: {
                ...((payload && typeof payload.data === 'object' && payload.data) ? payload.data : {}),
                url,
            },
            renotify: Boolean(payload.renotify),
            requireInteraction: Boolean(payload.requireInteraction),
        }),
    );
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();

    const url = sameOriginNotificationUrl(event.notification?.data?.url || '/');

    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((clients) => {
            const exactClient = clients.find((client) => client.url === url);

            if (exactClient) {
                return exactClient.focus();
            }

            const sameOriginClient = clients.find((client) => {
                try {
                    return new URL(client.url).origin === self.location.origin;
                } catch (_) {
                    return false;
                }
            });

            if (sameOriginClient) {
                return sameOriginClient
                    .focus()
                    .then(() => (typeof sameOriginClient.navigate === 'function' ? sameOriginClient.navigate(url) : null));
            }

            return self.clients.openWindow(url);
        }),
    );
});
