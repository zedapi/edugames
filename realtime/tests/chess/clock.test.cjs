"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const clock = require("../../lib/chess/clock.cjs");

test("no clock for a game without a time control", () => {
  assert.equal(clock.create("none", 0), null);
  assert.equal(clock.snapshot(null, 0), null);
});

test("a fresh 5+3 clock holds 300 seconds a side and does not run", () => {
  const value = clock.create("5+3", 1000);
  assert.deepEqual(clock.snapshot(value, 99999), { white: 300000, black: 300000, running: null });
});

test("a running clock counts the injected time down and pressing adds the increment", () => {
  const value = clock.create("5+3", 0);
  clock.start(value, "white", 1000);
  assert.equal(clock.remaining(value, "white", 11000), 290000);
  assert.equal(clock.remaining(value, "black", 11000), 300000);
  clock.press(value, "white", 11000, true);
  assert.deepEqual(clock.snapshot(value, 11000), { white: 293000, black: 300000, running: "black" });
});

test("pressing without increment leaves the side with what it had", () => {
  const value = clock.create("10+0", 0);
  clock.start(value, "white", 0);
  clock.press(value, "white", 4000, false);
  assert.equal(clock.remaining(value, "white", 4000), 596000);
});

test("a side is flagged exactly when its time is gone", () => {
  const value = clock.create("3+2", 0);
  clock.start(value, "black", 0);
  assert.equal(clock.flagged(value, 179999), null);
  assert.equal(clock.flagged(value, 180000), "black");
  assert.equal(clock.remaining(value, "black", 500000), 0);
});

test("pausing keeps what was left", () => {
  const value = clock.create("10+0", 0);
  clock.start(value, "white", 0);
  assert.equal(clock.pause(value, 5000), "white");
  assert.equal(clock.remaining(value, "white", 900000), 595000);
  assert.equal(clock.flagged(value, 900000), null);
});
