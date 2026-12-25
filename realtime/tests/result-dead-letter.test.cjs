"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const os = require("node:os");
const path = require("node:path");
const test = require("node:test");
const { spawnSync } = require("node:child_process");
const { appendDeadLetter, replayDeadLetters } = require("../lib/result-dead-letter.cjs");
const { dbConfigFromEnv, storeQuizResult } = require("../lib/quiz-result-store.cjs");
const { storeGameResult } = require("../lib/game-result-store.cjs");
const { fakeGameDatabase, gamePayload } = require("./support/fake-game-db.cjs");
const { fakeDatabase, payload } = require("./support/fake-quiz-db.cjs");

function tempFile() {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), "result-dead-letter-"));
  return path.join(dir, "online-quiz-unsaved.jsonl");
}

test("an unsaved result is appended as one JSON line in a file only its owner group can read", () => {
  const file = tempFile();
  appendDeadLetter(file, "abandoned", payload("123456"), new Date("2026-10-10T10:00:00Z"));

  const lines = fs.readFileSync(file, "utf8").trim().split("\n");
  assert.equal(lines.length, 1);
  assert.deepEqual(JSON.parse(lines[0]), { reason: "abandoned", at: "2026-10-10T10:00:00.000Z", payload: payload("123456") });
  assert.equal(fs.statSync(file).mode & 0o777, 0o640 & ~process.umask());
});

test("replay stores each result once and empties the file", async () => {
  const file = tempFile();
  const db = fakeDatabase();
  appendDeadLetter(file, "abandoned", payload("111111"));
  appendDeadLetter(file, "destroyed", payload("111111"));
  appendDeadLetter(file, "shutdown", payload("222222"));

  const summary = await replayDeadLetters(file, async () => db.connection(), storeQuizResult);

  assert.equal(summary.stored, 2);
  assert.equal(summary.duplicate, 1);
  assert.equal(db.rooms.length, 2);
  assert.equal(fs.existsSync(file), false);
  assert.deepEqual(fs.readdirSync(path.dirname(file)), []);
});

test("replaying the same lines again adds nothing", async () => {
  const file = tempFile();
  const db = fakeDatabase();
  appendDeadLetter(file, "abandoned", payload("111111"));
  await replayDeadLetters(file, async () => db.connection(), storeQuizResult);
  appendDeadLetter(file, "abandoned", payload("111111"));
  const again = await replayDeadLetters(file, async () => db.connection(), storeQuizResult);

  assert.equal(again.stored, 0);
  assert.equal(again.duplicate, 1);
  assert.equal(db.rooms.length, 1);
  assert.equal(db.children.length, 4);
});

test("a line that fails or does not parse stays in the file for the next replay", async () => {
  const file = tempFile();
  const db = fakeDatabase();
  const broken = payload("333333");
  delete broken.room;
  appendDeadLetter(file, "abandoned", broken);
  fs.appendFileSync(file, "{not json\n");
  appendDeadLetter(file, "abandoned", payload("444444"));

  const summary = await replayDeadLetters(file, async () => db.connection(), storeQuizResult);

  assert.equal(summary.stored, 1);
  assert.equal(summary.failed, 1);
  assert.equal(summary.invalid, 1);
  const kept = fs.readFileSync(file, "utf8").trim().split("\n");
  assert.equal(kept.length, 2);
  assert.equal(kept[1], "{not json");
});

test("a replay interrupted after claiming the file is finished by the next one", async () => {
  const file = tempFile();
  const db = fakeDatabase();
  appendDeadLetter(file, "shutdown", payload("555555"));
  fs.renameSync(file, file + ".replaying-1-1");
  appendDeadLetter(file, "shutdown", payload("666666"));

  const summary = await replayDeadLetters(file, async () => db.connection(), storeQuizResult);

  assert.equal(summary.stored, 2);
  assert.deepEqual(fs.readdirSync(path.dirname(file)), []);
});

test("a result of a deleted question set is discarded by the replay", async () => {
  const file = tempFile();
  const db = fakeDatabase();
  db.deletedSubjects.add(3);
  appendDeadLetter(file, "abandoned", payload("111111"));

  const summary = await replayDeadLetters(file, async () => db.connection(), storeQuizResult);

  assert.deepEqual([summary.stored, summary.duplicate, summary.discarded, summary.failed], [0, 0, 1, 0]);
  assert.equal(fs.existsSync(file), false);
});

test("a replay keeps another host's result after the question set and its author are gone", async () => {
  const file = tempFile();
  const db = fakeDatabase();
  db.deletedSubjects.add(3);
  db.erasedUsers.add(9);
  const hosted = payload("111111");
  hosted.room.subject_owner_id = 9;
  appendDeadLetter(file, "abandoned", hosted);

  const summary = await replayDeadLetters(file, async () => db.connection(), storeQuizResult);

  assert.deepEqual([summary.stored, summary.duplicate, summary.discarded, summary.failed], [1, 0, 0, 0]);
  assert.equal(db.rooms.length, 1);
});

test("a game dead-letter line is replayed once through the game store", async () => {
  const file = tempFile();
  const db = fakeGameDatabase();
  appendDeadLetter(file, "abandoned", gamePayload("ABC123"));
  appendDeadLetter(file, "shutdown", gamePayload("ABC123"));

  const first = await replayDeadLetters(file, async () => db.connection(), storeGameResult);
  appendDeadLetter(file, "destroyed", gamePayload("ABC123"));
  const second = await replayDeadLetters(file, async () => db.connection(), storeGameResult);

  assert.deepEqual([first.stored, first.duplicate, second.stored, second.duplicate], [1, 1, 0, 1]);
  assert.equal(db.results.length, 1);
  assert.equal(fs.existsSync(file), false);
});

for (const [label, erase, build, fake, store, rows] of [
  ["a quiz host", (p) => (p.room.host_user_id = 41), payload, fakeDatabase, storeQuizResult, (db) => db.rooms],
  ["a quiz player", (p) => ((p.players[1].user_id = 42), 42), payload, fakeDatabase, storeQuizResult, (db) => db.rooms],
  ["a game host", (p) => ((p.result.host_user_id = 41), (p.room.host_user_id = 41), 41), gamePayload, fakeGameDatabase, storeGameResult, (db) => db.results],
  ["a game guest", (p) => ((p.result.guest_user_id = 43), (p.room.guest_user_id = 43), 43), gamePayload, fakeGameDatabase, storeGameResult, (db) => db.results],
]) {
  test("a result naming " + label + " whose account was deleted is discarded, not replayed", async () => {
    const file = tempFile();
    const db = fake();
    const kept = build("777777");
    const erased = build("888888");
    db.erasedUsers.add(erase(erased));
    appendDeadLetter(file, "abandoned", kept);
    appendDeadLetter(file, "abandoned", erased);

    const summary = await replayDeadLetters(file, async () => db.connection(), store);

    assert.deepEqual([summary.stored, summary.discarded, summary.failed], [1, 1, 0]);
    assert.equal(rows(db).length, 1);
    assert.equal(fs.existsSync(file), false);
  });
}

test("the replay script replays both servers' files, each through its own store", () => {
  const script = fs.readFileSync(path.resolve(__dirname, "../scripts/replay-unsaved-results.cjs"), "utf8");

  assert.match(script, /const logs = path\.resolve\(__dirname, "\.\.", "\.\.", "storage", "logs"\);/);
  assert.match(script, /option\("quiz-file", path\.join\(logs, "online-quiz-unsaved\.jsonl"\)\), store: storeQuizResult/);
  assert.match(script, /option\("game-file", path\.join\(logs, "online-game-unsaved\.jsonl"\)\), store: storeGameResult/);
  assert.match(script, /replayDeadLetters\(target\.file, connect, target\.store\)/);
  assert.match(script, /mysql\.createConnection\(\{ \.\.\.dbConfigFromEnv\(process\.env\)/);
});

test("the database settings match the keys the quiz server has always read", () => {
  assert.deepEqual(
    dbConfigFromEnv({ DB_HOST: " db ", DB_PORT: "70000", DB_DATABASE: "app", DB_USERNAME: "u", DB_PASSWORD: " null " }),
    { host: "db", port: 65535, database: "app", user: "u", password: "" },
  );
  assert.deepEqual(
    dbConfigFromEnv({ MYSQL_HOST: "m", MYSQL_PORT: "x", MYSQL_DATABASE: "d", MYSQL_USER: "mu", MYSQL_PASSWORD: "p" }),
    { host: "m", port: 3306, database: "d", user: "mu", password: "p" },
  );
});

function runReplay(dir) {
  return spawnSync(
    process.execPath,
    [
      path.resolve(__dirname, "../scripts/replay-unsaved-results.cjs"),
      "--quiz-file=" + path.join(dir, "online-quiz-unsaved.jsonl"),
      "--game-file=" + path.join(dir, "online-game-unsaved.jsonl"),
    ],
    { env: { ...process.env, ONLINE_QUIZ_ENV: path.join(dir, "absent.env") }, encoding: "utf8" },
  );
}

test("the replay script exits non-zero while a line stays in the file", () => {
  const dir = path.dirname(tempFile());
  const file = path.join(dir, "online-quiz-unsaved.jsonl");
  fs.writeFileSync(file, "{not json\n", { mode: 0o640 });

  const run = runReplay(dir);

  assert.equal(run.status, 1, run.stderr);
  assert.match(run.stdout, /"invalid":1/);
  assert.equal(fs.readFileSync(file, "utf8"), "{not json\n");
});

test("the replay script exits zero when nothing is pending", () => {
  const run = runReplay(path.dirname(tempFile()));

  assert.equal(run.status, 0, run.stderr);
  assert.equal(run.stdout.trim().split("\n").length, 2);
});

test("the replay script refuses to run as anyone but the owner of the dead-letter directory", { skip: process.getuid() !== 0 && "chown needs root" }, () => {
  const dir = path.dirname(tempFile());
  const file = path.join(dir, "online-quiz-unsaved.jsonl");
  fs.writeFileSync(file, "{not json\n", { mode: 0o640 });
  fs.chownSync(dir, 65534, 65534);

  const run = runReplay(dir);

  assert.equal(run.status, 2, run.stderr);
  assert.match(run.stderr, /belongs to uid 65534; run this as that user/);
  assert.equal(fs.readFileSync(file, "utf8"), "{not json\n");
  assert.deepEqual(fs.readdirSync(dir), ["online-quiz-unsaved.jsonl"]);
});
