"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const arenaLib = require("../../lib/chess/arena.cjs");

const START = 1_800_000_000_000;
const MIN = 60000;
const arena = { id: "5e8f6f0c-3b1a-4c1d-8a77-9a8b7c6d5e4f", title: "Friday", control: "5+3", startsAt: START, endsAt: START + 60 * MIN, cancelled: false };
const first = () => 0.1;

function member(uid, rating, extra = {}) {
  return { uid, pid: String(100000 + uid), rating, blocked: new Set(), played: 0, rank: null, waitingSince: START, lastOpponentUid: null, lastWhiteAt: 0, free: true, ...extra };
}

test("status follows the window and cancellation", () => {
  assert.equal(arenaLib.status(arena, START - 1), "upcoming");
  assert.equal(arenaLib.status(arena, START), "running");
  assert.equal(arenaLib.status(arena, START + 60 * MIN), "finished");
  assert.equal(arenaLib.status({ ...arena, cancelled: true }, START + 1), "cancelled");
});

test("joining opens ten minutes before the start and closes at the end", () => {
  assert.equal(arenaLib.canJoin(arena, START - 10 * MIN - 1), false);
  assert.equal(arenaLib.canJoin(arena, START - 10 * MIN), true);
  assert.equal(arenaLib.canJoin(arena, START + 59 * MIN), true);
  assert.equal(arenaLib.canJoin(arena, START + 60 * MIN), false);
  assert.equal(arenaLib.canJoin({ ...arena, cancelled: true }, START), false);
});

test("no pairing before the start, in the last minute or after cancellation", () => {
  const list = [member(1, 1000), member(2, 1000)];
  assert.equal(arenaLib.pairArena(arena, list, START - 1000, first).length, 0);
  assert.equal(arenaLib.pairArena(arena, list, START + MIN, first).length, 1);
  assert.equal(arenaLib.pairArena(arena, list, START + 59 * MIN - 1, first).length, 1);
  assert.equal(arenaLib.pairArena(arena, list, START + 59 * MIN, first).length, 0);
  assert.equal(arenaLib.pairArena({ ...arena, cancelled: true }, list, START + MIN, first).length, 0);
});

test("members who are not free are never paired", () => {
  const list = [member(1, 1000), member(2, 1000, { free: false })];
  assert.equal(arenaLib.pairArena(arena, list, START + MIN, first).length, 0);
});

test("before anyone has played, the nearest rating is chosen, longest waiting first", () => {
  const list = [member(1, 1000, { waitingSince: START + 1000 }), member(2, 1400, { waitingSince: START }), member(3, 1380, { waitingSince: START + 2000 }), member(4, 1020, { waitingSince: START + 3000 })];
  const pairs = arenaLib.pairArena(arena, list, START + MIN, first);
  const sets = pairs.map((pair) => [pair.white.uid, pair.black.uid].sort().join("-")).sort();
  assert.deepEqual(sets, ["1-4", "2-3"]);
});

test("once games exist, the nearest standing is chosen", () => {
  const list = [
    member(1, 1000, { played: 2, rank: 1, waitingSince: START }),
    member(2, 1000, { played: 2, rank: 2, waitingSince: START + 1 }),
    member(3, 1000, { played: 2, rank: 3, waitingSince: START + 2 }),
    member(4, 1000, { played: 2, rank: 4, waitingSince: START + 3 }),
  ];
  const pairs = arenaLib.pairArena(arena, list, START + MIN, first);
  const sets = pairs.map((pair) => [pair.white.uid, pair.black.uid].sort().join("-")).sort();
  assert.deepEqual(sets, ["1-2", "3-4"]);
});

test("a blocked pair is never made", () => {
  const list = [member(1, 1000, { blocked: new Set(["100002"]) }), member(2, 1000)];
  assert.equal(arenaLib.pairArena(arena, list, START + MIN, first).length, 0);
  const reverse = [member(1, 1000), member(2, 1000, { blocked: new Set(["100001"]) })];
  assert.equal(arenaLib.pairArena(arena, reverse, START + MIN, first).length, 0);
});

test("the last opponent is allowed only after both waited fifteen seconds and nobody else is free", () => {
  const soon = [member(1, 1000, { lastOpponentUid: 2, waitingSince: START + MIN - 14000 }), member(2, 1000, { lastOpponentUid: 1, waitingSince: START + MIN - 14000 })];
  assert.equal(arenaLib.pairArena(arena, soon, START + MIN, first).length, 0);
  const later = [member(1, 1000, { lastOpponentUid: 2, waitingSince: START + MIN - 15000 }), member(2, 1000, { lastOpponentUid: 1, waitingSince: START + MIN - 15000 })];
  assert.equal(arenaLib.pairArena(arena, later, START + MIN, first).length, 1);

  const other = [member(1, 1000, { lastOpponentUid: 2, waitingSince: START }), member(2, 1000, { lastOpponentUid: 1, waitingSince: START }), member(3, 1500, { waitingSince: START + MIN - 1000 })];
  const pairs = arenaLib.pairArena(arena, other, START + MIN, first);
  assert.equal(pairs.length, 1);
  assert.equal([pairs[0].white.uid, pairs[0].black.uid].includes(3), true);
});

function rounds(count, size) {
  const members = Array.from({ length: size }, (_, index) => member(index + 1, 1000 + index * 10, { waitingSince: START + index }));
  const unpaired = new Map(members.map((item) => [item.uid, 0]));
  const longest = new Map(members.map((item) => [item.uid, 0]));
  let now = START + MIN;
  for (let round = 0; round < count; round += 1) {
    const pairs = arenaLib.pairArena(arena, members, now, first);
    const playing = new Set();
    for (const pair of pairs) {
      playing.add(pair.white.uid);
      playing.add(pair.black.uid);
      pair.white.lastOpponentUid = pair.black.uid;
      pair.black.lastOpponentUid = pair.white.uid;
      pair.white.played += 1;
      pair.black.played += 1;
    }
    for (const item of members) {
      if (playing.has(item.uid)) {
        unpaired.set(item.uid, 0);
        item.waitingSince = now + 3 * MIN;
      } else {
        unpaired.set(item.uid, unpaired.get(item.uid) + 1);
        longest.set(item.uid, Math.max(longest.get(item.uid), unpaired.get(item.uid)));
      }
    }
    now += 3 * MIN;
  }
  return longest;
}

test("with three players nobody waits out more than two rounds in a row", () => {
  const longest = rounds(9, 3);
  assert.deepEqual(Array.from(longest.values()).map((value) => value <= 2), [true, true, true]);
  assert.equal(Math.max(...longest.values()), 1);
});

test("with four players everybody is paired every round", () => {
  const longest = rounds(6, 4);
  assert.deepEqual(Array.from(longest.values()), [0, 0, 0, 0]);
});
