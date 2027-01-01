"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { openMatch } = require("./room.cjs");
const { withHarness, finished, forfeitRematch, pass, thirdAttemptHeld, results, RESULT_INSERT } = require("./server-finished.cjs");

const RETRIES = [5000, 30000, 60000, 120000];

function gate(failures = 0, only = () => true) {
  const state = { held: false, left: failures, attempts: 0 };
  let release;
  const waiting = new Promise((resolve) => (release = resolve));
  state.db = async (sql, params) => {
    if (!sql.startsWith(RESULT_INSERT)) return undefined;
    state.attempts += 1;
    if (state.held) {
      state.held = false;
      await waiting;
    }
    if (state.left > 0 && only(params)) {
      state.left -= 1;
      throw new Error("write refused");
    }
    return undefined;
  };
  state.release = () => release();
  return state;
}

async function twoMatches(harness, first) {
  const match = await finished(harness);
  await forfeitRematch(harness, match);
  return match;
}

test("20: the write of A is held, B is played to its end, then both are stored once in order (S-18)", () => {
  const db = gate();
  db.held = true;
  return withHarness({ db: db.db, health: true }, async (harness) => {
    const match = await twoMatches(harness);
    assert.equal(results(harness).length, 0);
    assert.equal(db.attempts, 1);
    assert.equal(harness.healthRooms(), 1);
    db.release();
    await harness.settle();
    assert.equal(results(harness).length, 2);
    const rows = harness.roomUpserts();
    assert.equal(rows.at(-1).matches_played, 2);
    assert.deepEqual(harness.roomUpserts().map((row) => row.matches_played).sort(), rows.map((row) => row.matches_played));
    assert.equal(harness.healthRooms(), 0);
    assert.deepEqual(harness.unsavedResults(), []);
    assert.equal(match.state().status, "finished");
  });
});

test("20: A fails into the dead letter and B is stored after it (S-18)", () => {
  let first = null;
  const db = gate(100, (params) => (first ??= params[18]) === params[18]);
  db.held = true;
  return withHarness({ db: db.db }, async (harness) => {
    harness.makeLogDirectory();
    await twoMatches(harness);
    db.release();
    await harness.settle();
    for (const pause of RETRIES) {
      harness.elapse(pause);
      await harness.settle();
    }
    assert.equal(db.attempts, 6);
    assert.equal(results(harness).length, 1);
    const lost = harness.unsavedResults();
    assert.deepEqual([lost.length, lost[0].reason, lost[0].payload.room.matches_played], [1, "abandoned", 1]);
    assert.equal(harness.lastRoomUpsert().matches_played, 2);
  });
});

test("a failed write is tried after 5 s and after 30 s and a success leaves no dead letter", () => {
  const db = gate(2);
  return withHarness({ db: db.db }, async (harness) => {
    harness.makeLogDirectory();
    await finished(harness);
    assert.equal(db.attempts, 1);
    harness.elapse(4999);
    await harness.settle();
    assert.equal(db.attempts, 1);
    harness.elapse(1);
    await harness.settle();
    assert.equal(db.attempts, 2);
    harness.elapse(29999);
    await harness.settle();
    assert.equal(db.attempts, 2);
    harness.elapse(1);
    await harness.settle();
    assert.deepEqual([db.attempts, results(harness).length], [3, 1]);
    assert.deepEqual(harness.unsavedResults(), []);
  });
});

test("a database away for a minute loses nothing: a match lost in its first second is stored by itself", () => {
  let backAt = Infinity;
  let harnessClock = null;
  const db = async (sql) => {
    if (sql.startsWith(RESULT_INSERT) && harnessClock.now < backAt) throw new Error("database away");
    return undefined;
  };
  return withHarness({ db, health: true }, async (harness) => {
    harness.makeLogDirectory();
    harnessClock = harness.clock;
    const match = await openMatch(harness);
    await match.join();
    await match.start();
    backAt = harness.clock.now + 60000;
    await match.clients.guest.call("room:leave", {});
    await harness.settle();
    for (const ms of RETRIES.slice(0, 3)) await pass(harness, ms);
    assert.deepEqual([results(harness).length, harness.healthRooms(), harness.unsavedResults().length], [1, 0, 0]);
  });
});

test("a rematch is stored without waiting for the retries of the match before it", () => {
  let first = null;
  const db = gate(1, (params) => (first ??= params[18]) === params[18]);
  return withHarness({ db: db.db, health: true }, async (harness) => {
    await twoMatches(harness);
    assert.deepEqual([db.attempts, results(harness).length, harness.healthRooms()], [2, 1, 1]);
    await pass(harness, 5000);
    assert.deepEqual([results(harness).length, harness.healthRooms(), harness.roomUpserts().at(-1).matches_played], [2, 0, 1]);
  });
});

test("a name of 32 emoji is stored whole", () => {
  const name = "Ab" + "\u{1F600}".repeat(30);
  return withHarness({}, async (harness) => {
    const match = await openMatch(harness);
    match.clients.guest = harness.connect({ uid: 9, sid: "guest-session" });
    assert.equal((await match.clients.guest.call("room:join", { code: match.code, teamName: name })).ok, true);
    await match.start();
    await match.clients.guest.call("room:leave", {});
    await harness.settle();
    assert.equal(results(harness)[0].params[8], name);
  });
});

test("a match left in the countdown is not stored as starting after it ended", () =>
  withHarness({}, async (harness) => {
    const match = await openMatch(harness);
    await match.join();
    assert.equal((await match.clients.host.call("room:start", {})).ok, true);
    harness.elapse(500);
    await match.clients.guest.call("room:leave", {});
    await harness.settle();
    const { params } = results(harness)[0];
    assert.equal(params[17], params[18]);
    const room = harness.lastRoomUpsert();
    assert.equal(room.started_at, room.ended_at);
  }));

test("the clean-up waits for a running write", () => {
  const db = thirdAttemptHeld();
  return withHarness({ db: db.db, health: true, env: { GAME_ONLINE_RESULT_TTL_SECONDS: "40" } }, async (harness) => {
    harness.makeLogDirectory();
    const match = await finished(harness);
    for (const ms of [5000, 30000, 4500]) await pass(harness, ms);
    assert.equal(db.attempts, 3);
    assert.equal((await match.clients.host.call("room:sync", {})).ok, true);
    db.release();
    await harness.settle();
    assert.equal((await match.clients.host.call("room:sync", {})).error_code, "not_in_room");
    assert.deepEqual([results(harness).length, harness.healthRooms(), harness.unsavedResults().length], [1, 0, 0]);
  });
});

test("the clean-up gives up a write that waits for its next try, once", () => {
  const db = gate(100);
  return withHarness({ db: db.db, env: { GAME_ONLINE_RESULT_TTL_SECONDS: "30" } }, async (harness) => {
    harness.makeLogDirectory();
    await finished(harness);
    await pass(harness, 5000);
    await pass(harness, 30000);
    harness.raise("uncaughtException", new Error("after"));
    assert.equal(db.attempts, 2);
    assert.equal(harness.unsavedResults().length, 1);
  });
});

test("shutdown writes out a match whose write is running, and one queued behind it, once each", () => {
  const db = gate();
  db.held = true;
  return withHarness({ db: db.db }, async (harness) => {
    harness.makeLogDirectory();
    await twoMatches(harness);
    await openMatch(harness);
    harness.raise("SIGTERM");
    harness.raise("SIGTERM");
    await harness.settle();
    assert.deepEqual([harness.exits, harness.unsavedResults().length], [[], 2]);
    assert.equal(harness.emitted.filter((entry) => entry.event === "room:closed").length, 1);
    harness.elapse(499);
    await harness.settle();
    assert.deepEqual(harness.exits, []);
    harness.elapse(1);
    await harness.settle();
    assert.deepEqual(harness.unsavedResults().map((line) => [line.reason, line.payload.result.room_code.length]), [["shutdown", 6], ["shutdown", 6]]);
    assert.deepEqual(harness.exits, [0]);
  });
});
