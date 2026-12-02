// Reports round progress to the server so a submitted score can never exceed what
// the server already watched being earned. Failures are silent by design: a lost
// progress ping must never interrupt play, it only lowers the accepted ceiling.
//
// A value reported while an earlier ping is still in flight is queued rather than
// dropped. Dropping it silently lost the round whenever the skipped value was the
// last one: the submit then claimed a score no ping had ever carried, and the
// server refused an honest result.
export function createRoundProgressReporter({ endpoint, csrfToken, timeoutMs = 10000 } = {}) {
    const url = String(endpoint || '');
    let lastSent = -1;
    let pending = -1;
    let draining = null;
    // Bumped by reset(). A ping issued for the previous round can still be in flight
    // when the next one starts; without this its late `lastSent` write landed on the
    // new round and suppressed every value it ever reported, so the submit claimed a
    // score no ping had carried and an honest result was refused.
    let round = 0;
    let refusedRound = -1;

    async function send(token, value, generation) {
        const controller = typeof AbortController === 'function' ? new AbortController() : null;
        const timer = controller ? setTimeout(() => controller.abort(), timeoutMs) : null;

        try {
            const response = await fetch(url, {
                method: 'POST',
                signal: controller?.signal,
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': String((typeof csrfToken === 'function' ? csrfToken() : csrfToken) || ''),
                },
                body: JSON.stringify({ round_token: token, score: value }),
            });

            // A refused round never becomes valid again, so pinging it on every answer only floods the server.
            if ((response.status === 403 || response.status === 409) && generation === round) {
                refusedRound = generation;
            }

            return response.ok;
        } catch (e) {
            return false;
        } finally {
            clearTimeout(timer);
        }
    }

    // Always sends the newest queued value, so a burst of correct answers costs
    // one request rather than one per answer.
    async function drain(token, generation) {
        while (generation === round && pending > lastSent) {
            const next = pending;
            const sent = await send(token, next, generation);

            if (generation !== round || !sent) {
                return;
            }

            lastSent = next;
        }
    }

    function schedule(token) {
        if (!draining) {
            const generation = round;

            draining = drain(token, generation).finally(() => {
                if (generation === round) {
                    draining = null;
                }
            });
        }

        return draining;
    }

    return {
        reset() {
            round += 1;
            lastSent = -1;
            pending = -1;
            draining = null;
        },

        report(roundToken, score) {
            const token = String(roundToken || '');
            const value = Number(score);

            if (!url || !token || refusedRound === round || !Number.isFinite(value) || value < 0) {
                return Promise.resolve();
            }

            const next = Math.floor(value);
            if (next > pending) {
                pending = next;
            }

            return schedule(token);
        },

        // Awaited before a submit: the server only accepts a score it has already
        // seen, so the final ping has to land before the result is claimed.
        async flush(roundToken) {
            const token = String(roundToken || '');

            if (!url || !token) {
                return;
            }

            for (let attempt = 0; attempt < 2 && refusedRound !== round && pending > lastSent; attempt += 1) {
                await (draining || schedule(token));
            }
        },
    };
}
