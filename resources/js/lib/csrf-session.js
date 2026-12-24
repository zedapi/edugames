const SESSION_TOKEN_URL = '/session-token';
const REFRESH_REFUSAL_LIMIT = 2;
const IDLE_REFRESH_THRESHOLD_MS = 45 * 60 * 1000;
const REFRESH_TIMEOUT_MS = 15000;

let refusals = 0;
let unavailable = false;
let idleRefreshInFlight = false;
let idleRefreshWatched = false;
let lastServerContactAt = Date.now();
let lastIdleRefreshAt = 0;

export const noteServerContact = () => {
    lastServerContactAt = Date.now();
};

export const isCsrfMismatch = (response, payload = {}) => {
    if (Number(response?.status) === 419) {
        return true;
    }

    return String(payload?.message || '').trim().toLowerCase().includes('csrf token mismatch');
};

// A token the server just issued and refused again means the session cookie is not
// being stored, and a guest page is refused by design, so both stop asking rather than
// paying a refresh and a repost per attempt for a recovery that cannot land.
export const csrfRefreshExhausted = () => unavailable || refusals >= REFRESH_REFUSAL_LIMIT;

export const refreshCsrfToken = async () => {
    if (csrfRefreshExhausted()) {
        return '';
    }

    const controller = new AbortController();
    const timeoutId = window.setTimeout(() => controller.abort(), REFRESH_TIMEOUT_MS);

    try {
        const response = await fetch(SESSION_TOKEN_URL, {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
            signal: controller.signal,
        });

        noteServerContact();

        if (response.status === 401 || response.status === 403) {
            unavailable = true;

            return '';
        }

        if (!response.ok) {
            return '';
        }

        const payload = await response.json().catch(() => ({}));
        const token = String(payload?.token || '').trim();

        if (token === '') {
            return '';
        }

        document.querySelector('meta[name="csrf-token"]')?.setAttribute('content', token);
        document.querySelectorAll('input[name="_token"]').forEach((input) => {
            input.value = token;
        });

        return token;
    } catch (_) {
        return '';
    } finally {
        window.clearTimeout(timeoutId);
    }
};

// `send` receives '' for the first attempt and the replacement token for the repost,
// and answers { csrfMismatch, ... }. One counter for the whole page: any accepted
// answer clears it, so a single lapse never costs a later recovery.
export const sendWithCsrfRetry = async (send) => {
    const first = await send('');

    if (!first.csrfMismatch) {
        refusals = 0;

        return first;
    }

    if (csrfRefreshExhausted()) {
        return first;
    }

    const token = await refreshCsrfToken();

    if (token === '') {
        return first;
    }

    const retried = await send(token);

    refusals = retried.csrfMismatch ? refusals + 1 : 0;

    return retried;
};

// SESSION_LIFETIME is 120 minutes and only idleness moves that clock, so a tab woken
// well inside it still holds a live token and must not spend a request to learn that.
// A refused or dropped attempt closes the gate too, so a flapping connection cannot
// turn every wake event into another request.
const refreshCsrfTokenAfterIdle = async () => {
    const quietSince = Math.max(lastServerContactAt, lastIdleRefreshAt);

    if (idleRefreshInFlight || unavailable || (Date.now() - quietSince) < IDLE_REFRESH_THRESHOLD_MS) {
        return;
    }

    idleRefreshInFlight = true;

    try {
        await refreshCsrfToken();
    } finally {
        lastIdleRefreshAt = Date.now();
        idleRefreshInFlight = false;
    }
};

export const watchCsrfTokenIdleRefresh = () => {
    if (idleRefreshWatched) {
        return;
    }

    idleRefreshWatched = true;

    window.addEventListener('pageshow', () => {
        void refreshCsrfTokenAfterIdle();
    });

    window.addEventListener('online', () => {
        void refreshCsrfTokenAfterIdle();
    });

    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') {
            void refreshCsrfTokenAfterIdle();
        }
    });
};
