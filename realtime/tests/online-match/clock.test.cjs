"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { endsAtFor, leftAt, secondsOf, remainingSec, isInTime } = require("../../lib/online-match/clock.cjs");

const START = 1_800_000_000_000;

test("8: the clock is a moment, so a blocked process loses nothing (G-09)", () => {
  const endsAt = endsAtFor(START, 60000);
  assert.equal(remainingSec(endsAt, START), 60);
  assert.equal(remainingSec(endsAt, START + 1), 60);
  assert.equal(remainingSec(endsAt, START + 6000), 54);
  assert.equal(remainingSec(endsAt, endsAt - 1), 1);
  assert.equal(remainingSec(endsAt, endsAt), 0);
  assert.equal(remainingSec(endsAt, endsAt + 5000), 0);
});

test("8: an answer 200 ms after the end counts, one 300 ms after does not (G-09)", () => {
  const endsAt = endsAtFor(START, 60000);
  assert.equal(isInTime(endsAt, endsAt + 200), true);
  assert.equal(isInTime(endsAt, endsAt + 250), true);
  assert.equal(isInTime(endsAt, endsAt + 251), false);
  assert.equal(isInTime(endsAt, endsAt + 300), false);
});

test("a pause keeps what is left and a match without a limit has no end", () => {
  const endsAt = endsAtFor(START, 60000);
  const left = leftAt(endsAt, START + 12500);
  assert.equal(left, 47500);
  assert.equal(secondsOf(left), 48);
  assert.equal(endsAtFor(START + 100000, left), START + 147500);
  assert.equal(leftAt(endsAt, endsAt + 10), 0);
  assert.equal(endsAtFor(START, null), null);
  assert.equal(leftAt(null, START), null);
  assert.equal(remainingSec(null, START), 0);
  assert.equal(isInTime(null, START), true);
});
