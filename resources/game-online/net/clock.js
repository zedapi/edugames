const SAMPLES_ON_CONNECT = 3;
const SAMPLE_EVERY_MS = 60000;

function defaultSchedule(callback, ms) {
    const id = setTimeout(callback, ms);
    return () => clearTimeout(id);
}

export function createServerClock({ request, now = () => Date.now(), schedule = defaultSchedule }) {
    let offset = 0;
    let bestRoundTrip = Infinity;
    let run = 0;
    let cancel = null;

    async function sample() {
        const sentAt = now();
        const answer = await request("room:sync", {});
        const receivedAt = now();
        const serverNow = Number(answer?.serverNow ?? answer?.state?.serverNow);
        const roundTrip = receivedAt - sentAt;
        if (!Number.isFinite(serverNow) || serverNow <= 0 || roundTrip > bestRoundTrip) {
            return;
        }
        bestRoundTrip = roundTrip;
        offset = serverNow + roundTrip / 2 - receivedAt;
    }

    function stop() {
        run += 1;
        cancel?.();
        cancel = null;
    }

    async function start() {
        stop();
        bestRoundTrip = Infinity;
        const own = run;
        for (let index = 0; index < SAMPLES_ON_CONNECT && own === run; index += 1) {
            await sample();
        }
        const next = () => {
            if (own !== run) {
                return;
            }
            cancel = schedule(async () => {
                if (own !== run) {
                    return;
                }
                await sample();
                next();
            }, SAMPLE_EVERY_MS);
        };
        next();
    }

    const serverTime = () => now() + offset;

    return {
        now: serverTime,
        remaining: (at) => (at ? Math.max(0, at - serverTime()) : 0),
        toDevice: (at) => (at ? Math.round(at - offset) : null),
        start,
        stop,
    };
}
