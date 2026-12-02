"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const { loadGameServer, waitingRoom } = require("./support/game-server-harness.cjs");
const { markPreStartClose } = require("../lib/room-funnel.cjs");

function withServer(body) {
  return async () => {
    const harness = loadGameServer();
    try {
      await body(harness);
    } finally {
      harness.dispose();
    }
  };
}

async function joinedRoom(harness) {
  const { host, code } = await waitingRoom(harness);
  const guest = harness.connect({ uid: 9 });
  const joined = await guest.call("room:join", { code: code, teamName: "Guest" });
  assert.equal(joined.ok, true, joined.error);
  await harness.settle();

  return { host, guest, code };
}

// 25 of 112 guest arrivals never reach a started match. The row carried status
// "closed" and nothing else, so the three ways a room can close before the match
// begins were one indistinguishable bucket.
test(
  "a host who leaves after the guest arrived but before starting says so in the row",
  withServer(async (harness) => {
    const { host } = await joinedRoom(harness);

    const left = await host.call("room:leave", {});
    assert.equal(left.ok, true, left.error);
    await harness.settle();

    const room = harness.lastRoomUpsert();

    assert.equal(room.status, "closed");
    assert.equal(room.started_at, null);
    assert.notEqual(room.joined_at, null);
    assert.equal(room.finish_reason, "host_left");
  }),
);

test(
  "a host whose socket stays gone is told apart from a host who left",
  withServer(async (harness) => {
    const { host } = await joinedRoom(harness);

    host.drop();
    harness.flushTimeouts();
    await harness.settle();

    const room = harness.lastRoomUpsert();

    assert.equal(room.status, "closed");
    assert.equal(room.started_at, null);
    assert.equal(room.finish_reason, "host_disconnect");
  }),
);

test(
  "a room both sides sat in until the wait deadline says that, not that someone left",
  withServer(async (harness) => {
    await joinedRoom(harness);

    harness.advance(901 * 1000);
    harness.tick(1000);
    await harness.settle();

    const room = harness.lastRoomUpsert();

    assert.equal(room.status, "closed");
    assert.equal(room.started_at, null);
    assert.equal(room.finish_reason, "wait_timeout");
  }),
);

test(
  "every way a room closes before the match begins writes its own reason",
  withServer(async (harness) => {
    const seen = [];

    const left = await joinedRoom(harness);
    await left.host.call("room:leave", {});
    await harness.settle();
    seen.push(harness.lastRoomUpsert().finish_reason);

    const dropped = await joinedRoom(harness);
    dropped.host.drop();
    harness.flushTimeouts();
    await harness.settle();
    seen.push(harness.lastRoomUpsert().finish_reason);

    await joinedRoom(harness);
    harness.advance(901 * 1000);
    harness.tick(1000);
    await harness.settle();
    seen.push(harness.lastRoomUpsert().finish_reason);

    assert.deepEqual(seen, ["host_left", "host_disconnect", "wait_timeout"]);
  }),
);

// The production seam for the startedAt guard: the host's disconnect timer is scheduled
// while the match is live and has no early return for a finished room, so a forfeit that
// settles inside the grace period would be relabelled host_disconnect without it.
test(
  "a forfeit that settles inside the host's grace period keeps its own reason",
  withServer(async (harness) => {
    const { host, code } = await waitingRoom(harness);
    const guest = harness.connect({ uid: 9 });
    assert.equal((await guest.call("room:join", { code: code, teamName: "Guest" })).ok, true);
    await harness.settle();
    assert.equal((await host.call("room:start", {})).ok, true);
    await harness.settle();

    host.drop();
    assert.equal((await guest.call("room:leave", {})).ok, true);
    await harness.settle();
    assert.equal(harness.lastRoomUpsert().finish_reason, "forfeit");

    assert.equal(harness.runOldestTimeout(), true);
    await harness.settle();

    const room = harness.lastRoomUpsert();

    assert.equal(room.status, "finished");
    assert.equal(room.finish_reason, "forfeit");
    assert.notEqual(room.started_at, null);
  }),
);

test("a match that began keeps its own finish reason", () => {
  const started = { startedAt: 1000, finishReason: "rope" };

  assert.equal(markPreStartClose(started, "host_left"), false);
  assert.equal(started.finishReason, "rope");

  const waiting = { startedAt: 0, finishReason: "" };

  assert.equal(markPreStartClose(waiting, "host_left"), true);
  assert.equal(waiting.finishReason, "host_left");
});
