import assert from 'node:assert/strict';
import { afterEach, describe, it } from 'node:test';

import { createRoundProgressReporter } from '../../resources/free-games/shared/round-progress.js';

/**
 * The server only accepts a submitted score its progress ledger already covers.
 * A ping that is dropped instead of queued therefore does not cost a data point,
 * it costs the whole round: the submit claims a score no ping ever carried and
 * is refused, so an honest result disappears with no message.
 */

const originalFetch = globalThis.fetch;

afterEach(() => {
    globalThis.fetch = originalFetch;
});

/** Lets every queued microtask run before the next assertion. */
const settleMicrotasks = () => new Promise((resolve) => setImmediate(resolve));

/** Records every posted score and holds each request open until released. */
function deferredFetch({ failFirst = false } = {}) {
    const sent = [];
    const pending = [];
    let calls = 0;

    globalThis.fetch = (url, options) => {
        calls += 1;
        sent.push(JSON.parse(options.body).score);
        const ok = !(failFirst && calls === 1);

        return new Promise((resolve) => {
            pending.push(() => resolve({ ok }));
        });
    };

    return {
        sent,
        async release() {
            const resolve = pending.shift();
            if (resolve) resolve();
            await settleMicrotasks();
        },
    };
}

const reporter = () => createRoundProgressReporter({ endpoint: '/progress', csrfToken: 'token' });

describe('round progress reporter', () => {
    it('queues the newest score reported while a ping is in flight', async () => {
        const transport = deferredFetch();
        const progress = reporter();

        progress.report('round', 10);
        progress.report('round', 20);
        progress.report('round', 30);
        await settleMicrotasks();

        assert.deepEqual(transport.sent, [10], 'only the first ping may be in flight');

        await transport.release();

        assert.deepEqual(transport.sent, [10, 30], 'the newest queued value is sent next, not the oldest');
    });

    it('resolves flush only once the final score has been accepted', async () => {
        const transport = deferredFetch();
        const progress = reporter();

        progress.report('round', 10);
        progress.report('round', 40);
        await settleMicrotasks();

        let flushed = false;
        const flushing = progress.flush('round').then(() => {
            flushed = true;
        });

        await transport.release();
        assert.equal(flushed, false, 'flush must not resolve while 40 is still unsent');

        await transport.release();
        await flushing;

        assert.equal(flushed, true);
        assert.deepEqual(transport.sent, [10, 40]);
    });

    it('retries a refused ping instead of treating it as delivered', async () => {
        const transport = deferredFetch({ failFirst: true });
        const progress = reporter();

        progress.report('round', 15);
        await settleMicrotasks();
        await transport.release();

        assert.deepEqual(transport.sent, [15], 'a refused ping stops the drain');

        const flushing = progress.flush('round');
        await settleMicrotasks();

        assert.deepEqual(transport.sent, [15, 15], 'flush re-sends the value the server never accepted');

        await transport.release();
        await flushing;
    });

    it('never reports a lower score than one already accepted', async () => {
        const transport = deferredFetch();
        const progress = reporter();

        progress.report('round', 50);
        await settleMicrotasks();
        await transport.release();

        progress.report('round', 20);
        await settleMicrotasks();

        assert.deepEqual(transport.sent, [50], 'a stale lower value is dropped, not posted');
    });

    it('stops pinging a round the server refused and resumes on the next round', async () => {
        const sent = [];
        let status = 403;

        globalThis.fetch = async (url, options) => {
            sent.push(JSON.parse(options.body).score);

            return { ok: status === 200, status };
        };

        const progress = reporter();

        await progress.report('round', 10);
        await progress.report('round', 20);
        await progress.report('round', 30);
        await progress.flush('round');

        assert.deepEqual(sent, [10], 'a lost round is not retried on every answer');

        status = 200;
        progress.reset();
        await progress.report('next', 5);

        assert.deepEqual(sent, [10, 5], 'a new round reports again');
    });

    it('sends nothing without an endpoint or a round token', async () => {
        const transport = deferredFetch();
        const progress = reporter();

        await progress.report('', 10);
        await progress.flush('');

        assert.deepEqual(transport.sent, []);
    });
});
