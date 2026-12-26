import { isRefusedPlayToken } from './play-token.js';

const RETRY_DELAY_MS = 3000;

function wait(ms) {
    return new Promise((resolve) => setTimeout(resolve, ms));
}

function parseJson(raw) {
    try {
        return JSON.parse(raw);
    } catch (e) {
        return null;
    }
}

function encodeBody(fields, form) {
    if (!form) {
        return JSON.stringify(fields);
    }

    const data = new FormData();

    Object.entries(fields).forEach(([key, value]) => data.append(key, value));

    return data;
}

async function prepareRetry(response, data, playTokens, delay) {
    if (!response || response.status === 429 || response.status >= 500) {
        await delay(RETRY_DELAY_MS);

        return true;
    }

    if (response.status === 419 || isRefusedPlayToken(response.status, data)) {
        return playTokens.refresh();
    }

    return false;
}

export function withTimeout(timeoutMs) {
    const controller = typeof AbortController === 'function' ? new AbortController() : null;
    const timer = controller ? setTimeout(() => controller.abort(), timeoutMs) : null;

    return { signal: controller?.signal, clear: () => clearTimeout(timer) };
}

export async function sendFreeGameRequest({ url, playTokens, fields, form = false, delay = wait, timeoutMs = 15000 }) {
    let response = null;
    let data = null;

    for (let attempt = 0; attempt < 2; attempt += 1) {
        const deadline = withTimeout(timeoutMs);

        try {
            response = await fetch(attempt === 0 ? url : `${url}${url.includes('?') ? '&' : '?'}retry=1`, {
                method: 'POST',
                signal: deadline.signal,
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': playTokens.csrf,
                    ...(form ? {} : { 'Content-Type': 'application/json' }),
                },
                body: encodeBody({ ...fields(), play_token: playTokens.value }, form),
            });
            data = parseJson(await response.text());
        } catch (e) {
            response = null;
            data = null;
        } finally {
            deadline.clear();
        }

        if (response?.ok || attempt > 0 || !(await prepareRetry(response, data, playTokens, delay))) {
            break;
        }
    }

    if (response?.ok && data?.play_token) {
        playTokens.set(data.play_token);
    }

    return { response, data };
}
