import { applyGateResponse } from './guest-gate.js';

function readPlayRecord() {
    const holder = document.querySelector('script[data-game-play-record]');

    if (!holder) {
        return null;
    }

    try {
        return JSON.parse(holder.textContent || 'null');
    } catch {
        return null;
    }
}

function withRetryFlag(url) {
    return `${url}${url.includes('?') ? '&' : '?'}retry=1`;
}

function postPlay(url, game, token, csrf) {
    return fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        keepalive: true,
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': csrf,
        },
        body: JSON.stringify({ game, play_token: token }),
    });
}

async function isRefusedPlayCount(response) {
    if (response.status === 419) return true;
    if (response.status !== 403) return false;

    const payload = await response.clone().json().catch(() => null);

    return payload?.code === 'invalid_play_token';
}

async function mintPlayToken(tokenUrl) {
    const response = await fetch(tokenUrl, {
        method: 'GET',
        credentials: 'same-origin',
        cache: 'no-store',
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
        },
    });

    if (!response.ok) return null;

    const payload = await response.json().catch(() => null);
    const token = String(payload?.data?.play_token || '');
    const csrf = String(payload?.data?.csrf_token || '');

    if (!token || !csrf) return null;

    globalThis.document?.querySelector('meta[name="csrf-token"]')?.setAttribute('content', csrf);

    return { token, csrf };
}

function wait(ms) {
    return new Promise((resolve) => setTimeout(resolve, ms));
}

async function sendPlay(url, game, token, csrf) {
    try {
        return await postPlay(url, game, token, csrf);
    } catch {
        return null;
    }
}

async function announce(response) {
    if (!response) {
        return;
    }

    // A successful body carries the soft arm's `show_modal`, so the success path is parsed
    // too: reading only the refusal would leave the soft modal invisible on this rail.
    const payload = await response.clone().json().catch(() => null);

    applyGateResponse(response.status, payload);
}

export async function recordPlay(playRecord, { delay = wait } = {}) {
    if (!playRecord?.url || !playRecord?.game || !playRecord?.token) {
        return false;
    }

    const csrf = playRecord.csrf || globalThis.document?.querySelector('meta[name="csrf-token"]')?.content || '';
    const response = await sendPlay(playRecord.url, playRecord.game, playRecord.token, csrf);

    await announce(response);

    if (response?.ok) {
        return true;
    }

    if (!response || response.status === 429 || response.status >= 500) {
        await delay(3000);

        const resent = await sendPlay(withRetryFlag(playRecord.url), playRecord.game, playRecord.token, csrf);

        await announce(resent);

        return Boolean(resent?.ok);
    }

    if (!playRecord.token_url || !(await isRefusedPlayCount(response))) {
        return false;
    }

    const fresh = await mintPlayToken(playRecord.token_url);

    if (!fresh) return false;

    const retried = await sendPlay(withRetryFlag(playRecord.url), playRecord.game, fresh.token, fresh.csrf);

    await announce(retried);

    return Boolean(retried?.ok);
}

let recorded = Promise.resolve();

if (typeof document !== 'undefined') {
    const playRecord = readPlayRecord();

    if (playRecord) {
        recorded = recordPlay(playRecord).catch(() => {});
    }
}

export const playRecorded = recorded;
