// Holds the play token the page was rendered with and mints a fresh one when the
// server has aged it out or no longer recognises it. A page left open past the server's freshness window
// otherwise held a token every endpoint refused, and only a manual reload recovered.
export function createPlayTokenStore({ endpoint, csrfToken, initial = '' } = {}) {
    const url = String(endpoint || '');
    let token = String(initial || '');
    let csrf = String(csrfToken || '');
    let refreshing = null;

    function request(method) {
        const write = method === 'POST';

        return fetch(url, {
            method,
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                ...(write ? { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf } : {}),
            },
            ...(write ? { body: '{}' } : {}),
        });
    }

    async function mint() {
        let response = await request('GET');

        if (response.status === 405) {
            response = await request('POST');
        }

        const data = await response.json().catch(() => null);

        if (!response.ok || !data?.play_token) {
            return false;
        }

        token = String(data.play_token);

        const nextCsrf = String(data.csrf_token || '').trim();

        if (nextCsrf !== '') {
            csrf = nextCsrf;
            globalThis.document?.querySelector('meta[name="csrf-token"]')?.setAttribute('content', nextCsrf);
        }

        return true;
    }

    return {
        get value() {
            return token;
        },

        get csrf() {
            return csrf;
        },

        set(next) {
            if (next) token = String(next);
        },

        // Concurrent callers share one request, so a round start and an analytics
        // ping that expire together do not mint two tokens and invalidate each other.
        refresh() {
            if (!url) return Promise.resolve(false);

            if (!refreshing) {
                refreshing = mint()
                    .catch(() => false)
                    .finally(() => {
                        refreshing = null;
                    });
            }

            return refreshing;
        },
    };
}

const REFUSED_PLAY_TOKEN_ERRORS = ['Play token expired', 'Invalid play token'];

export function isRefusedPlayToken(status, data) {
    return status === 403 && REFUSED_PLAY_TOKEN_ERRORS.includes(String(data?.error || ''));
}

const REFUSED_USERNAME_ERRORS = ['Username is required', 'Username contains forbidden words'];

export function isRefusedUsername(status, data) {
    return status === 422 && REFUSED_USERNAME_ERRORS.includes(String(data?.error || ''));
}

export function usernameRefusal(status, data) {
    if (!isRefusedUsername(status, data)) return '';

    return String(data?.error || '') === 'Username is required' ? 'invalid' : 'forbidden';
}
