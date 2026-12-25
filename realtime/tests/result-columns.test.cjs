"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const test = require("node:test");
const quiz = require("../lib/quiz-result-store.cjs");
const game = require("../lib/game-result-store.cjs");
const { payload } = require("./support/fake-quiz-db.cjs");
const { gamePayload } = require("./support/fake-game-db.cjs");

const root = path.resolve(__dirname, "../..");

function schemaColumns(table) {
  const baseline = fs.readFileSync(path.join(root, "database/schema/baseline/mysql.sql"), "utf8");
  const start = baseline.indexOf("CREATE TABLE `" + table + "` (");
  assert.notEqual(start, -1, table);
  const body = baseline.slice(start, baseline.indexOf("\n) ", start));
  const columns = new Set([...body.matchAll(/^ {2}`([a-z_]+)` /gm)].map((match) => match[1]));

  const migrations = path.join(root, "database/migrations");
  for (const file of fs.readdirSync(migrations)) {
    const source = fs.readFileSync(path.join(migrations, file), "utf8");
    const up = source.split(/function down\(/)[0];
    if (!up.includes("Schema::table('" + table + "'") && !up.includes("Schema::create('" + table + "'")) continue;
    for (const match of up.matchAll(/\$table->[a-zA-Z]+\('([a-z_]+)'/g)) columns.add(match[1]);
  }
  return columns;
}

function builderKeys(file, name) {
  const source = fs.readFileSync(path.join(root, "realtime", file), "utf8");
  const start = source.indexOf("function " + name + "(");
  assert.notEqual(start, -1, name);
  const body = source.slice(start, source.indexOf("\n}\n", start));
  return new Set([...body.matchAll(/^\s+([a-z][a-z_]*): /gm)].map((match) => match[1]));
}

const sorted = (values) => [...new Set(values)].sort();

test("every column the stores write exists in the schema", () => {
  const written = [
    ["online_quiz_rooms", quiz.ROOM_COLUMNS],
    ...quiz.CHILD_TABLES.map((child) => [child.table, ["room_id"].concat(child.columns, child.stamps)]),
    ["online_game_results", game.RESULT_COLUMNS],
    ["online_game_rooms", game.ROOM_COLUMNS],
  ];

  for (const [table, columns] of written) {
    const schema = schemaColumns(table);
    assert.deepEqual(columns.filter((column) => !schema.has(column)), [], table);
  }
});

test("the quiz payload builder writes exactly the store's columns", () => {
  const expected = sorted(quiz.ROOM_COLUMNS.concat(...quiz.CHILD_TABLES.map((child) => child.columns)));
  const keys = [...builderKeys("online-quiz-server.cjs", "buildRoomResultPayload")].filter(
    (key) => !["room", "players", "answers", "stats", "subject_owner_id"].includes(key),
  );

  assert.deepEqual(sorted(keys), expected);
});

test("the game payload builder writes exactly the store's columns", () => {
  const expected = sorted(game.RESULT_COLUMNS.concat(game.ROOM_COLUMNS));
  const keys = [...builderKeys("online-game-server.cjs", "buildGameResultPayload")].filter(
    (key) => !["result", "room", "status", "lastActivityAt", "matchesPlayed"].includes(key) || expected.includes(key),
  );

  assert.deepEqual(sorted(keys), expected);
});

test("a payload missing a column is refused instead of writing NULL", async () => {
  const quizPayload = payload("123456");
  delete quizPayload.room.subject_id;
  const gameResult = gamePayload("ABC123");
  delete gameResult.result.host_score;
  const refuse = { query: async () => [[{ acquired: 1 }]], beginTransaction: async () => {}, execute: async () => [[]], rollback: async () => {}, commit: async () => {} };

  await assert.rejects(quiz.storeQuizResult(refuse, quizPayload), /quiz result payload has no subject_id/);
  await assert.rejects(game.storeGameResult(refuse, gameResult), /game result payload has no host_score/);
});
