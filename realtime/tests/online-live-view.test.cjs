"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const { createPeopleMark, isMark, newMark } = require("../lib/live-marks.cjs");
const { broadcastState } = require("../lib/live-view.cjs");

const peopleOf = createPeopleMark("key");

function room(change = {}) {
  return {
    code: "123456",
    liveMark: "a".repeat(32),
    ...change,
    players: {
      host: { name: "Laylo", userId: 7, identityId: "u:7:s:one", ...change.host },
      guest: { name: "Bobur", userId: 0, identityId: "g:first", ...change.guest },
    },
  };
}

test("the mark of the people follows the room, the seats and the names", () => {
  const known = peopleOf(room());
  assert.equal(isMark(known), true);
  assert.equal(peopleOf(room()), known);
  assert.equal(peopleOf(room({ code: "654321", host: { identityId: "u:7:s:two" } })), known);

  const others = [
    { liveMark: "b".repeat(32) },
    { host: { userId: 8 } },
    { host: { name: "laylo" } },
    { guest: { name: "Boburjon" } },
    { guest: { identityId: "g:second" } },
    { guest: { userId: 9 } },
    { guest: { isBot: true } },
    { host: { name: 'Laylo","g:first' } },
  ];
  assert.equal(new Set([known, ...others.map((change) => peopleOf(room(change)))]).size, others.length + 1);
  assert.notEqual(createPeopleMark("other key")(room()), known);
});

test("an empty seat has no mark, and a bot is the same bot in its room", () => {
  assert.equal(peopleOf(room({ guest: { identityId: "" } })), null);
  assert.equal(
    peopleOf(room({ guest: { isBot: true, identityId: "bot:123456" } })),
    peopleOf(room({ guest: { isBot: true, identityId: "bot:654321" } })),
  );
});

test("each room gets its own mark", () => {
  const marks = Array.from({ length: 50 }, newMark);
  assert.equal(marks.every(isMark), true);
  assert.equal(new Set(marks).size, 50);
});

function question(side, playerName) {
  return {
    side,
    seq: 2,
    question: "2 + 2",
    options: ["3", "4"],
    answered: true,
    selectedIndex: -1,
    correctIndex: -1,
    isCorrect: true,
    playerName,
    imageUrl: "",
    imageUnavailable: false,
    roomCode: "123456",
  };
}

function state(change = {}) {
  const player = { score: 1, connected: true, ready: true, exhausted: false, voiceEnabled: false, identityId: "u:7" };
  return {
    code: "123456",
    mode: "math",
    status: "active",
    winner: "",
    finishReason: "",
    timeLimitSec: 60,
    remainingSec: 41,
    visibility: "private",
    voiceAllowed: true,
    waitTimeoutSec: 900,
    waitDeadlineAt: 1798400000000,
    waitRemainingSec: 3,
    ropePosition: 50,
    ropeLimit: 300,
    spectatorCount: 4,
    spectatorQuestion: question("guest", "Old name"),
    spectatorQuestions: { activeSide: "guest", host: null, guest: question("guest", "Old name") },
    canStart: false,
    subject: { id: 55, name: "To'plam" },
    math: { operations: ["+"], difficulty: "1", secret: 1 },
    opponentType: "bot",
    bot: { name: "Robot", difficulty: "2", difficultyLabel: "O'rta", accuracy: 0.8 },
    players: { host: { ...player, name: "Laylo" }, guest: { ...player, name: "Robot", isBot: true } },
    addedLater: "unknown",
    ...change,
  };
}

test("the broadcast gets listed fields only and the names of now", () => {
  const { roomCode, ...entry } = question("guest", "Robot");
  const player = { score: 1, connected: true, ready: true, exhausted: false, voiceEnabled: false };
  assert.deepEqual(broadcastState(state()), {
    mode: "math",
    status: "active",
    winner: "",
    finishReason: "",
    timeLimitSec: 60,
    remainingSec: 41,
    ropePosition: 50,
    ropeLimit: 300,
    canStart: false,
    opponentType: "bot",
    subject: { name: "To'plam" },
    math: { operations: ["+"], difficulty: "1" },
    bot: { name: "Robot", difficulty: "2", difficultyLabel: "O'rta" },
    players: { host: { ...player, name: "Laylo" }, guest: { ...player, name: "Robot", isBot: true } },
    spectatorQuestion: entry,
    spectatorQuestions: { activeSide: "guest", host: null, guest: entry },
  });
  assert.equal(roomCode, "123456");
});

test("a match without questions, bot and mathematics is described as well", () => {
  const plain = broadcastState(
    state({ math: null, bot: null, spectatorQuestion: null, spectatorQuestions: { activeSide: "", host: null, guest: null } }),
  );
  assert.equal(plain.math, null);
  assert.equal(plain.bot, null);
  assert.equal(plain.spectatorQuestion, null);
  assert.deepEqual(plain.spectatorQuestions, { activeSide: "", host: null, guest: null });
});
