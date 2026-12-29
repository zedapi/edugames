"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { withHarness, finished, playToTheEnd, pass, thirdAttemptHeld } = require("./server-finished.cjs");

const call = (match, side, event, payload = {}) => match.clients[side].call(event, payload);
const codeOf = async (match, side, event) => (await call(match, side, event)).error_code;
const closed = (match, side) => match.sent(side, "room:rematch:closed");
const run = (body, options = {}) => () => withHarness(options, async (harness) => body(harness, await finished(harness)));
const gone = async (match) => (await codeOf(match, "host", "room:sync")) === "not_in_room";

test("19: an offer is seen by both, watchers stay, and acceptance starts the countdown (S-10)", () =>
  withHarness({}, async (harness) => {
    const { openMatch } = require("./room.cjs");
    const match = await openMatch(harness);
    await match.join();
    await match.start();
    const { token } = await call(match, "host", "room:watch:create");
    const viewer = harness.connect({ uid: 11 });
    assert.equal((await viewer.call("room:watch:join", { token })).ok, true);
    await match.turn("host", true);
    harness.elapse(61000);
    await harness.settle();
    const offered = await call(match, "guest", "room:rematch:offer");
    assert.deepEqual([offered.ok, match.state().rematch], [true, { offeredBy: "guest", expiresAt: harness.clock.now + 20000 }]);
    assert.equal(await codeOf(match, "guest", "room:rematch:accept"), "rematch_expired");
    const before = match.toRoom("match:countdown").length;
    assert.equal((await call(match, "host", "room:rematch:accept")).ok, true);
    assert.equal(match.toRoom("match:countdown").at(-1).why, "rematch");
    assert.equal(match.toRoom("match:countdown").length, before + 1);
    assert.deepEqual([match.state().phase, match.state().rematch, match.state().spectatorCount], ["countdown", null, 1]);
    assert.equal(closed(match, "host").length, 0);
  }));

test("19: a declined offer closes for both and a late answer says so", run(async (harness, match) => {
  await call(match, "host", "room:rematch:offer");
  assert.equal((await call(match, "guest", "room:rematch:decline")).ok, true);
  for (const side of ["host", "guest"]) assert.deepEqual(closed(match, side), [{ why: "declined", by: "guest" }]);
  assert.equal(match.state().rematch, null);
  assert.equal(await codeOf(match, "guest", "room:rematch:accept"), "rematch_declined");
}));

test("19: a dropped connection and a player who left are told apart, until he is back (S-10)", run(async (harness, match) => {
  const guest = () => {
    const { connected, left } = match.state().players.guest;
    return [connected, left];
  };
  const back = async () => {
    const socket = harness.connect({ uid: 9, sid: "guest-session" });
    assert.equal((await socket.call("room:return", { code: match.code })).ok, true);
    return socket;
  };
  assert.deepEqual(guest(), [true, false]);
  match.drop("guest");
  assert.deepEqual(guest(), [false, false]);
  for (const event of ["room:leave", "room:close"]) {
    const socket = await back();
    assert.deepEqual(guest(), [true, false]);
    assert.equal((await socket.call(event)).ok, true);
    assert.deepEqual(guest(), [false, true]);
  }
  await back();
  assert.deepEqual(guest(), [true, false]);
}));

test("19: both players are told until when a rematch can be offered, a viewer is not (S-10)", () =>
  withHarness({ env: { GAME_ONLINE_RESULT_TTL_SECONDS: "40" } }, async (harness) => {
    const { openMatch } = require("./room.cjs");
    const match = await openMatch(harness);
    await match.join();
    await match.start();
    const { token } = await call(match, "host", "room:watch:create");
    const viewer = harness.connect({ uid: 11 });
    assert.equal((await viewer.call("room:watch:join", { token })).ok, true);
    assert.equal(match.state().rematchUntil, null);
    await match.turn("host", true);
    harness.elapse(61000);
    await harness.settle();
    const until = match.sent("host", "game:ended").at(-1).finishedAt + 40000;

    assert.equal(match.state().rematchUntil, until);
    for (const side of ["host", "guest"]) assert.equal(match.sent(side, "game:ended").at(-1).rematchUntil, until);
    match.drop("guest");
    match.back("guest");
    await harness.settle();
    assert.deepEqual([match.sent("guest", "game:ended").at(-1).replay, match.sent("guest", "game:ended").at(-1).rematchUntil], [true, until]);

    const told = harness.emitted.filter(({ to, except = [] }) => to === viewer.id || (to === match.code && !except.includes(viewer.id)));
    assert.ok(told.some(({ event, payload }) => event === "room:state" && payload.status === "finished"));
    assert.ok(told.some(({ event }) => event === "game:ended"));
    for (const { event, payload } of told) assert.ok(!payload?.rematchUntil, event);
  }));

test("19: an offer runs out after 20 s", run(async (harness, match) => {
  await call(match, "host", "room:rematch:offer");
  harness.elapse(19999);
  assert.equal(closed(match, "guest").length, 0);
  harness.elapse(1);
  assert.deepEqual(closed(match, "guest"), [{ why: "expired", by: "host" }]);
  assert.equal(await codeOf(match, "guest", "room:rematch:accept"), "rematch_expired");
}));

test("19: an offer of the other side while one stands is an acceptance", run(async (harness, match) => {
  await call(match, "host", "room:rematch:offer");
  assert.equal((await call(match, "host", "room:rematch:offer")).ok, true);
  assert.equal(match.state().status, "finished");
  assert.equal((await call(match, "guest", "room:rematch:offer")).ok, true);
  assert.equal(match.state().phase, "countdown");
}));

for (const [label, leave] of [["leaves", (match) => call(match, "guest", "room:leave")], ["drops", (match) => match.drop("guest")]]) {
  test("19: the offer closes as left when the other side " + label, run(async (harness, match) => {
    await call(match, "host", "room:rematch:offer");
    await leave(match);
    assert.deepEqual(closed(match, "host"), [{ why: "left", by: "guest" }]);
    assert.equal(await codeOf(match, "host", "room:rematch:offer"), "guest_left");
  }));
}

test("19: an offer at second 295 keeps the room until it has run out (S-10)", run(async (harness, match) => {
  harness.elapse(294000);
  assert.equal((await call(match, "host", "room:rematch:offer")).ok, true);
  harness.elapse(15000);
  assert.equal(await gone(match), false);
  harness.elapse(5000);
  await harness.settle();
  assert.deepEqual(closed(match, "guest"), [{ why: "expired", by: "host" }]);
  assert.equal(await gone(match), true);
}));

test("19: an offer at second 295 can still be accepted after second 300", run(async (harness, match) => {
  harness.elapse(294000);
  await call(match, "host", "room:rematch:offer");
  harness.elapse(10000);
  assert.equal((await call(match, "guest", "room:rematch:accept")).ok, true);
  harness.elapse(3000);
  assert.equal(match.state().phase, "play");
}));

test("19: no new offer begins after the time of the room, also while it still stands (rule 16)", () => {
  const db = thirdAttemptHeld();
  return withHarness({ db: db.db, env: { GAME_ONLINE_RESULT_TTL_SECONDS: "40" } }, async (harness) => {
    const match = await finished(harness);
    for (const ms of [5000, 30000, 4500]) await pass(harness, ms);
    assert.equal(await codeOf(match, "host", "room:rematch:offer"), "rematch_expired");
    assert.equal(await gone(match), false);
    db.release();
    await harness.settle();
    assert.equal(await gone(match), true);
  });
});

test("19: a bot accepts at once", () =>
  withHarness({}, async (harness) => {
    const { openMatch } = require("./room.cjs");
    const match = await openMatch(harness, { bot: { difficulty: "1" } });
    await playToTheEnd(harness, match);
    assert.equal((await call(match, "host", "room:rematch:offer")).ok, true);
    assert.deepEqual([match.state().phase, match.state().rematch], ["countdown", null]);
  }));

test("19: a silent side refuses the rematch after 2 s (S-02)", run(async (harness, match) => {
  await call(match, "host", "room:rematch:offer");
  match.clients.host.mute();
  const pending = call(match, "guest", "room:rematch:accept");
  harness.elapse(2000);
  assert.equal((await pending).error_code, "opponent_offline");
  assert.equal(match.state().status, "finished");
  assert.deepEqual(closed(match, "guest"), [{ why: "left", by: "host" }]);
}));

test("19: an answer with the matchId of the first match is refused in the second (E-04)", run(async (harness, match) => {
  const old = match.state().matchId;
  await match.rematch();
  harness.elapse(3000);
  assert.equal((await match.press("host", { matchId: old })).error_code, "match_mismatch");
}));

test("19: six offers, six acceptances and six refusals in ten seconds", run(async (harness, match) => {
  for (const event of ["room:rematch:offer", "room:rematch:accept", "room:rematch:decline"]) {
    const side = event.endsWith("offer") ? "host" : "guest";
    for (let sent = 0; sent < 6; sent += 1) assert.notEqual(await codeOf(match, side, event), "rate_limited");
    assert.equal(await codeOf(match, side, event), "rate_limited", event);
  }
}));

test("a side that comes back to a finished room gets the ending again with its own mistakes", run(async (harness, match) => {
  const sent = () => harness.emitted.filter((entry) => entry.event === "game:ended" && entry.payload.replay);
  match.drop("guest");
  match.back("guest");
  assert.deepEqual(sent().map((entry) => entry.to), [match.clients.guest.id]);
  const { payload } = sent()[0];
  assert.deepEqual([payload.matchId, payload.reason, payload.mistakes], [match.state().matchId, "time", []]);
}));

test("19: an away host answers the guest with opponent_offline", run(async (harness, match) => {
  match.drop("host");
  assert.equal(await codeOf(match, "guest", "room:rematch:offer"), "opponent_offline");
}));
