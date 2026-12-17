"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const matchmaker = require("../../lib/chess/matchmaker.cjs");

const T = 1_800_000_000_000;
const first = () => 0.1;
const second = () => 0.9;

function entry(uid, rating, waited, extra = {}) {
  return { uid, pid: String(100000 + uid), rating, joinedAt: T - waited, blocked: new Set(), lastOpponentUid: null, lastWhiteAt: 0, ...extra };
}

test("the window opens by 50 every 3 seconds from 150 and has no limit after 30", () => {
  assert.equal(matchmaker.windowSize(0), 150);
  assert.equal(matchmaker.windowSize(2999), 150);
  assert.equal(matchmaker.windowSize(3000), 200);
  assert.equal(matchmaker.windowSize(9000), 300);
  assert.equal(matchmaker.windowSize(29999), 600);
  assert.equal(matchmaker.windowSize(30000), null);
  assert.deepEqual(matchmaker.windowFor(entry(1, 1000, 6000), T), { min: 750, max: 1250 });
  assert.equal(matchmaker.windowFor(entry(1, 1000, 30000), T), null);
});

test("two players further apart than the window are not paired", () => {
  assert.deepEqual(matchmaker.pairQueue([entry(1, 1000, 0), entry(2, 1151, 0)], T, first), []);
  assert.equal(matchmaker.pairQueue([entry(1, 1000, 0), entry(2, 1150, 0)], T, first).length, 1);
});

test("the larger of the two windows decides", () => {
  const pairs = matchmaker.pairQueue([entry(1, 1000, 6000), entry(2, 1240, 0)], T, first);
  assert.equal(pairs.length, 1);
  assert.deepEqual(matchmaker.pairQueue([entry(1, 1000, 6000), entry(2, 1260, 0)], T, first), []);
});

test("after thirty seconds any rating gap is allowed", () => {
  assert.equal(matchmaker.pairQueue([entry(1, 400, 30000), entry(2, 2200, 0)], T, first).length, 1);
});

test("a player is never paired with themselves or across a block in either direction", () => {
  assert.deepEqual(matchmaker.pairQueue([entry(1, 1000, 0), entry(1, 1000, 0)], T, first), []);
  const blocker = entry(1, 1000, 0, { blocked: new Set(["100002"]) });
  assert.deepEqual(matchmaker.pairQueue([blocker, entry(2, 1000, 0)], T, first), []);
  const blockee = entry(2, 1000, 0, { blocked: new Set(["100001"]) });
  assert.deepEqual(matchmaker.pairQueue([entry(1, 1000, 0), blockee], T, first), []);
});

test("the oldest entry is served first and takes the closest rating", () => {
  const pairs = matchmaker.pairQueue([entry(1, 1000, 5000), entry(2, 1100, 1000), entry(3, 1020, 500)], T, first);
  assert.equal(pairs.length, 1);
  const ids = [pairs[0].white.uid, pairs[0].black.uid].sort();
  assert.deepEqual(ids, [1, 3]);
});

test("the player who had white less recently gets white", () => {
  const pairs = matchmaker.pairQueue([entry(1, 1000, 0, { lastWhiteAt: T - 1000 }), entry(2, 1000, 0, { lastWhiteAt: T - 9000 })], T, first);
  assert.equal(pairs[0].white.uid, 2);
  assert.equal(pairs[0].black.uid, 1);
});

test("equal history is broken by the injected random source", () => {
  const a = matchmaker.pairQueue([entry(1, 1000, 0), entry(2, 1000, 0)], T, first)[0];
  const b = matchmaker.pairQueue([entry(1, 1000, 0), entry(2, 1000, 0)], T, second)[0];
  assert.equal(a.white.uid, 1);
  assert.equal(b.white.uid, 2);
});

test("the last opponent is paired again only when nobody else is allowed", () => {
  const withOther = matchmaker.pairQueue(
    [entry(1, 1000, 5000, { lastOpponentUid: 2 }), entry(2, 1000, 4000, { lastOpponentUid: 1 }), entry(3, 1100, 100)],
    T,
    first,
  );
  assert.equal(withOther.length, 1);
  assert.deepEqual([withOther[0].white.uid, withOther[0].black.uid].sort(), [1, 3]);

  const alone = matchmaker.pairQueue([entry(1, 1000, 5000, { lastOpponentUid: 2 }), entry(2, 1000, 4000, { lastOpponentUid: 1 })], T, first);
  assert.equal(alone.length, 1);
});

test("a last opponent is not repeated while the other side still has a fresh candidate", () => {
  const pairs = matchmaker.pairQueue(
    [entry(1, 1000, 5000, { lastOpponentUid: 2 }), entry(2, 1000, 4000, { lastOpponentUid: 1 }), entry(3, 1100, 100, { blocked: new Set(["100001"]) })],
    T,
    first,
  );
  assert.equal(pairs.length, 1);
  assert.deepEqual([pairs[0].white.uid, pairs[0].black.uid].sort(), [2, 3]);
});
