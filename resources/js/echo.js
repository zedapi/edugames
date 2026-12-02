import Echo from 'laravel-echo';

import Pusher from 'pusher-js';
window.Pusher = Pusher;

const normalizeLoopbackHost = (value) => {
    const host = String(value || '').trim().toLowerCase();

    if (host === '::1' || host === '[::1]') {
        return 'localhost';
    }

    return host;
};

// Reverb settings are rendered from config/broadcasting.php into meta tags
// (resources/views/partials/reverb-meta.blade.php), so changing the WebSocket
// endpoint no longer requires a frontend rebuild.
const meta = (name) => document.querySelector(`meta[name="${name}"]`)?.content ?? '';

const key = meta('reverb-key');
const configuredHost = meta('reverb-host').trim();
const configuredPort = Number(meta('reverb-port') || 0);
const configuredScheme = meta('reverb-scheme').trim().toLowerCase();
const configuredPath = meta('reverb-path').trim();
const localHosts = new Set(['localhost', '127.0.0.1', '::1', '[::1]']);

const currentLocation = typeof window !== 'undefined' ? window.location : null;
const currentHost = currentLocation?.hostname ? normalizeLoopbackHost(currentLocation.hostname) : '';
const currentPort = currentLocation?.port ? Number(currentLocation.port) : 0;
const currentScheme = currentLocation?.protocol === 'https:' ? 'https' : 'http';

const configuredHostNormalized = normalizeLoopbackHost(configuredHost);
const configuredIsLocal = localHosts.has(configuredHost.toLowerCase()) || localHosts.has(configuredHostNormalized);
const currentIsLocal = currentHost === '' || localHosts.has(currentHost);
const useCurrentOrigin = currentHost !== '' && !configuredHost;
const useCurrentHostAlias = currentHost !== '' && configuredHost !== ''
    && configuredIsLocal
    && currentIsLocal
    && configuredHostNormalized !== currentHost;

const host = useCurrentOrigin || useCurrentHostAlias ? currentHost : configuredHostNormalized;
const scheme = useCurrentOrigin ? currentScheme : (configuredScheme || currentScheme);
const port = useCurrentOrigin
    ? (currentPort || (scheme === 'https' ? 443 : 80))
    : (configuredPort || (scheme === 'https' ? 443 : 80));

if (key && host) {
    window.Echo = new Echo({
        broadcaster: 'reverb',
        key,
        wsHost: host,
        wsPort: port,
        wssPort: port,
        wsPath: configuredPath,
        forceTLS: scheme === 'https',
        enabledTransports: ['ws', 'wss'],
        authEndpoint: '/broadcasting/auth',
        auth: {
            headers: {
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                'X-Requested-With': 'XMLHttpRequest',
                'X-Locale': document.documentElement.lang || '',
            },
        },
    });
}
