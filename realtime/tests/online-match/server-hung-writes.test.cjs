"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { fakeGameDatabase } = require("../support/fake-game-db.cjs");
const { withHarness, finished, forfeitRematch, pass, results, RESULT_INSERT } = require("./server-finished.cjs");
const { openMatch } = require("./room.cjs");

const LOOKUP = "SELECT 1 FROM online_game_rooms ";

test("a write that never answers is cut at 10 s, its connection destroyed, and the room is freed", () => {
  let first = null;
  const db = (sql, params) =>
    sql.startsWith(RESULT_INSERT) && (first ??= params[18]) === params[18] ? new Promise(() => {}) : undefined;
  return withHarness({ db, health: true }, async (harness) => {
    harness.makeLogDirectory();
    const match = await finished(harness);
    await forfeitRematch(harness, match);
    for (const ms of [10000, 5000, 10000, 30000, 10000, 60000, 10000, 120000, 10000]) await pass(harness, ms);
    assert.equal(results(harness).length, 1);
    assert.equal(harness.connections.destroyed, 5);
    const lost = harness.unsavedResults();
    assert.deepEqual([lost.length, lost[0].reason], [1, "abandoned"]);
    assert.equal(harness.healthRooms(), 0);
  });
});

test("an attempt is given 10 s and not less", () => {
  const db = (sql) => (sql.startsWith(RESULT_INSERT) ? new Promise(() => {}) : undefined);
  return withHarness({ db }, async (harness) => {
    await openMatch(harness).then(async (match) => {
      await match.join();
      await match.start();
      await match.clients.guest.call("room:leave", {});
    });
    await harness.settle();
    const released = harness.connections.released;
    await pass(harness, 9999);
    assert.equal(harness.connections.destroyed, 0);
    await pass(harness, 1);
    assert.deepEqual([harness.connections.destroyed, harness.connections.released], [1, released]);
  });
});

test("a room row that never answers does not hold the result behind it", () => {
  let hung = 1;
  const db = (sql) => (sql.startsWith("INSERT INTO online_game_rooms ") && hung-- > 0 ? new Promise(() => {}) : undefined);
  return withHarness({ db }, async (harness) => {
    await finished(harness);
    await pass(harness, 0);
    assert.equal(harness.connections.destroyed, 1);
    assert.equal(results(harness).length, 1);
  });
});

test("a look-up that answers late leaves nothing behind", () => {
  const answers = [];
  const db = (sql) => (sql.startsWith(LOOKUP) ? new Promise((resolve) => answers.push(resolve)) : undefined);
  return withHarness({ db }, async (harness) => {
    harness.makeLogDirectory();
    const creating = openMatch(harness);
    await pass(harness, 1500);
    const match = await creating;
    assert.equal(harness.connections.destroyed, 1);
    await pass(harness, 10000);
    assert.equal(harness.connections.destroyed, 2);
    answers[0]([[{ 1: 1 }]]);
    answers[1]([[{ 1: 1 }]]);
    await harness.settle();
    await match.join();
    await harness.settle();
    answers[2]([[]]);
    await harness.settle();
    await match.start();
    harness.elapse(61000);
    await harness.settle();
    assert.equal(answers.length, 3);
    assert.equal(results(harness).length, 1);
    assert.equal(harness.lastRoomUpsert().room_code, match.code);
    assert.deepEqual(harness.unsavedResults(), []);
  });
});

function slowCommit(mode) {
  const db = fakeGameDatabase();
  const state = { db, finish: null, commits: 0 };
  state.connection = () => {
    const inner = db.connection();
    const locks = [];
    let inside = false;
    return {
      async query(sql, params) {
        const reply = await inner.query(sql, params);
        if (sql.startsWith("SELECT GET_LOCK") && reply[0][0].acquired === 1) locks.push(params[0]);
        return reply;
      },
      async beginTransaction() {
        inside = true;
        await inner.beginTransaction();
      },
      async execute(sql, params) {
        if (sql.startsWith(LOOKUP) || !inside) return [[]];
        return inner.execute(sql, params);
      },
      async commit() {
        inside = false;
        state.commits += 1;
        if (state.commits > 1) return inner.commit();
        if (mode === "answer lost") {
          await inner.commit();
          return new Promise(() => {});
        }
        await new Promise((resolve) => (state.finish = resolve));
        await inner.commit();
        locks.forEach((name) => db.locks.delete(name));
        return undefined;
      },
      async rollback() {
        inside = false;
        await inner.rollback();
      },
      release() {},
      destroy() {
        if (mode === "answer lost") locks.forEach((name) => db.locks.delete(name));
      },
    };
  };
  return state;
}

test("a late attempt that did reach the database stores the match once: the answer was lost", () => {
  const state = slowCommit("answer lost");
  return withHarness({ connection: state.connection, health: true }, async (harness) => {
    harness.makeLogDirectory();
    await finished(harness);
    assert.equal(state.db.results.length, 1);
    await pass(harness, 10000);
    await pass(harness, 5000);
    assert.equal(state.db.results.length, 1);
    assert.equal(harness.healthRooms(), 0);
    assert.deepEqual(harness.unsavedResults(), []);
  });
});

test("a late attempt that did reach the database stores the match once: it commits after the limit", () => {
  const state = slowCommit("slow");
  return withHarness({ connection: state.connection, health: true }, async (harness) => {
    harness.makeLogDirectory();
    await finished(harness);
    await pass(harness, 10000);
    await pass(harness, 5000);
    assert.deepEqual([state.db.results.length, harness.healthRooms()], [0, 1]);
    state.finish();
    await harness.settle();
    assert.equal(state.db.results.length, 1);
    await pass(harness, 30000);
    assert.equal(state.db.results.length, 1);
    assert.equal(harness.healthRooms(), 0);
    assert.deepEqual(harness.unsavedResults(), []);
  });
});
