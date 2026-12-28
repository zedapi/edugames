import { isCsrfMismatch, sendWithCsrfRetry } from '../lib/csrf-session.js';

const TIMEOUT_MS = 15000;

const post = async (url, body, keepalive) => {
    const controller = new AbortController();
    const timer = window.setTimeout(() => controller.abort(), TIMEOUT_MS);

    try {
        const response = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            keepalive,
            signal: controller.signal,
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify(body),
        });
        const payload = await response.json().catch(() => ({}));

        return { status: response.status, ok: response.ok, payload, csrfMismatch: isCsrfMismatch(response, payload) };
    } finally {
        window.clearTimeout(timer);
    }
};

export const sendInSession = (url, body, { keepalive = false } = {}) => sendWithCsrfRetry(() => post(url, body, keepalive));
