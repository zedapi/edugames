import { test } from "node:test";
import assert from "node:assert/strict";
import { createServerClock } from "../../../resources/game-online/net/clock.js";
import { createTimers } from "./fakes.mjs";

const SERVER = 1798460000000;
const WRONG = 10 * 60000;

function setup(trips) {
    const timers = createTimers(SERVER + WRONG);
    const begun = timers.now();
    const serverNow = () => SERVER + (timers.now() - begun);
    let count = 0;
    let skew = 0;
    const device = () => timers.now() + skew;
    const clock = createServerClock({
        now: device,
        schedule: timers.schedule,
        request: (event) => {
            const [up, down] = trips[Math.min(count, trips.length - 1)];
            count += 1;
            assert.equal(event, "room:sync");
            return new Promise((resolve) => {
                timers.schedule(() => {
                    const at = serverNow();
                    timers.schedule(() => resolve({ ok: true, state: { serverNow: at } }), down);
                }, up);
            });
        },
    });
    return { timers, clock, serverNow, count: () => count, jump: (ms) => (skew += ms) };
}

test("32: a device clock 10 minutes wrong shows the right time left", async () => {
    const view = setup([[100, 100]]);
    const endsAt = view.serverNow() + 97000;
    view.clock.start();
    await view.timers.advance(600);
    assert.equal(view.clock.now(), view.serverNow());
    assert.equal(view.clock.remaining(endsAt), 97000 - 600);
    assert.equal(view.clock.remaining(null), 0);
    assert.equal(view.clock.remaining(view.serverNow() - 1), 0);
    assert.equal(view.clock.toDevice(endsAt), endsAt + WRONG);
});

test("E-05: three samples after a connect, one a minute, the shortest round trip wins", async () => {
    const view = setup([[900, 100], [50, 50], [700, 100], [800, 100]]);
    view.clock.start();
    await view.timers.advance(2000);
    assert.equal(view.count(), 3);
    assert.equal(view.clock.now(), view.serverNow());
    await view.timers.advance(61000);
    assert.equal(view.count(), 4);
    assert.equal(view.clock.now(), view.serverNow());
    view.clock.stop();
    await view.timers.advance(600000);
    assert.equal(view.count(), 4);
});

for (const [direction, jump] of [["forward", WRONG], ["back", -WRONG]]) {
    test(`32: a device clock that jumps ${direction} is right again after the next sample`, async () => {
        const view = setup([[50, 50], [50, 50], [50, 50], [400, 400]]);
        view.clock.start();
        await view.timers.advance(1000);
        const endsAt = view.serverNow() + 180000;
        view.jump(jump);
        assert.notEqual(view.clock.now(), view.serverNow());
        await view.timers.advance(61000);
        assert.equal(view.count(), 4);
        assert.equal(view.clock.now(), view.serverNow());
        assert.equal(view.clock.remaining(endsAt), 180000 - 61000);
    });
}

test("32: a slow sample alone does not spoil a good one", async () => {
    const view = setup([[50, 50], [50, 50], [50, 50], [3000, 100]]);
    view.clock.start();
    await view.timers.advance(70000);
    assert.equal(view.count(), 4);
    assert.equal(view.clock.now(), view.serverNow());
});
