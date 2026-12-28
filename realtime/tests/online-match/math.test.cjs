"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { distinctCount, rangeFor, buildQuestion, wrongOptions, optionsFor, buildBank } = require("../../lib/online-match/math.cjs");
const { splitQuestionQueues, arrangeQueue } = require("../../lib/question-queue.cjs");
const { seeded, seededInt, seededShuffle } = require("./seeded.cjs");

const OPERATIONS = ["+", "-", "*", "/", "compare"];
const LEVELS = ["1", "2", "3"];
const SAMPLE = 10000;

test("10: only one-digit division is too small, and it takes the next level (G-11 b)", () => {
  assert.equal(distinctCount("/", { min: 1, max: 9 }, 100), 6);
  assert.equal(distinctCount("-", { min: 1, max: 9 }, 100), 36);
  assert.equal(distinctCount("*", { min: 1, max: 9 }, 100), 64);
  assert.equal(distinctCount("+", { min: 1, max: 9 }, 100), 81);
  for (const operation of OPERATIONS) {
    for (const level of LEVELS) {
      const range = rangeFor(operation, level);
      assert.equal(range.widened, operation === "/" && level === "1", operation + level);
      assert.ok(distinctCount(operation, range, 20) >= 20, operation + level);
    }
  }
  assert.deepEqual(rangeFor("/", "1"), { min: 10, max: 99, widened: true });
  assert.equal(buildBank(30, ["+", "/"], "1").widened, true);
  assert.equal(buildBank(30, ["+", "*"], "1").widened, false);
});

test("10: wrong options are typical mistakes, one shares the last digit, none negative (G-11 c, f)", () => {
  const random = seeded(10);
  const randomInt = seededInt(random);
  for (const operation of ["+", "-", "*", "/"]) {
    for (const level of LEVELS) {
      const range = rangeFor(operation, level);
      for (let turn = 0; turn < SAMPLE; turn += 1) {
        const expression = buildQuestion(operation, range, randomInt);
        const wrong = wrongOptions(expression, randomInt);
        const label = expression.text + " " + wrong.join(",");
        assert.equal(new Set([expression.answer, ...wrong]).size, 4, label);
        assert.ok(wrong.every((value) => Number.isInteger(value) && value >= 0), label);
        assert.ok(wrong.some((value) => value % 10 === expression.answer % 10), label);
        assert.ok(expression.answer >= 0, label);
      }
    }
  }
});

test("10: one off and the neighbouring row of the table are offered", () => {
  const randomInt = seededInt(seeded(11));
  const seen = new Set();
  for (let turn = 0; turn < 500; turn += 1) {
    wrongOptions({ op: "*", a: 7, b: 8, answer: 56 }, randomInt).forEach((value) => seen.add(value));
  }
  assert.deepEqual([...seen].sort((a, b) => a - b), [46, 48, 49, 55, 57, 63, 64, 66]);
});

test("10: '=' is in 30 to 36 % and '<', '>' come equally often, options in order (G-11 d, e)", () => {
  const randomInt = seededInt(seeded(12));
  for (const level of LEVELS) {
    const range = rangeFor("compare", level);
    const count = { "<": 0, "=": 0, ">": 0 };
    for (let turn = 0; turn < SAMPLE; turn += 1) {
      const expression = buildQuestion("compare", range, randomInt);
      count[expression.answer] += 1;
    }
    assert.ok(count["="] >= 3000 && count["="] <= 3600, level + " " + count["="]);
    assert.ok(Math.abs(count["<"] - count[">"]) < 300, level + " " + JSON.stringify(count));
  }
  assert.deepEqual(optionsFor({ op: "compare", answer: ">" }), ["<", "=", ">"]);
  const bank = buildBank(600, ["compare"], "1", { randomInt }).questions;
  const equal = bank.filter((question) => question.correct === "=").length;
  assert.ok(equal >= 160 && equal <= 240, String(equal));
});

function assertSpaced(dealt, distance, label) {
  const last = new Map();
  dealt.forEach((question, index) => {
    if (last.has(question.text)) {
      assert.ok(index - last.get(question.text) > distance, label + " " + question.text + " at " + index);
    }
    last.set(question.text, index);
  });
}

test("10: in the queue of each side, rematch included, no question returns within 10 (G-11 a)", () => {
  const random = seeded(13);
  const randomInt = seededInt(random);
  const shuffle = seededShuffle(random);
  const choices = [...OPERATIONS.map((operation) => [operation]), ["+", "/"], OPERATIONS];
  for (const operations of choices) {
    for (const count of [120, 600, 1500]) {
      const bank = buildBank(count, operations, "1", { randomInt }).questions;
      const queues = splitQuestionQueues(bank, shuffle);
      for (const queue of [queues.hostQueue, queues.guestQueue]) {
        const rematch = arrangeQueue(queue, shuffle, queue.slice(0, 37));
        assert.equal(rematch.length, bank.length);
        assertSpaced(queue, 10, operations.join("") + count);
        assertSpaced(queue.slice(0, 37).concat(rematch), 10, operations.join("") + count + " rematch");
      }
    }
  }
});
