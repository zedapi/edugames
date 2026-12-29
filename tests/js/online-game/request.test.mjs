import { test } from "node:test";
import assert from "node:assert/strict";
import { createRequester } from "../../../resources/game-online/net/request.js";
import { createTimers } from "./fakes.mjs";

function setup(connected = true) {
    const timers = createTimers();
    const sent = [];
    const socket = { connected, emit: (type, payload, ack) => sent.push({ type, payload, ack }) };
    const requester = createRequester({ socket: () => socket, schedule: timers.schedule });
    return { timers, sent, socket, ...requester };
}

test("31: no connection is offline and nothing is sent", async () => {
    const view = setup(false);
    assert.equal((await view.request("room:join", {})).error_code, "offline");
    assert.equal(view.sent.length, 0);
});

test("31: the default limit is 8 s and a late answer changes nothing", async () => {
    const view = setup();
    const answer = view.request("room:join", {});
    assert.deepEqual(view.timers.waits(), [8000]);
    await view.timers.advance(8000);
    view.sent[0].ack({ ok: true });
    assert.equal((await answer).error_code, "timeout");
});

test("answers keep their fields and always have the same shape", async () => {
    const view = setup();
    const good = view.request("a", { x: 1 });
    const bad = view.request("b");
    const empty = view.request("c");
    view.sent[0].ack({ ok: true, code: "1" });
    view.sent[1].ack({ ok: false, error: "Yo'q", error_code: "room_full" });
    view.sent[2].ack();
    assert.deepEqual(await good, { ok: true, code: "1" });
    assert.deepEqual(await bad, { ok: false, error: "Yo'q", error_code: "room_full", params: {} });
    assert.equal((await empty).error_code, "server_error");
    assert.deepEqual(view.sent[1].payload, {});
    assert.deepEqual(view.timers.waits(), []);
});
