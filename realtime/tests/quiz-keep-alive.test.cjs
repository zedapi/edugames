"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const { MINUTE, loadQuizServer, startedRoom } = require("./support/quiz-server-harness.cjs");

function load(t) {
  const harness = loadQuizServer();
  t.after(() => harness.dispose());
  return harness;
}

async function idleWarned(harness) {
  const room = await startedRoom(harness);
  room.createdAt = harness.clock.now;
  assert.equal((await room.host.call("quiz:host:start")).ok, true);
  assert.equal((await room.player.call("quiz:player:answer", { optionIndex: 0 })).ok, true);
  room.lastActionAt = harness.clock.now;
  harness.clock.now = room.lastActionAt + 18 * MINUTE;
  harness.sweep();
  assert.equal(room.host.lastState().expiryWarning.reason, "idle_timeout");
  return room;
}

test("keeping the room open clears the idle warning and restarts the idle limit from now", async (t) => {
  const harness = load(t);
  const { host, player } = await idleWarned(harness);
  const keptAt = harness.clock.now;
  const mark = harness.mark();

  assert.deepEqual(await host.call("quiz:host:keep-alive"), { ok: true });
  const pushed = host.statesSince(mark);
  assert.equal(pushed.length, 1);
  assert.equal(pushed[0].expiryWarning, null);
  assert.equal(player.statesSince(mark).length, 1);

  harness.clock.now = keptAt + 20 * MINUTE - 1;
  harness.sweep();
  assert.equal(host.lastState().status, "question_result");
  harness.clock.now = keptAt + 20 * MINUTE;
  harness.sweep();
  assert.equal(host.lastState().statusReason, "idle_timeout");
});

test("keeping the room open never moves the three-hour cap", async (t) => {
  const harness = load(t);
  const room = await idleWarned(harness);
  const hardCapAt = room.createdAt + 180 * MINUTE;

  for (let at = harness.clock.now + 15 * MINUTE; at < hardCapAt - 2 * MINUTE; at += 15 * MINUTE) {
    harness.clock.now = at;
    assert.equal((await room.host.call("quiz:host:keep-alive")).ok, true);
  }
  harness.clock.now = hardCapAt - 2 * MINUTE;
  assert.equal((await room.host.call("quiz:host:keep-alive")).ok, true);
  assert.equal(room.host.lastState().expiryWarning.reason, "hard_cap");
  assert.equal(room.host.lastState().expiryWarning.limitMinutes, 180);

  assert.equal(room.player.lastState().statusLimitMinutes, 0);

  harness.clock.now = hardCapAt;
  harness.sweep();
  assert.equal(room.player.lastState().statusReason, "hard_cap");
  assert.equal(room.player.lastState().statusLimitMinutes, 180);
  assert.equal(room.host.lastState().statusLimitMinutes, 180);
});

test("keeping the room open never moves the lobby end, which is warned three minutes ahead", async (t) => {
  const harness = load(t);
  const openedAt = harness.clock.now;
  const { host, player } = await startedRoom(harness);

  harness.clock.now = openedAt + 27 * MINUTE;
  harness.sweep();
  assert.deepEqual(host.lastState().expiryWarning, {
    reason: "lobby_ttl",
    endsAt: openedAt + 30 * MINUTE,
    minutesLeft: 3,
    limitMinutes: 30,
  });
  assert.equal(player.lastState().expiryWarning, null);

  assert.equal((await host.call("quiz:host:keep-alive")).ok, true);
  harness.clock.now = openedAt + 30 * MINUTE;
  harness.sweep();
  assert.equal(player.lastState().status, "finished");
  assert.equal(player.lastState().statusReason, "lobby_ttl");
  assert.equal(player.lastState().statusLimitMinutes, 30);
});

test("only the host keeps a live room open", async (t) => {
  const harness = load(t);
  const { host, player } = await idleWarned(harness);
  const stranger = harness.connect({ uid: 9 });

  assert.deepEqual(await player.call("quiz:host:keep-alive"), { ok: false, error: "Bu room sizga tegishli emas." });
  assert.deepEqual(await stranger.call("quiz:host:keep-alive"), { ok: false, error: "Room topilmadi." });
  assert.equal(host.lastState().expiryWarning.reason, "idle_timeout");

  assert.equal((await host.call("quiz:host:end")).ok, true);
  assert.deepEqual(await host.call("quiz:host:keep-alive"), { ok: false, error: "Room yakunlangan." });
});

test("keeping the room open is limited per socket", async (t) => {
  const harness = load(t);
  const { host } = await startedRoom(harness);

  for (let index = 1; index <= 10; index += 1) {
    assert.equal((await host.call("quiz:host:keep-alive")).ok, true, "call " + index);
  }
  assert.deepEqual(await host.call("quiz:host:keep-alive"), { ok: false, error: "Juda ko'p so'rov." });
});
