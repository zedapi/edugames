"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { splitQuestionQueues } = require("../lib/question-queue.cjs");

function buildBank(size) {
  const bank = [];
  let i;
  for (i = 1; i <= size; i += 1) {
    bank.push({
      id: i,
      text: "Savol " + i,
      correct: "a",
      options: ["a", "b"],
      imageUrl: "",
    });
  }
  return bank;
}

function sortedIds(queue) {
  return queue.map((item) => item.id).sort((a, b) => a - b);
}

// Restored shared-bank contract (product decision): both players see the SAME
// question bank — every question reaches both panels — only the order differs,
// and no question is duplicated or dropped.
test("splitQuestionQueues deals the full shared bank to both sides in independent orders", () => {
  const bank = buildBank(10);
  // Deterministic, side-specific shuffles: the host queue is reversed, the guest
  // queue is left as dealt. Proves the two orders are produced independently
  // while both still carry the whole bank.
  let call = 0;
  const shuffle = (array) => {
    call += 1;
    if (call === 1) array.reverse();
    return array;
  };

  const { hostQueue, guestQueue } = splitQuestionQueues(bank, shuffle);
  const allIds = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10];

  // Same bank on both sides: full size, same id set, no repeats.
  assert.equal(hostQueue.length, bank.length);
  assert.equal(guestQueue.length, bank.length);
  assert.deepEqual(sortedIds(hostQueue), allIds);
  assert.deepEqual(sortedIds(guestQueue), allIds);
  assert.equal(new Set(hostQueue.map((q) => q.id)).size, bank.length);

  // Independently ordered: each queue got its own shuffle pass, and the source
  // bank is never mutated.
  assert.equal(call, 2);
  assert.deepEqual(
    hostQueue.map((q) => q.id),
    [10, 9, 8, 7, 6, 5, 4, 3, 2, 1],
  );
  assert.deepEqual(guestQueue.map((q) => q.id), allIds);
  assert.deepEqual(bank.map((q) => q.id), allIds);
});
