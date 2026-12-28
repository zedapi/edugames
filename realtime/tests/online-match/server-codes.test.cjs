"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { withHarness, finished, results } = require("./server-finished.cjs");

const MATH = { mode: "math", visibility: "private", teamName: "Host", timeLimitSec: 60, math: { operations: ["+"], difficulty: "1" } };
const LOOKUP = "SELECT 1 FROM online_game_rooms ";

function table(answers) {
  const seen = [];
  return {
    seen,
    db: async (sql, params) => {
      if (!sql.startsWith(LOOKUP)) return undefined;
      seen.push(params[0]);
      const answer = answers.length ? answers.shift() : "free";
      if (answer === "down") throw new Error("database is down");
      if (answer === "silent") await new Promise(() => {});
      if (typeof answer === "function") await answer();
      return [answer === "taken" ? [{ 1: 1 }] : []];
    },
  };
}

async function create(harness, identity = { uid: 7, sid: "host-session" }) {
  const host = harness.connect({ ...identity, roomCodeHint: "" });
  const pending = host.call("room:create", MATH);
  await harness.settle();
  return { host, pending };
}

test("23: a code that stands in the table is not given out (S-13)", () => {
  const rows = table(["taken"]);
  return withHarness({ db: rows.db }, async (harness) => {
    const { pending } = await create(harness);
    const created = await pending;
    assert.equal(created.ok, true);
    assert.equal(rows.seen.length, 2);
    assert.equal(created.code, rows.seen[1]);
    assert.notEqual(rows.seen[0], rows.seen[1]);
  });
});

test("23: five taken codes in a row are a server error and leave no room (rule 15)", () => {
  const rows = table(["taken", "taken", "taken", "taken", "taken"]);
  return withHarness({ db: rows.db, health: true }, async (harness) => {
    const { pending } = await create(harness);
    assert.equal((await pending).error_code, "server_error");
    assert.deepEqual([rows.seen.length, harness.healthRooms()], [5, 0]);
  });
});

test("23: a database that does not answer does not stop the room", () => {
  const rows = table(["silent"]);
  return withHarness({ db: rows.db }, async (harness) => {
    const { pending } = await create(harness);
    harness.elapse(1499);
    await harness.settle();
    let done = false;
    pending.then(() => (done = true));
    await harness.settle();
    assert.equal(done, false);
    harness.elapse(1);
    assert.equal((await pending).ok, true);
  });
});

test("23: a room opened without the look-up makes it up before the first write and never writes over another (rule 15)", () => {
  const rows = table(["down", "taken"]);
  return withHarness({ db: rows.db }, async (harness) => {
    harness.makeLogDirectory();
    const match = await finished(harness);
    assert.equal(rows.seen.length, 2);
    assert.deepEqual([harness.roomUpserts().length, results(harness).length], [0, 0]);
    const lost = harness.unsavedResults();
    assert.deepEqual([lost.length, lost[0].reason, lost[0].payload.room, lost[0].payload.result.room_code], [1, "code_taken", null, match.code]);
  });
});

test("23: a room opened without the look-up is written when no row stands there", () => {
  const rows = table(["down", "down", "free"]);
  return withHarness({ db: rows.db }, async (harness) => {
    const match = await finished(harness);
    assert.equal(results(harness).length, 1);
    assert.equal(harness.lastRoomUpsert().room_code, match.code);
  });
});

test("23: a socket lost during the look-up leaves no room", () => {
  let release;
  const rows = table([() => new Promise((resolve) => (release = resolve))]);
  return withHarness({ db: rows.db, health: true }, async (harness) => {
    const { host, pending } = await create(harness);
    host.drop();
    release();
    assert.equal((await pending).ok, false);
    assert.equal(harness.healthRooms(), 0);
    const again = await create(harness);
    assert.equal((await again.pending).ok, true);
    assert.equal(harness.healthRooms(), 1);
  });
});
