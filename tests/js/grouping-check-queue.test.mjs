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
            const timer = { run, at: time + ms };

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
