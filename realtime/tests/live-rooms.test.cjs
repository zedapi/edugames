"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const test = require("node:test");
const { liveRoomCount } = require("../lib/live-rooms.cjs");

const saved = (room) => room.saved === true;

test("finished rooms with a saved result are not live", () => {
  const rooms = new Map([
    ["A", { status: "waiting" }],
    ["B", { status: "active" }],
    ["C", { status: "finished", saved: true }],
    ["D", { status: "question_result" }],
    ["E", { status: "finished", saved: true }],
  ]);

  assert.equal(liveRoomCount(rooms, saved), 3);
});

test("a finished room whose result is not saved yet is live", () => {
  const rooms = new Map([
    ["A", { status: "finished", saved: false }],
    ["B", { status: "finished", saved: true }],
  ]);

  assert.equal(liveRoomCount(rooms, saved), 1);
});

test("no rooms is zero", () => {
  assert.equal(liveRoomCount(new Map(), saved), 0);
});

test("each server reports its own result bookkeeping to the drain", () => {
  const source = (file) => fs.readFileSync(path.resolve(__dirname, "..", file), "utf8");

  assert.match(
    source("online-game-server.cjs"),
    /liveRoomCount\(roomsThatHoldARelease\(\), function \(room\) \{\s*return room\.resultPersisted === true \|\| buildFinishedMatchSnapshot\(room\) === null;\s*\}\)/,
  );
  assert.match(
    source("online-quiz-server.cjs"),
    /liveRoomCount\(roomsByCode, resultSettled\)/,
  );
});
