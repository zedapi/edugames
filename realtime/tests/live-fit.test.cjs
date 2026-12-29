"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");

const { fitsBroadcast } = require("../lib/live-fit.cjs");

const four = (option) => Array(4).fill(option);

test("accepts a short sum and an ordinary question, with and without a picture", () => {
  const question = {
    text: "Markaziy Osiyodagi eng uzun daryo qaysi va u qaysi tog'lardan boshlanadi?",
    options: ["Sirdaryo, Tyan-Shan", "Amudaryo, Pomir", "Zarafshon, Zarafshon tizmasi", "Ili, Tyan-Shan"],
  };

  for (const hasImage of [false, true]) {
    assert.equal(fitsBroadcast({ text: "7 + 5 = ?", options: ["11", "12", "13", "14"], hasImage }), true);
    assert.equal(fitsBroadcast({ ...question, hasImage }), true);
  }
});

test("refuses the longest question the site allows", () => {
  const question = { text: "so'z ".repeat(200), options: four("javob ".repeat(83)) };

  assert.equal(fitsBroadcast({ ...question, hasImage: false }), false);
  assert.equal(fitsBroadcast({ ...question, hasImage: true }), false);
});

test("needs more room for a picture and for wider letters", () => {
  const text = "maktab ".repeat(142);

  assert.equal(fitsBroadcast({ text, options: four("a"), hasImage: false }), true);
  assert.equal(fitsBroadcast({ text, options: four("a"), hasImage: true }), false);
  assert.equal(fitsBroadcast({ text: "7", options: four("i".repeat(500)), hasImage: false }), true);
  assert.equal(fitsBroadcast({ text: "7", options: four("W".repeat(500)), hasImage: false }), false);
});

test("never accepts a longer text than one it refused", () => {
  for (const hasImage of [false, true]) {
    const answers = Array.from({ length: 500 }, (_, index) =>
      fitsBroadcast({ text: "savol ".repeat(20), options: four("m".repeat(index + 1)), hasImage }),
    );

    assert.equal(answers[0], true);
    assert.equal(answers.at(-1), false);
    assert.deepEqual(answers.slice(answers.indexOf(false)).filter(Boolean), []);
  }
});

test("refuses characters it cannot measure and reads broken input without an error", () => {
  assert.equal(fitsBroadcast({ text: "bir\u2028ikki", options: four("a"), hasImage: false }), false);
  assert.equal(fitsBroadcast({ text: "7", options: ["\ufdfd", "b"], hasImage: false }), false);
  assert.equal(fitsBroadcast({ text: undefined, options: undefined }), true);
  assert.equal(fitsBroadcast({ text: 7, options: [1, null, "  ", 4] }), true);
});

test("keeps an unknown letter wide and gives a mark without a letter its own room", () => {
  const longest = (piece) => {
    let count = 0;
    while (count < 300 && fitsBroadcast({ text: "7", options: four(piece.repeat(count + 1)), hasImage: true })) count += 1;
    return count;
  };

  assert.ok(longest("\u{1f7d0}") <= longest("щ") / 4);
  assert.ok(longest("क\u0941") > longest("क\u0941\u0941"));
  assert.ok(longest("ก") < longest("α"));
});

test("does not change what it is given", () => {
  const question = Object.freeze({ text: " 7 ", options: Object.freeze([" a ", "b"]), hasImage: false });

  assert.equal(fitsBroadcast(question), true);
  assert.deepEqual(question, { text: " 7 ", options: [" a ", "b"], hasImage: false });
});
