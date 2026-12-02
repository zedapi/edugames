"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const test = require("node:test");
const {
  RETRY_AFTER_MS,
  MAX_ROUNDS,
  unsavedResultAction,
  resultSettled,
  sweepFinishedRoom,
  unsavedFinishedRooms,
} = require("../lib/persist-retry.cjs");

const failed = (rounds, at) => ({ status: "finished", persisted: false, persistFailedAt: at, persistRounds: rounds });

test("a failed result is retried after the pause, then abandoned after the last round", () => {
  const now = 10 * RETRY_AFTER_MS;

  assert.equal(unsavedResultAction(failed(1, now - 1000), now), "wait");
  assert.equal(unsavedResultAction(failed(1, now - RETRY_AFTER_MS), now), "retry");
  assert.equal(unsavedResultAction(failed(MAX_ROUNDS - 1, now - RETRY_AFTER_MS), now), "retry");
  assert.equal(unsavedResultAction(failed(MAX_ROUNDS, now - RETRY_AFTER_MS), now), "abandon");
});

test("a saved, saving, abandoned or never-failed room needs nothing", () => {
  const now = 10 * RETRY_AFTER_MS;
  const old = now - RETRY_AFTER_MS;

  assert.equal(unsavedResultAction({ ...failed(1, old), persisted: true }, now), "none");
  assert.equal(unsavedResultAction({ ...failed(1, old), persisting: true }, now), "none");
  assert.equal(unsavedResultAction({ ...failed(MAX_ROUNDS, old), persistAbandoned: true }, now), "none");
  assert.equal(unsavedResultAction({ status: "finished", persisted: false }, now), "none");
  assert.equal(unsavedResultAction({ ...failed(1, old), status: "question" }, now), "none");
});

test("an abandoned result stops holding the drain and a pending one keeps holding it", () => {
  assert.equal(resultSettled({ persisted: true }), true);
  assert.equal(resultSettled({ persisted: false, persistAbandoned: true }), true);
  assert.equal(resultSettled({ persisted: false }), false);
});

function sweepDeps() {
  const calls = { persist: [], deadLetter: [], destroy: [], log: [] };
  return {
    calls,
    deps: {
      persist: (room) => calls.persist.push(room.pin),
      deadLetter: (room, reason) => calls.deadLetter.push(room.pin + ":" + reason),
      destroy: (room) => calls.destroy.push(room.pin),
      log: (message) => calls.log.push(message),
    },
  };
}

const TTL = 20 * 60 * 1000;

test("the sweep retries a failed result after the pause", () => {
  const now = 10 * RETRY_AFTER_MS;
  const { calls, deps } = sweepDeps();
  sweepFinishedRoom({ ...failed(2, now - RETRY_AFTER_MS), pin: "111", endedAt: now - 1000 }, now, TTL, deps);

  assert.deepEqual(calls.persist, ["111"]);
  assert.deepEqual(calls.deadLetter, []);
  assert.deepEqual(calls.destroy, []);
});

test("the sweep abandons the last round loudly and writes the result to the dead-letter file", () => {
  const now = 10 * RETRY_AFTER_MS;
  const { calls, deps } = sweepDeps();
  const room = { ...failed(MAX_ROUNDS, now - RETRY_AFTER_MS), pin: "222", endedAt: now - 1000 };
  sweepFinishedRoom(room, now, TTL, deps);

  assert.equal(room.persistAbandoned, true);
  assert.deepEqual(calls.log, ["[online-quiz:persist] pin=222 result ABANDONED unsaved after " + MAX_ROUNDS + " rounds"]);
  assert.deepEqual(calls.deadLetter, ["222:abandoned"]);
  assert.deepEqual(calls.persist, []);
});

test("the sweep destroys an expired unsaved room only after logging it and writing it out", () => {
  const now = 10 * RETRY_AFTER_MS + TTL;
  const { calls, deps } = sweepDeps();
  sweepFinishedRoom({ ...failed(1, now - 1000), pin: "333", endedAt: now - TTL - 1 }, now, TTL, deps);

  assert.deepEqual(calls.log, ["[online-quiz:persist] pin=333 room destroyed with its result unsaved"]);
  assert.deepEqual(calls.deadLetter, ["333:destroyed"]);
  assert.deepEqual(calls.destroy, ["333"]);
});

test("the sweep destroys an expired saved room silently", () => {
  const now = 10 * RETRY_AFTER_MS + TTL;
  const { calls, deps } = sweepDeps();
  sweepFinishedRoom({ status: "finished", persisted: true, pin: "444", endedAt: now - TTL - 1 }, now, TTL, deps);

  assert.deepEqual(calls.log, []);
  assert.deepEqual(calls.deadLetter, []);
  assert.deepEqual(calls.destroy, ["444"]);
});

test("shutdown finds every finished room whose result is neither saved nor written out", () => {
  const rooms = [
    { pin: "1", status: "finished", persisted: false },
    { pin: "2", status: "finished", persisted: true },
    { pin: "3", status: "finished", persisted: false, deadLettered: true },
    { pin: "4", status: "question" },
    { pin: "5", status: "finished", persisted: false, persisting: true },
  ];

  assert.deepEqual(unsavedFinishedRooms(rooms).map((room) => room.pin), ["1", "5"]);
});

test("the quiz server wires the sweep, the dead-letter file and shutdown", () => {
  const server = fs.readFileSync(path.resolve(__dirname, "../online-quiz-server.cjs"), "utf8");

  assert.match(server, /room\.persistFailedAt = nowMs\(\);\s*room\.persistRounds = toInt\(room\.persistRounds, 0, 0\) \+ 1;/);
  assert.match(server, /sweepFinishedRoom\(room, now, cfg\.finishedRoomTtlMs, \{\s*persist: \(target\) => persistRoom\(target\)\.catch\(\(\) => \{\}\),\s*deadLetter: deadLetterRoom,\s*destroy: destroyRoom,/);
  assert.match(server, /async function shutdown\(\) \{\s*for \(const room of unsavedFinishedRooms\(roomsByCode\.values\(\)\)\) \{\s*deadLetterRoom\(room, "shutdown"\);/);
  assert.match(server, /appendDeadLetter\(UNSAVED_RESULTS_PATH, reason, buildRoomResultPayload\(room\)\);\s*room\.deadLettered = true;/);
  assert.match(server, /UNSAVED_RESULTS_PATH = path\.resolve\(__dirname, "\.\.", "storage", "logs", "online-quiz-unsaved\.jsonl"\)/);
});
