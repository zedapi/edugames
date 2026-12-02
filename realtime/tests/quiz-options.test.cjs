"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const test = require("node:test");
const {
  playableOptions,
  correctOptionIndex,
  playableRowOptions,
  isSelectableOption,
  emptyOptionCounts,
} = require("../lib/quiz-options.cjs");

test("a question with all four options keeps them in order", () => {
  assert.deepEqual(playableOptions(["4", "5", "6", "7"], 0), [
    { text: "4", isCorrect: true },
    { text: "5", isCorrect: false },
    { text: "6", isCorrect: false },
    { text: "7", isCorrect: false },
  ]);
});

test("the optional C and D the builder allows leave a playable two-option question", () => {
  assert.deepEqual(playableOptions(["4", "5", "", null], 1), [
    { text: "4", isCorrect: false },
    { text: "5", isCorrect: true },
  ]);
});

test("a blank C keeps D and its correct flag", () => {
  assert.deepEqual(playableOptions(["4", "5", "   ", "9"], 3), [
    { text: "4", isCorrect: false },
    { text: "5", isCorrect: false },
    { text: "9", isCorrect: true },
  ]);
});

test("a correct answer pointing at a blank option is not playable", () => {
  assert.equal(playableOptions(["4", "5", "", ""], 2), null);
});

test("fewer than two options is not playable", () => {
  assert.equal(playableOptions(["4", "", "", ""], 0), null);
  assert.equal(playableOptions([], 0), null);
});

test("a stored correct option is clamped to A..D the way the server reads the row", () => {
  assert.equal(correctOptionIndex(2), 2);
  assert.equal(correctOptionIndex("1"), 1);
  assert.equal(correctOptionIndex(7), 3);
  assert.equal(correctOptionIndex(255), 3);
  assert.equal(correctOptionIndex(-1), 0);
  assert.equal(correctOptionIndex(null), 0);
  assert.equal(correctOptionIndex("x"), 0);
});

test("a stored row is playable through the clamped correct option", () => {
  const row = { option_a: "4", option_b: "5", option_c: "", option_d: "7", correct_option: 7 };

  assert.deepEqual(playableRowOptions(row), [
    { text: "4", isCorrect: false },
    { text: "5", isCorrect: false },
    { text: "7", isCorrect: true },
  ]);
  assert.equal(playableRowOptions({ ...row, option_d: "" }), null);
  assert.equal(playableRowOptions({ ...row, option_a: "\u00a0\t", correct_option: null }), null);
});

test("only an index inside the question's own options can be selected", () => {
  const question = { options: ["4", "5"] };

  assert.equal(isSelectableOption(question, 0), true);
  assert.equal(isSelectableOption(question, 1), true);
  assert.equal(isSelectableOption(question, 2), false);
  assert.equal(isSelectableOption(question, 3), false);
  assert.equal(isSelectableOption(question, -1), false);
  assert.equal(isSelectableOption(question, 1.5), false);
});

test("answer counts are sized to the question's options", () => {
  assert.deepEqual(emptyOptionCounts({ options: ["4", "5"] }), [0, 0]);
  assert.deepEqual(emptyOptionCounts({ options: ["4", "5", "6"] }), [0, 0, 0]);
  assert.deepEqual(emptyOptionCounts({ options: ["4", "5", "6", "7"] }), [0, 0, 0, 0]);
});

test("the quiz server loads, accepts and counts answers through these helpers", () => {
  const source = fs.readFileSync(
    path.resolve(__dirname, "../online-quiz-server.cjs"),
    "utf8",
  );

  assert.match(source, /const optionItems = playableRowOptions\(row\);/);
  assert.doesNotMatch(source, /optionItems\.some\(/);
  assert.match(
    source,
    /if \(!isSelectableOption\(room\.currentQuestion, selectedOption\)\) \{\s*reply\(\{ ok: false, error: "Variant noto'g'ri\." \}\);/,
  );
  assert.equal((source.match(/emptyOptionCounts\(/g) || []).length, 2);
  assert.doesNotMatch(source, /\[0, 0, 0, 0\];/);
});
