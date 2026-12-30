import { CHECK } from './constants.js';

const readResults = (results, ids) => {
    if (! Array.isArray(results) || results.length !== ids.length) return null;

    const verdicts = new Map();

    for (const result of results) {
        if (typeof result?.correct !== 'boolean' || ! Number.isSafeInteger(result.element_id) || result.element_id < 1) return null;
        verdicts.set(result.element_id, result.correct);
    }

    return ids.every((id) => verdicts.has(Number(id))) && verdicts.size === ids.length ? verdicts : null;
};

export function readAnswer({ status, body }, job) {
    if (status === 429) return { kind: 'rest' };
    if (status >= 400 && status < 500 && status !== 408) return { kind: 'stop', reason: body?.code === 'set_changed' ? 'changed' : 'stale' };
    if (status !== 200) return { kind: 'again' };

    const data = body?.data;

    if (job.ids) {
        const verdicts = readResults(data?.results, job.ids);

        return verdicts ? { kind: 'verdict', verdict: verdicts } : { kind: 'again' };
    }

    return typeof data?.correct === 'boolean' ? { kind: 'verdict', verdict: data.correct } : { kind: 'again' };
}

export function restFor(header, wall) {
    const text = String(header ?? '').trim();

    if (/^\d+$/.test(text)) return Number(text) * 1000;

    const date = text === '' ? NaN : Date.parse(text);

    return Number.isNaN(date) ? null : Math.max(0, date - wall);
}

export function createCheckQueue({
    send,
    onVerdict,
    onStop,
    onChange = () => {},
    now = () => performance.now(),
    wall = () => Date.now(),
    later = (run, ms) => setTimeout(run, ms),
    forget = (timer) => clearTimeout(timer),
    random = Math.random,
}) {
    let jobs = [];
    let active = 0;
    let lastTeam = 1;
    let restUntil = 0;
    let refusals = 0;
    let halted = false;
    let wake = null;

    const next = (at) => {
        const ready = jobs.filter((job) => ! job.sending && job.readyAt <= at);

        return ready.find((job) => job.team !== lastTeam) ?? ready[0];
    };

    const pump = () => {
        const at = now();

        forget(wake);
        wake = null;

        while (! halted && at >= restUntil && active < CHECK.parallel) {
            const job = next(at);

            if (! job) break;

            void run(job);
        }

        const waits = jobs.filter((job) => ! job.sending && job.readyAt < Infinity).map((job) => Math.max(job.readyAt, restUntil));

        if (! halted && active < CHECK.parallel && waits.length) wake = later(pump, Math.max(1, Math.min(...waits) - at));

        onChange(state());
    };

    const state = () => ({
        open: jobs.length,
        failed: jobs.some((job) => job.tries > 0),
        resting: ! halted && jobs.length > 0 && now() < restUntil,
        halted: halted || jobs.some((job) => job.readyAt === Infinity),
        refused: refusals > 0 || now() < restUntil,
        waiting: new Set(jobs.filter((job) => job.tries > 0 || restUntil > now()).map((job) => `${job.team}:${job.seq}`)),
    });

    const settle = (job, answer) => {
        const read = answer === null ? { kind: 'again' } : readAnswer(answer, job);

        if (read.kind === 'verdict') {
            refusals = 0;
            jobs = jobs.filter((item) => item !== job);
            onVerdict(job, read.verdict);
        } else if (read.kind === 'stop') {
            clear();
            onStop(read.reason);
        } else if (read.kind === 'rest') {
            const at = now();
            const asked = restFor(answer.retryAfter, wall());

            if (at >= restUntil || refusals === 0) refusals += 1;

            restUntil = Math.max(restUntil, at + (asked === null
                ? CHECK.rests[Math.min(refusals, CHECK.rests.length) - 1] + random() * CHECK.jitterMs
                : Math.max(CHECK.rests[0] / 2, asked)));
            halted = refusals >= CHECK.refusals;
        } else {
            job.readyAt = job.tries < CHECK.repeats.length ? now() + CHECK.repeats[job.tries] : Infinity;
            job.tries += 1;
        }
    };

    async function run(job) {
        const control = new AbortController();
        let timer = null;

        job.sending = control;
        lastTeam = job.team;
        active += 1;

        const answer = await Promise.race([
            Promise.resolve().then(() => send(job, control.signal)).catch(() => null),
            new Promise((resolve) => {
                timer = later(() => {
                    resolve(null);
                    control.abort();
                }, CHECK.timeoutMs);
            }),
        ]);

        forget(timer);

        if (job.sending !== control || ! jobs.includes(job)) return;

        active -= 1;
        job.sending = null;
        settle(job, answer);
        pump();
    }

    function clear() {
        jobs.forEach((job) => job.sending?.abort());
        jobs = [];
        active = 0;
        refusals = now() < restUntil ? 1 : 0;
        halted = false;
        forget(wake);
        wake = null;
    }

    return {
        get state() {
            return state();
        },

        add(job) {
            jobs.push({ ...job, readyAt: 0, tries: 0, sending: null });
            pump();
        },

        retry() {
            halted = false;
            refusals = 0;
            jobs.forEach((job) => {
                if (job.sending) return;

                job.readyAt = 0;
                job.tries = 0;
            });
            pump();
        },

        clear() {
            clear();
            onChange(state());
        },
    };
}
