"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { pickQuestion, needsTiebreak, mayAnswer, tiebreakResult } = require("../../lib/online-match/tiebreak.cjs");
const { seeded } = require("./seeded.cjs");

const bank = Array.from({ length: 6 }, (_, index) => ({ text: "Q" + index }));

test("6: the deciding question is one that neither side has seen (G-06)", () => {
  const random = seeded(3);
  for (let turn = 0; turn < 50; turn += 1) {
    const question = pickQuestion({ bank, hostAsked: bank.slice(0, 3), guestAsked: [bank[4]], random });
    assert.ok([bank[3], bank[5]].includes(question), question.text);
  }
});

test("6: an unseen question wins over one asked long ago", () => {
  const many = Array.from({ length: 30 }, (_, index) => ({ text: "U" + index }));
  const random = seeded(5);
  for (let turn = 0; turn < 50; turn += 1) {
    const question = pickQuestion({ bank: many, hostAsked: many.slice(0, 25), guestAsked: [], random });
    assert.ok(many.indexOf(question) >= 25, question.text);
  }
});

test("6: when all are seen it is not one of the last ones asked", () => {
  const many = Array.from({ length: 14 }, (_, index) => ({ text: "M" + index }));
  const random = seeded(4);
  for (let turn = 0; turn < 50; turn += 1) {
    const question = pickQuestion({ bank: many, hostAsked: many, guestAsked: many, random });
    assert.ok(many.indexOf(question) < 4, question.text);
  }
  const two = bank.slice(0, 2);
  assert.equal(pickQuestion({ bank: two, hostAsked: two, guestAsked: two, random }), two[0]);
  const one = bank.slice(0, 1);
  assert.equal(pickQuestion({ bank: one, hostAsked: one, guestAsked: one, random }), one[0]);
});

test("6: in maths it is generated, and not one just asked", () => {
  const offered = [bank[0], bank[1], { text: "new" }];
  const question = pickQuestion({
    bank,
    hostAsked: [bank[0]],
    guestAsked: [bank[1]],
    generate: () => offered.shift(),
  });
  assert.equal(question.text, "new");
});

test("6: in maths it is not one carried from the earlier match either", () => {
  const offered = [bank[0], bank[1], { text: "new" }];
  const question = pickQuestion({
    bank,
    hostAsked: [],
    guestAsked: [],
    hostRecent: [bank[0]],
    guestRecent: [bank[1]],
    generate: () => offered.shift(),
  });
  assert.equal(question.text, "new");
});

test("6: asked only for a level score with answers, after time or questions, with both there", () => {
  const level = {
    reason: "time",
    hostScore: 2,
    guestScore: 2,
    hostAnswered: 3,
    guestAnswered: 2,
    hostGone: false,
    guestGone: false,
  };
  assert.equal(needsTiebreak(level), true);
  assert.equal(needsTiebreak({ ...level, reason: "questions" }), true);
  assert.equal(needsTiebreak({ ...level, reason: "idle" }), false);
  assert.equal(needsTiebreak({ ...level, guestScore: 3 }), false);
  assert.equal(needsTiebreak({ ...level, hostScore: 0, guestScore: 0, hostAnswered: 0, guestAnswered: 0 }), false);
  assert.equal(needsTiebreak({ ...level, hostScore: 0, guestScore: 0 }), true);
  assert.equal(needsTiebreak({ ...level, hostGone: true }), false);
  assert.equal(needsTiebreak({ ...level, guestGone: true }), false);
});

test("6: one attempt each, the first right answer wins, otherwise a draw", () => {
  const fresh = { tiebreakUsed: false, gone: false };
  const used = { tiebreakUsed: true, gone: false };
  assert.equal(mayAnswer(fresh), true);
  assert.equal(mayAnswer(used), false);
  assert.equal(mayAnswer({ tiebreakUsed: false, gone: true }), false);
  assert.equal(tiebreakResult({ host: fresh, guest: fresh }), "");
  assert.equal(tiebreakResult({ host: used, guest: fresh }), "");
  assert.equal(tiebreakResult({ host: used, guest: used }), "draw");
  assert.equal(tiebreakResult({ host: used, guest: used, rightSide: "guest" }), "guest");
});

test("6: seen by both wins over seen by one (G-06)", () => {
  const bank = [{ text: "a" }, { text: "b" }, { text: "c" }].map((item, index) => ({ ...item, id: index, correct: "1", options: ["1", "2"] }));
  const filler = Array.from({ length: 12 }, (_, index) => ({ text: "f" + index }));
  const hostAsked = [bank[0], bank[1], ...filler];
  const guestAsked = [bank[0], bank[2], ...filler];
  for (let turn = 0; turn < 20; turn += 1) {
    assert.equal(pickQuestion({ bank, hostAsked, guestAsked }).text, "a");
  }
});
