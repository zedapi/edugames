"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const test = require("node:test");
const { storeQuizResult } = require("../lib/quiz-result-store.cjs");
const { fakeDatabase, payload } = require("./support/fake-quiz-db.cjs");

test("a result is stored with its players, answers and question stats", async () => {
  const db = fakeDatabase();
  const outcome = await storeQuizResult(db.connection(), payload("123456"));

  assert.equal(outcome.stored, true);
  assert.equal(db.rooms.length, 1);
  assert.deepEqual(
    db.children.map((row) => row.table),
    ["online_quiz_room_players", "online_quiz_room_players", "online_quiz_answers", "online_quiz_room_question_stats"],
  );
  assert.ok(db.children.every((row) => row.params[0] === db.rooms[0].id));
});

test("storing the same result twice writes it once", async () => {
  const db = fakeDatabase();
  await storeQuizResult(db.connection(), payload("123456"));
  const second = await storeQuizResult(db.connection(), payload("123456"));

  assert.equal(second.stored, false);
  assert.equal(second.roomId, db.rooms[0].id);
  assert.equal(db.rooms.length, 1);
  assert.equal(db.children.length, 4);
});

test("a retry after a commit whose acknowledgement was lost does not duplicate the result", async () => {
  const db = fakeDatabase();
  db.failCommitAfterWrite = true;
  await assert.rejects(storeQuizResult(db.connection(), payload("123456")));
  const retry = await storeQuizResult(db.connection(), payload("123456"));

  assert.equal(retry.stored, false);
  assert.equal(db.rooms.length, 1);
  assert.equal(db.locks.size, 0);
});

test("a result held by another writer's lock is not written", async () => {
  const db = fakeDatabase();
  const first = db.connection();
  await first.query("SELECT GET_LOCK(?, 10) AS acquired", [
    "online_quiz_result:" + require("node:crypto").createHash("sha1").update("123456|2026-10-10 10:00:00|2026-10-10 10:05:00").digest("hex"),
  ]);

  await assert.rejects(storeQuizResult(db.connection(), payload("123456")), /lock was not acquired/);
  assert.equal(db.rooms.length, 0);
});

test("columns come from the allowlist, never from payload keys", async () => {
  const db = fakeDatabase();
  const hostile = payload("654321");
  hostile.players[0]["nickname) VALUES (1); DROP TABLE x; --"] = "x";
  await storeQuizResult(db.connection(), hostile);

  assert.equal(db.rooms.length, 1);
  assert.ok(db.sql.length > 0);
  assert.ok(db.sql.every((sql) => !sql.includes("DROP")));
});

test("the quiz server persists through the shared store", () => {
  const server = fs.readFileSync(path.resolve(__dirname, "../online-quiz-server.cjs"), "utf8");

  assert.match(server, /await storeQuizResult\(connection, buildRoomResultPayload\(room\)\);/);
  assert.doesNotMatch(server, /INSERT INTO online_quiz_/);
});

test("a result is stored only after its question set row is locked", async () => {
  const db = fakeDatabase();
  await storeQuizResult(db.connection(), payload("123456"));

  const lock = db.sql.findIndex((sql) => sql.endsWith("FROM online_quiz_subjects WHERE id = ? LOCK IN SHARE MODE"));
  const insert = db.sql.findIndex((sql) => sql.startsWith("INSERT INTO online_quiz_rooms "));
  assert.ok(lock !== -1 && lock < insert);
});

test("a result of a deleted question set is not stored and not retried", async () => {
  const db = fakeDatabase();
  db.deletedSubjects.add(3);
  const outcome = await storeQuizResult(db.connection(), payload("123456"));

  assert.deepEqual(outcome, { stored: false, roomId: 0 });
  assert.equal(db.rooms.length, 0);
  assert.equal(db.children.length, 0);
  assert.equal(db.commits, 1);
  assert.equal(db.locks.size, 0);
});

function hostedResult(hostId, ownerId) {
  const result = payload("123456");
  result.room.host_user_id = hostId;
  if (ownerId !== undefined) result.room.subject_owner_id = ownerId;
  return result;
}

for (const [name, hostId, ownerId] of [
  ["the author hosted", 7, 7],
  ["the author hosted and one id is text", 7, "7"],
  ["the author is not recorded", 7, undefined],
  ["the author is empty", 7, null],
  ["the author is zero", 7, 0],
  ["the host is empty", null, 9],
]) {
  test("a result of a deleted question set is dropped when " + name, async () => {
    const db = fakeDatabase();
    db.deletedSubjects.add(3);

    assert.deepEqual(await storeQuizResult(db.connection(), hostedResult(hostId, ownerId)), { stored: false, roomId: 0 });
    assert.equal(db.rooms.length, 0);
    assert.equal(db.children.length, 0);
    assert.equal(db.locks.size, 0);
  });
}

test("a result of a deleted question set stays with another host, complete and once", async () => {
  const db = fakeDatabase();
  db.deletedSubjects.add(3);

  assert.equal((await storeQuizResult(db.connection(), hostedResult(7, 9))).stored, true);
  assert.equal((await storeQuizResult(db.connection(), hostedResult(7, 9))).stored, false);
  assert.equal(db.rooms.length, 1);
  assert.deepEqual(db.rooms[0].slice(0, 4), ["123456", 3, "Matematika", 7]);
  assert.deepEqual(
    db.children.map((row) => row.table),
    ["online_quiz_room_players", "online_quiz_room_players", "online_quiz_answers", "online_quiz_room_question_stats"],
  );
  assert.deepEqual(db.children[3].params.slice(1, 6), [11, 0, "2+2", "[]", 2]);
});

test("the author of the question set is never written with the result", async () => {
  const db = fakeDatabase();
  await storeQuizResult(db.connection(), hostedResult(7, 987654321));

  assert.equal(db.rooms.length, 1);
  assert.ok(db.sql.every((sql) => !sql.includes("owner")));
  assert.ok(!JSON.stringify([db.rooms, db.children]).includes("987654321"));
});
