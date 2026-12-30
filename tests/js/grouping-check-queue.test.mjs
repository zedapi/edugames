import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { CHECK } from '../../resources/js/grouping/constants.js';
import { createCheckQueue, readAnswer, restFor } from '../../resources/js/grouping/check-queue.js';

const flush = async () => {
    for (let turn = 0; turn < 8; turn += 1) await Promise.resolve();
};

const bench = () => {
    let time = 0;
    let timers = [];
    const sent = [];
    const verdicts = [];
    const stops = [];
    const states = [];
    const queue = createCheckQueue({
        send: (job, signal) => new Promise((resolve, reject) => {
            sent.push({ job, signal, at: time, resolve, reject, answer: (status, body, retryAfter = null) => resolve({ status, body, retryAfter }) });
        }),
        onVerdict: (job, verdict) => verdicts.push([job.team, job.seq, verdict]),
        onStop: (reason) => stops.push(reason),
        onChange: (state) => states.push(state),
        now: () => time,
        wall: () => 1000000 + time,
        later: (run, ms) => {
            const timer = { run, at: time + ms, limit: ms === CHECK.timeoutMs };

            timers.push(timer);

            return timer;
        },
        forget: (timer) => {
            timers = timers.filter((item) => item !== timer);
        },
        random: () => 0.5,
    });

    return {
        queue, sent, verdicts, stops, states,
        waking: () => timers.filter(({ at, limit }) => ! limit && Number.isFinite(at)).length,
        async pass(ms) {
            const until = time + ms;

            for (;;) {
                const due = timers.filter(({ at }) => at <= until).sort((one, two) => one.at - two.at)[0];

                if (! due) break;
                timers = timers.filter((item) => item !== due);
                time = Math.max(time, due.at);
                due.run();
                await flush();
            }

            time = until;
            await flush();
        },
        add: async (seq, team = 0, more = {}) => {
            queue.add({ round: 1, team, seq, body: { element_id: seq }, ...more });
            await flush();
        },
    };
};

const right = (value = true) => ({ data: { correct: value } });

describe('the queue of checks', () => {
    it('has three requests on the way at most', async () => {
        const { queue, sent, add, verdicts } = bench();

        for (let seq = 1; seq <= 7; seq += 1) await add(seq);
        assert.equal(sent.length, CHECK.parallel);
        sent[1].answer(200, right());
        await flush();
        assert.equal(sent.length, 4);
        assert.deepEqual(verdicts, [[0, 2, true]]);
        assert.equal(queue.state.open, 6);
    });

    it('serves the teams in turn', async () => {
        const { sent, add } = bench();

        for (let seq = 1; seq <= 6; seq += 1) await add(seq, 0);
        await add(1, 1);
        await add(2, 1);

        for (let at = 0; at < 5; at += 1) {
            sent[at].answer(200, right());
            await flush();
        }

        assert.deepEqual(sent.slice(3).map(({ job }) => job.team), [1, 0, 1, 0, 0]);
    });

    it('gives a request fifteen seconds, then sends it again with its number', async () => {
        const { sent, add, pass, verdicts } = bench();

        await add(1);
        await pass(CHECK.timeoutMs - 1);
        assert.equal(sent[0].signal.aborted, false);
        await pass(1);
        assert.equal(sent[0].signal.aborted, true);
        await pass(1000);
        assert.equal(sent.length, 2);
        assert.equal(sent[1].job.seq, 1);
        sent[0].answer(200, right(false));
        await flush();
        assert.deepEqual(verdicts, []);
        sent[1].answer(200, right());
        await flush();
        assert.deepEqual(verdicts, [[0, 1, true]]);
    });

    it('repeats after 1, 2, 4 and 8 seconds and then waits for a press', async () => {
        const { queue, sent, add, pass } = bench();

        await add(1);

        for (const wait of CHECK.repeats) {
            sent.at(-1).reject(new TypeError('offline'));
            await flush();
            assert.equal(queue.state.failed, true);
            assert.equal(queue.state.halted, false);

            const before = sent.length;

            await pass(wait - 1);
            assert.equal(sent.length, before);
            await pass(1);
            assert.equal(sent.length, before + 1);
        }

        sent.at(-1).answer(500, null);
        await flush();
        assert.equal(queue.state.halted, true);
        await pass(60000);
        assert.equal(sent.length, 5);
        await add(2);
        assert.equal(sent.length, 6, 'other cards go on');
        queue.retry();
        await flush();
        assert.equal(sent.length, 7);
    });

    it('rests as a whole for Retry-After, never shorter', async () => {
        for (const [header, wait] of [['7', 7000], [new Date(1005000).toUTCString(), 5000], [null, 2300]]) {
            const { queue, sent, add, pass } = bench();

            await add(1);
            sent[0].answer(429, null, header);
            await flush();
            await add(2);
            assert.equal(queue.state.resting, true);
            await pass(wait - 1);
            assert.equal(sent.length, 1, String(header));
            await pass(1);
            assert.equal(sent.length, 3, String(header));
        }
    });

    it('retries both refusals when a parallel success arrives between them', async () => {
        for (const [header, wait] of [[null, 2300], ['7', 6990]]) {
            const { queue, sent, add, pass, verdicts } = bench();

            for (const seq of [1, 2, 3]) await add(seq);
            sent[0].answer(429, null, header);
            await flush();
            await pass(5);
            sent[1].answer(200, right());
            await flush();
            await pass(5);
            sent[2].answer(429, null);
            await flush();

            assert.equal(queue.state.resting, true);
            await pass(wait - 1);
            assert.equal(sent.length, 3);
            await pass(1);
            assert.deepEqual(sent.slice(3).map(({ job }) => job.seq), [1, 3]);
            sent.slice(3).forEach((request) => request.answer(200, right()));
            await flush();
            assert.equal(queue.state.open, 0);
            assert.equal(verdicts.length, 3);
            queue.clear();
            await add(4);
            assert.equal(sent.length, 6);
        }
    });

    it('goes on when a request sent before three refusals is refused after "Try again"', async () => {
        const { queue, sent, add, pass, verdicts } = bench();

        await add(1);
        await add(2);

        for (const wait of [2300, 4300, 0]) {
            sent.findLast(({ job }) => job.seq === 1).answer(429, null);
            await flush();
            await pass(wait);
        }

        assert.equal(queue.state.halted, true);
        queue.retry();
        await flush();
        assert.equal(queue.state.halted, false);
        assert.equal(sent.length, 4);
        sent[1].answer(429, null);
        await flush();
        assert.equal(queue.state.resting, true);
        await pass(8299);
        assert.equal(sent.length, 4);
        await pass(1);
        assert.deepEqual(sent.slice(4).map(({ job }) => job.seq).sort(), [1, 2]);
        sent.slice(4).forEach((request) => request.answer(200, right()));
        await flush();
        assert.equal(queue.state.open, 0);
        assert.equal(verdicts.length, 2);
    });

    it('keeps saying "busy" after a success in the rest', async () => {
        const { queue, sent, add, pass } = bench();

        for (const seq of [1, 2]) await add(seq);
        sent[0].answer(429, null);
        await flush();
        sent[1].answer(200, right());
        await flush();
        assert.deepEqual([queue.state.resting, queue.state.refused], [true, true]);
        await pass(2300);
        assert.deepEqual([queue.state.resting, queue.state.refused], [false, false]);
    });

    it('is not shortened by a later refusal that asks for less', async () => {
        const { queue, sent, add, pass } = bench();

        await add(1);
        await add(2);
        sent[0].answer(429, null, '20');
        await flush();
        await pass(1000);
        sent[1].answer(429, null, '2');
        await flush();
        await pass(18999);
        assert.equal(sent.length, 2);
        assert.equal(queue.state.resting, true);
        await pass(1);
        assert.equal(sent.length, 4);
    });

    it('is kept when the round is left, and the next refusal still counts from the first', async () => {
        const { queue, sent, add, pass } = bench();

        await add(1);
        sent[0].answer(429, null, '30');
        await flush();
        await pass(3000);
        queue.clear();
        assert.equal(queue.state.resting, false);
        await add(1);
        assert.deepEqual([queue.state.resting, queue.state.refused, queue.state.halted], [true, true, false]);
        await pass(26999);
        assert.equal(sent.length, 1);
        await pass(1);
        assert.equal(sent.length, 2);
        sent[1].answer(200, right());
        await flush();
        queue.clear();
        await add(2);
        assert.equal(sent.length, 3);
        assert.equal(queue.state.refused, false);
    });

    it('counts refusals of one moment as one and stops after three in a row', async () => {
        const { queue, sent, add, pass } = bench();

        for (let seq = 1; seq <= 3; seq += 1) await add(seq);

        for (const wait of [2300, 4300]) {
            sent.slice(-3).forEach((request) => request.answer(429, null));
            await flush();
            assert.equal(queue.state.halted, false);
            await pass(wait);
        }

        assert.equal(sent.length, 9);
        sent.at(-1).answer(429, null);
        await flush();
        assert.equal(queue.state.halted, true);
        await pass(60000);
        assert.equal(sent.length, 9);
        sent[6].answer(200, right());
        await flush();
        queue.retry();
        await pass(9000);
        assert.ok(sent.length > 9);
    });

    it('stops for good on an answer that no repeat can change', async () => {
        for (const [status, code, reason] of [[409, 'set_changed', 'changed'], [409, 'statement_day_closed', 'stale'], [403, null, 'stale'], [404, null, 'stale'], [419, null, 'stale'], [422, null, 'stale']]) {
            const { queue, sent, stops, add, pass, verdicts } = bench();

            await add(1);
            await add(2);
            sent[0].answer(status, { code });
            await flush();
            assert.deepEqual(stops, [reason]);
            assert.equal(sent[1].signal.aborted, true);
            sent[1].answer(200, right());
            await pass(60000);
            assert.equal(sent.length, 2);
            assert.deepEqual(verdicts, []);
            assert.equal(queue.state.open, 0);
        }
    });

    it('drops the answer of a round that was left', async () => {
        const { queue, sent, add, verdicts } = bench();

        await add(1);
        queue.clear();
        await add(1);
        sent[0].answer(200, right(false));
        await flush();
        assert.deepEqual(verdicts, []);
        sent[1].answer(200, right());
        await flush();
        assert.deepEqual(verdicts, [[0, 1, true]]);
    });
});

const dice = (seed) => {
    let state = seed;

    return () => {
        state = (state + 0x6D2B79F5) | 0;

        let mixed = Math.imul(state ^ (state >>> 15), 1 | state);

        mixed = (mixed + Math.imul(mixed ^ (mixed >>> 7), 61 | mixed)) ^ mixed;

        return ((mixed ^ (mixed >>> 14)) >>> 0) / 4294967296;
    };
};

const playQueue = async (seed) => {
    const random = dice(seed);
    const pick = (items) => items[Math.floor(random() * items.length)];
    const { queue, sent, add, pass, verdicts, waking } = bench();
    const settled = new Set();
    const silent = new Set();
    const onWay = () => sent.filter((request) => ! settled.has(request) && ! request.signal.aborted);
    const answers = {
        right: (request) => request.answer(200, right(random() < 0.5)),
        refused: (request) => request.answer(429, null),
        rested: (request) => request.answer(429, null, String(1 + Math.floor(random() * 12))),
        failed: (request) => request.answer(500, null),
        broken: (request) => request.answer(200, pick([null, {}, { data: { correct: 'yes' } }])),
    };
    const steps = [];
    let left = 3 + Math.floor(random() * 10);
    let wanted = [];
    let seq = 0;

    const check = () => {
        if (queue.state.open === 0) return;

        assert.ok(onWay().length > 0 || waking() > 0 || queue.state.halted, `seed ${seed} stands still: ${steps.join(', ')}`);
    };
    const put = async () => {
        left -= 1;
        seq += 1;
        wanted.push(seq);
        steps.push(`add ${seq}`);
        await add(seq, random() < 0.5 ? 0 : 1);
    };
    const answer = async (request, kind) => {
        settled.add(request);
        steps.push(`${kind} ${request.job.seq}`);
        answers[kind](request);
        await flush();
    };

    for (let step = 0; step < 60; step += 1) {
        const open = onWay().filter((request) => ! silent.has(request));
        const chance = random();

        if (left > 0 && chance < 0.35) {
            await put();
        } else if (open.length && chance < 0.8) {
            const request = pick(open);
            const kind = pick([...Object.keys(answers), 'silent']);

            if (kind === 'silent') {
                silent.add(request);
                steps.push(`silent ${request.job.seq}`);
            } else {
                await answer(request, kind);
            }
        } else if (queue.state.halted && chance < 0.9) {
            steps.push('retry');
            queue.retry();
            await flush();
        } else if (chance > 0.98) {
            steps.push('clear');
            queue.clear();
            wanted = [];
            left = Math.max(left, 1);
            check();
            await put();
        } else {
            const ms = pick([1, 400, 1000, 2300, 6000, CHECK.timeoutMs]);

            steps.push(`pass ${ms}`);
            await pass(ms);
        }

        check();
    }

    while (left > 0) await put();

    for (let turn = 0; turn < 40 && queue.state.open > 0; turn += 1) {
        for (const request of onWay()) await answer(request, 'right');
        if (queue.state.halted) queue.retry();
        await flush();
        check();
        await pass(CHECK.timeoutMs);
    }

    const graded = verdicts.map(([, number]) => number);

    assert.equal(queue.state.open, 0, `seed ${seed} never ends: ${steps.join(', ')}`);
    assert.equal(new Set(graded).size, graded.length, `seed ${seed} grades a card twice`);
    assert.deepEqual(wanted.filter((number) => ! graded.includes(number)), [], `seed ${seed} loses a card`);

    return steps;
};

describe('any answers at any moment', () => {
    it('never leave the queue standing still, and every card is graded once', async () => {
        const seen = new Set();

        for (let seed = 1; seed <= 500; seed += 1) {
            (await playQueue(seed)).forEach((step) => seen.add(step.split(' ')[0]));
        }

        assert.deepEqual([...seen].sort(), ['add', 'broken', 'clear', 'failed', 'pass', 'refused', 'rested', 'retry', 'right', 'silent']);
    });
});

describe('reading an answer', () => {
    const single = {};
    const batch = { ids: [1, 2] };
    const list = (...pairs) => ({ data: { results: pairs.map(([id, correct]) => ({ element_id: id, correct })) } });

    it('takes only a clear word for a verdict', () => {
        assert.deepEqual(readAnswer({ status: 200, body: right(false) }, single), { kind: 'verdict', verdict: false });
        [null, {}, { data: null }, { data: { correct: 'false' } }, { data: { correct: 0 } }, 'html'].forEach((body) => {
            assert.equal(readAnswer({ status: 200, body }, single).kind, 'again');
        });
        [204, 302, 408, 500, 502, 503].forEach((status) => assert.equal(readAnswer({ status, body: right() }, single).kind, 'again'));
    });

    it('takes a batch only with exactly the cards that were sent', () => {
        assert.deepEqual([...readAnswer({ status: 200, body: list([2, false], [1, true]) }, batch).verdict], [[2, false], [1, true]]);
        [[1], '1', '1e0', 1.5, null, -1, true].forEach((id) => assert.equal(readAnswer({ status: 200, body: list([id, true], [2, true]) }, batch).kind, 'again', JSON.stringify(id)));
        [list([1, true]), list([1, true], [3, true]), list([1, true], [1, true]), list([1, true], [2, 'yes']), list([1, true], [2, true], [3, true]), right()]
            .forEach((body) => assert.equal(readAnswer({ status: 200, body }, batch).kind, 'again'));
    });

    it('reads seconds, a date and nothing', () => {
        assert.equal(restFor('12', 0), 12000);
        assert.equal(restFor(new Date(9000).toUTCString(), 1000), 8000);
        assert.equal(restFor(new Date(1000).toUTCString(), 9000), 0);
        [null, '', 'soon'].forEach((header) => assert.equal(restFor(header, 0), null));
    });
});
