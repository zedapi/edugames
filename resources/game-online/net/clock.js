const SAMPLES_ON_CONNECT = 3;
const SAMPLE_EVERY_MS = 60000;
const JUMP_MARGIN_MS = 250;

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
        if (!Number.isFinite(serverNow) || serverNow <= 0 || roundTrip < 0) {
            return false;
        }
        const measured = serverNow + roundTrip / 2 - receivedAt;
        const jumped = Math.abs(measured - offset) > (roundTrip + bestRoundTrip) / 2 + JUMP_MARGIN_MS;
        if (jumped || roundTrip <= bestRoundTrip) {
            bestRoundTrip = roundTrip;
            offset = measured;
        }
        return true;
    }

    function stop() {
        run += 1;
        cancel?.();
        cancel = null;
    }

    async function start(onMeasured = () => {}) {
        stop();
        bestRoundTrip = Infinity;
        const own = run;
        let told = false;
        for (let index = 0; index < SAMPLES_ON_CONNECT && own === run; index += 1) {
            if ((await sample()) && !told && own === run) {
                told = true;
                onMeasured();
            }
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
