"use strict";

const assert = require("node:assert/strict");
const crypto = require("node:crypto");
const fs = require("node:fs");
const path = require("node:path");
const test = require("node:test");
const { storeGameResult } = require("../lib/game-result-store.cjs");
const { fakeGameDatabase, gamePayload } = require("./support/fake-game-db.cjs");

test("a match result is stored with its room row", async () => {
  const db = fakeGameDatabase();
  const outcome = await storeGameResult(db.connection(), gamePayload("ABC123"));

  assert.equal(outcome.stored, true);
  assert.equal(db.results.length, 1);
  assert.equal(db.rooms.size, 1);
});

test("storing the same match twice writes one result", async () => {
  const db = fakeGameDatabase();
  await storeGameResult(db.connection(), gamePayload("ABC123"));
  const second = await storeGameResult(db.connection(), gamePayload("ABC123"));

  assert.equal(second.stored, false);
  assert.equal(second.resultId, db.results[0].id);
  assert.equal(db.results.length, 1);
});

test("a rematch in the same room is a second result", async () => {
  const db = fakeGameDatabase();
  const rematch = gamePayload("ABC123");
  rematch.result.started_at = "2026-10-10 10:02:00";
  rematch.result.ended_at = "2026-10-10 10:04:00";
  await storeGameResult(db.connection(), gamePayload("ABC123"));
  await storeGameResult(db.connection(), rematch);

  assert.equal(db.results.length, 2);
});

test("a retry after a commit whose acknowledgement was lost does not duplicate the result", async () => {
  const db = fakeGameDatabase();
  db.failCommitAfterWrite = true;
  await assert.rejects(storeGameResult(db.connection(), gamePayload("ABC123")));
  const retry = await storeGameResult(db.connection(), gamePayload("ABC123"));

  assert.equal(retry.stored, false);
  assert.equal(db.results.length, 1);
  assert.equal(db.locks.size, 0);
});

test("a match held by another writer's lock is not written", async () => {
  const db = fakeGameDatabase();
  await db.connection().query("SELECT GET_LOCK(?, 10) AS acquired", [
    "online_game_result:" +
      crypto.createHash("sha1").update("ABC123|2026-10-10 10:00:00|2026-10-10 10:01:29").digest("hex"),
  ]);

  await assert.rejects(storeGameResult(db.connection(), gamePayload("ABC123")), /lock was not acquired/);
  assert.equal(db.results.length, 0);
});

test("columns come from the allowlist and the room upsert never moves a newer room row back", async () => {
  const db = fakeGameDatabase();
  const hostile = gamePayload("XYZ789");
  hostile.result["winner) VALUES (1); DROP TABLE x; --"] = "x";
  hostile.room["status = 'x', DROP TABLE y; --"] = "y";
  await storeGameResult(db.connection(), hostile);

  assert.equal(db.results.length, 1);
  assert.ok(db.sql.every((sql) => !sql.includes("DROP")));
  const upsert = db.sql.find((sql) => sql.startsWith("INSERT INTO online_game_rooms "));
  const updates = upsert.split("ON DUPLICATE KEY UPDATE ")[1].split(/, (?=[a-z_]+ = )/);
  assert.ok(updates.length > 1);
  assert.ok(
    updates.every((update) => update.includes("IF(VALUES(last_activity_at) >= COALESCE(last_activity_at, VALUES(last_activity_at))")),
    upsert,
  );
  assert.ok(updates[updates.length - 1].startsWith("last_activity_at = "));
});

test("the game server persists and dead-letters through the shared libraries", () => {
  const server = fs.readFileSync(path.resolve(__dirname, "../online-game-server.cjs"), "utf8");

  assert.match(server, /await storeGameResult\(connection, payload\);\s*room\.resultPersisted = true;/);
  assert.doesNotMatch(server, /INSERT INTO online_game_results/);
  assert.match(server, /UNSAVED_RESULTS_PATH = path\.resolve\(__dirname, "\.\.", "storage", "logs", "online-game-unsaved\.jsonl"\)/);
  assert.match(server, /appendDeadLetter\(UNSAVED_RESULTS_PATH, reason, payload\);\s*room\.deadLetteredEndedAt = room\.endedAt;/);
  assert.match(server, /" cleanup retries",\s*\);\s*deadLetterMatch\(liveRoom, "abandoned"\);\s*destroyRoom\(liveRoom\.code\);/);
  assert.match(server, /function destroyRoom\(code\) \{\s*var room = rooms\.get\(code\);\s*if \(!room\) return;\s*deadLetterMatch\(room, "destroyed"\);/);
  assert.match(server, /function resetMatchState\(room\) \{\s*deadLetterMatch\(room, "reset"\);/);
  assert.match(server, /async function shutdown\(signal\) \{\s*rooms\.forEach\(function \(room\) \{\s*deadLetterMatch\(room, "shutdown"\);/);
  assert.match(server, /if \(!room \|\| room\.status !== "finished" \|\| room\.resultPersisted === true\) return;\s*if \(room\.deadLetteredEndedAt === room\.endedAt\) return;/);
});
