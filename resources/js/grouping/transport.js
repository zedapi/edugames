import { isCsrfMismatch, refreshCsrfToken } from '../lib/csrf-session.js';

let refreshing = null;

const freshToken = () => {
    refreshing ??= refreshCsrfToken().finally(() => {
        refreshing = null;
    });

    return refreshing;
};

const post = async (url, body, signal, token) => {
    const response = await fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        signal,
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-CSRF-TOKEN': token || document.querySelector('meta[name="csrf-token"]')?.content || '',
            'X-Requested-With': 'XMLHttpRequest',
            'X-Locale': document.documentElement.lang,
        },
        body: JSON.stringify(body),
    });

    return { status: response.status, retryAfter: response.headers.get('Retry-After'), body: await response.json().catch(() => null) };
};

export const createSender = (url, common) => async ({ body }, signal) => {
    const answer = await post(url, { ...body, ...common }, signal);

    if (! isCsrfMismatch(answer, answer.body ?? {})) return answer;

    const token = await freshToken();

    return token ? post(url, { ...body, ...common }, signal, token) : answer;
};
