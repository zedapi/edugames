"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { scoreWinner, ropeWinner, resolveWinner } = require("../lib/winner.cjs");

// Rope sign convention: HOST correct -> rope.position negative, GUEST correct
// -> positive. So position < 0 => host, position >= 0 => guest. These tests lock
// that in so a future "fix" cannot silently invert it.

test("ropeWinner: negative position is a host win, positive is a guest win", () => {
  assert.equal(ropeWinner(-300), "host");
  assert.equal(ropeWinner(-1), "host");
  assert.equal(ropeWinner(300), "guest");
  assert.equal(ropeWinner(1), "guest");
  // Exactly 0 never triggers a rope finish (|pos| < limit), but stay defined.
  assert.equal(ropeWinner(0), "guest");
});

test("scoreWinner: higher raw score wins, equal is a draw", () => {
  assert.equal(scoreWinner(15, 13), "host");
  assert.equal(scoreWinner(13, 15), "guest");
  assert.equal(scoreWinner(7, 7), "draw");
});

test("resolveWinner: forced winner (disconnect/forfeit) passes straight through", () => {
  assert.equal(
    resolveWinner({
      reason: "disconnect",
      forcedWinner: "guest",
      hostScore: 15,
      guestScore: 13,
      ropePosition: -120,
    }),
    "guest",
  );
  assert.equal(
    resolveWinner({ reason: "forfeit", forcedWinner: "host" }),
    "host",
  );
});

test("resolveWinner: an unfinished match has no winner whatever the score and the rope say", () => {
  assert.equal(
    resolveWinner({ reason: "unfinished", forcedWinner: null, hostScore: 15, guestScore: 13, ropePosition: -120 }),
    "",
  );
  assert.equal(resolveWinner({ reason: "unfinished", hostScore: 4, guestScore: 4, ropePosition: 0 }), "");
});

test("resolveWinner: rope finish uses the rope sign, not the raw score", () => {
  // Host reached the -limit first: host wins even if scores were close.
  assert.equal(
    resolveWinner({ reason: "rope", ropePosition: -300, hostScore: 6, guestScore: 5 }),
    "host",
  );
  // Guest reached the +limit first.
  assert.equal(
    resolveWinner({ reason: "rope", ropePosition: 300, hostScore: 5, guestScore: 6 }),
    "guest",
  );
});

test("resolveWinner: time/questions finish falls back to score (regression for the 15-13 report)", () => {
  // Reported bug: host 15 vs guest 13, no rope-limit reached -> the 15 side wins.
  assert.equal(
    resolveWinner({ reason: "time", forcedWinner: null, hostScore: 15, guestScore: 13 }),
    "host",
  );
  assert.equal(
    resolveWinner({ reason: "questions", hostScore: 13, guestScore: 15 }),
    "guest",
  );
  assert.equal(
    resolveWinner({ reason: "time", hostScore: 9, guestScore: 9 }),
    "draw",
  );
});

test("resolveWinner: the reported correct case stays correct (host 3 vs guest 12 -> guest)", () => {
  // Guest dominated correct answers, so the rope settled positive -> guest.
  assert.equal(
    resolveWinner({ reason: "rope", ropePosition: 300, hostScore: 3, guestScore: 12 }),
    "guest",
  );
});
