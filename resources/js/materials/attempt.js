import { jsonHeaders } from './utils';

const STORAGE_KEY = 'materials.ai.attempt';

function store(entry) {
    try {
        window.sessionStorage.setItem(STORAGE_KEY, JSON.stringify(entry));
    } catch (error) {
        // A private window refuses session storage; only reload recovery is lost.
    }
}

function clearStored() {
    try {
        window.sessionStorage.removeItem(STORAGE_KEY);
    } catch (error) {
        // Nothing to clear when storage is unavailable.
    }
}

export function pendingAttempt(kind, owner) {
    try {
        const entry = JSON.parse(window.sessionStorage.getItem(STORAGE_KEY) || 'null');

        return entry && entry.kind === kind && entry.poll_url && String(entry.owner || '') === String(owner || '') ? entry : null;
    } catch (error) {
        return null;
    }
}

function sleep(ms) {
    return new Promise((resolve) => window.setTimeout(resolve, ms));
}

/**
 * The poll always runs: over its connection limit Reverb closes the socket and pusher-js
 * does not retry, so a subscription is only a way to shorten the wait, never the delivery.
 */
function listen(attemptId, wake) {
    if (!attemptId) {
        return () => {};
    }

    let cancelled = false;
    let leave = () => {};

    const subscribe = (echo) => {
        if (!echo || cancelled) {
            return;
        }

        try {
            const channel = echo.private(`materials.attempt.${attemptId}`);
            channel.listen('.materials.attempt.updated', () => wake());

            leave = () => {
                try {
                    echo.leave(`materials.attempt.${attemptId}`);
                } catch (error) {
                    // Leaving a channel that never joined is not an error worth surfacing.
                }
            };
        } catch (error) {
            leave = () => {};
        }
    };

    if (window.Echo) {
        subscribe(window.Echo);
    } else if (typeof window.ensureEcho === 'function') {
        window.ensureEcho().then(subscribe, () => {});
    }

    return () => {
        cancelled = true;
        leave();
    };
}

class AttemptGone extends Error {}

export class AttemptSuperseded extends Error {}

export class AttemptWaitEnded extends Error {}

export function attemptToastTone(error) {
    if (error instanceof AttemptSuperseded || error instanceof AttemptWaitEnded) {
        return 'primary';
    }

    return Number(error?.status) === 429 ? 'primary' : 'danger';
}

/**
 * Status-aware on purpose: only a 404 ends the wait. A 429, a 5xx or a dropped connection
 * is a hiccup to poll through, not a failure to report.
 */
async function poll(pollUrl) {
    const response = await fetch(pollUrl, {
        credentials: 'same-origin',
        headers: jsonHeaders(),
    });

    if (response.status === 404 || response.status === 403) {
        throw new AttemptGone();
    }

    if (!response.ok) {
        return null;
    }

    return response.json().catch(() => null);
}

export async function awaitAttempt(accepted, { kind, owner, timeoutMessage: pageMessage, onWaiting } = {}) {
    const pollUrl = accepted.poll_url;
    const interval = Math.max(1000, Number(accepted.poll_interval_ms) || 3000);
    const maxWaitMs = Math.max(interval, Number(accepted.max_wait_ms) || 420000);
    const startedAt = Number(accepted.started_at) || Date.now();
    const timeoutMessage = String(pageMessage || '') || accepted.timeout_message || '';

    store({
        kind,
        owner: String(owner || ''),
        poll_url: pollUrl,
        attempt_id: accepted.attempt_id,
        poll_interval_ms: interval,
        max_wait_ms: maxWaitMs,
        started_at: startedAt,
    });

    if (typeof onWaiting === 'function') {
        onWaiting(accepted.message || '');
    }

    let woken = null;
    const stopListening = listen(accepted.attempt_id, () => {
        if (woken) {
            woken();
        }
    });

    try {
        // Polled before the first sleep, so a resumed attempt that already finished
        // navigates at once instead of holding the waiting sentence for an interval.
        let first = true;

        while (first || Date.now() - startedAt < maxWaitMs) {
            if (!first) {
                await new Promise((resolve) => {
                    woken = resolve;
                    sleep(interval).then(resolve);
                });
                woken = null;
            }

            first = false;

            let payload;

            try {
                payload = await poll(pollUrl);
            } catch (error) {
                if (error instanceof AttemptGone) {
                    clearStored();
                    throw new AttemptWaitEnded(timeoutMessage);
                }

                payload = null;
            }

            if (payload === null) {
                continue;
            }

            if (payload.status === 'completed') {
                clearStored();

                return payload;
            }

            if (payload.status === 'failed' || payload.status === 'superseded') {
                clearStored();
                const message = payload.message || timeoutMessage;

                throw payload.status === 'superseded' ? new AttemptSuperseded(message) : new Error(message);
            }
        }
    } finally {
        stopListening();
    }

    clearStored();
    throw new AttemptWaitEnded(timeoutMessage);
}
