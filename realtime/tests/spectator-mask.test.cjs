"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const {
  maskSpectatorEntry,
  maskSpectatorQuestions,
  maskLiveSpectatorEntry,
  maskLiveSpectatorQuestions,
} = require("../lib/spectator-mask.cjs");

function answeredEntry(side, correctIndex) {
  return {
    side: side,
    seq: 3,
    question: "2 + 2 = ?",
    options: ["3", "4", "5", "6"],
    answered: true,
    selectedIndex: correctIndex,
    correctIndex: correctIndex,
    isCorrect: true,
    playerName: "Ali",
  };
}

test("maskSpectatorEntry hides the answer-revealing fields from players", () => {
  const masked = maskSpectatorEntry(answeredEntry("host", 1));
  assert.equal(masked.correctIndex, -1);
  assert.equal(masked.selectedIndex, -1);
  assert.equal(masked.isCorrect, false);
});

test("maskSpectatorEntry keeps non-revealing fields and never mutates the source", () => {
  const source = answeredEntry("host", 1);
  const masked = maskSpectatorEntry(source);

  assert.equal(masked.question, "2 + 2 = ?");
  assert.equal(masked.playerName, "Ali");
  assert.equal(masked.answered, true);
  // The mask copies: the room's own entry keeps its real values, so the finished
  // match can still reveal the true indices to spectators.
  assert.equal(source.correctIndex, 1);
  assert.equal(source.isCorrect, true);
});

test("maskSpectatorEntry passes through null / non-object entries", () => {
  assert.equal(maskSpectatorEntry(null), null);
  assert.equal(maskSpectatorEntry(undefined), undefined);
});

test("maskSpectatorQuestions masks both sides and preserves activeSide", () => {
  const masked = maskSpectatorQuestions({
    activeSide: "host",
    host: answeredEntry("host", 1),
    guest: answeredEntry("guest", 2),
  });

  assert.equal(masked.activeSide, "host");
  assert.equal(masked.host.correctIndex, -1);
  assert.equal(masked.guest.correctIndex, -1);
  assert.equal(masked.guest.selectedIndex, -1);
  assert.equal(masked.guest.isCorrect, false);
});

test("maskSpectatorQuestions tolerates null sides", () => {
  const masked = maskSpectatorQuestions({
    activeSide: "",
    host: null,
    guest: null,
  });

  assert.equal(masked.host, null);
  assert.equal(masked.guest, null);
});

test("maskLiveSpectatorEntry strips option indices from a live spectator feed", () => {
  // A watch link is unauthenticated, so a live spectator can be a player of the
  // same shared question bank: any leaked index is an answer key.
  const masked = maskLiveSpectatorEntry(answeredEntry("host", 1));

  assert.equal(masked.correctIndex, -1);
  assert.equal(masked.selectedIndex, -1);
});

test("maskLiveSpectatorEntry keeps correctness and answered state for the live scoreboard", () => {
  const source = answeredEntry("guest", 2);
  const masked = maskLiveSpectatorEntry(source);

  assert.equal(masked.isCorrect, true);
  assert.equal(masked.answered, true);
  assert.equal(masked.question, "2 + 2 = ?");
  assert.equal(masked.playerName, "Ali");
  // Never mutates the source, so the finished room can still reveal the indices.
  assert.equal(source.correctIndex, 2);
  assert.equal(source.selectedIndex, 2);
});

test("maskLiveSpectatorEntry passes through null / non-object entries", () => {
  assert.equal(maskLiveSpectatorEntry(null), null);
  assert.equal(maskLiveSpectatorEntry(undefined), undefined);
});

test("maskLiveSpectatorQuestions masks both sides and preserves activeSide", () => {
  const masked = maskLiveSpectatorQuestions({
    activeSide: "guest",
    host: answeredEntry("host", 1),
    guest: answeredEntry("guest", 3),
  });

  assert.equal(masked.activeSide, "guest");
  assert.equal(masked.host.correctIndex, -1);
  assert.equal(masked.host.selectedIndex, -1);
  assert.equal(masked.guest.correctIndex, -1);
  assert.equal(masked.guest.selectedIndex, -1);
  // Correctness survives on both sides — only the indices are withheld.
  assert.equal(masked.host.isCorrect, true);
  assert.equal(masked.guest.isCorrect, true);
});
