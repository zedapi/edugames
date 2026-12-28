"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { arrangeQueue, splitQuestionQueues } = require("../../lib/question-queue.cjs");
const { seeded, seededShuffle } = require("./seeded.cjs");

const texts = (queue) => queue.map((question) => question.text).join("");
const questions = (list) => list.split("").map((text) => ({ text }));

function gaps(queue) {
  const last = new Map();
  let smallest = Infinity;
  queue.forEach((question, index) => {
    if (last.has(question.text)) smallest = Math.min(smallest, index - last.get(question.text));
    last.set(question.text, index);
  });
  return smallest;
}

test("a set of two questions is not asked twice in a row over a rematch, and never loops", () => {
  const shuffle = seededShuffle(seeded(20));
  let queue = arrangeQueue(questions("AB"), shuffle);
  let dealt = queue;
  for (let turn = 0; turn < 20; turn += 1) {
    queue = arrangeQueue(queue, shuffle, dealt.slice(-10));
    dealt = dealt.concat(queue);
  }
  assert.equal(gaps(dealt), 2);
});

test("a bank that cannot keep 10 keeps the largest distance it can", () => {
  const shuffle = seededShuffle(seeded(21));
  for (let turn = 0; turn < 50; turn += 1) {
    assert.equal(gaps(arrangeQueue(questions("AAABCDEFG"), shuffle)), 4);
    assert.equal(gaps(arrangeQueue(questions("AAAABBBBCD"), shuffle)), 2);
  }
  assert.equal(texts(arrangeQueue(questions("AAAA"), shuffle)), "AAAA");
  assert.deepEqual(arrangeQueue([], shuffle), []);
});

test("a small set does not replay the same order in the rematch, and keeps half its size across the seam", () => {
  const shuffle = seededShuffle(seeded(22));
  let queue = arrangeQueue(questions("ABCDEFGH"), shuffle);
  let replayed = 0;
  for (let turn = 0; turn < 50; turn += 1) {
    const next = arrangeQueue(queue, shuffle, queue.slice(-10));
    if (texts(next) === texts(queue)) replayed += 1;
    assert.ok(gaps(queue.concat(next)) > 4, texts(queue) + " " + texts(next));
    queue = next;
  }
  assert.ok(replayed < 3, String(replayed));
});

test("pictures tell questions with the same words apart", () => {
  const pictures = [
    { text: "Bu nima?", imageUrl: "/a.png" },
    { text: "Bu nima?", imageUrl: "/b.png" },
  ];
  const { hostQueue } = splitQuestionQueues(pictures, (list) => list.reverse());
  assert.deepEqual(hostQueue.map((question) => question.imageUrl), ["/b.png", "/a.png"]);
});
