"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");

const load = () => import("../../live/stage/state.js");

const example = () => ({
  v: 1,
  generation: 7,
  tick: 1234567890,
  revision: 3,
  scene: "match",
  locale: "uz",
  match: {
    id: "m-4f2a",
    operations: ["+", "-"],
    difficulty: 1,
    limitSec: 60,
    remainingMs: 41200,
    rope: { position: -100, limit: 300 },
    sides: {
      left: {
        alias: { key: "fox", n: 12 },
        bot: true,
        score: 7,
        question: { seq: 8, text: "7 + 5 = ?", options: ["11", "12", "13", "14"], answered: false, isCorrect: null },
      },
      right: { alias: { key: "owl", n: 47 }, bot: true, score: 6, question: null },
    },
    winner: null,
  },
  nextInMs: null,
});

const change = (edit) => {
  const state = example();
  edit(state);
  return state;
};

const question = (state) => state.match.sides.left.question;

const answered = (state) => Object.assign(question(state), { answered: true, isCorrect: false });

const BROKEN = {
  "another format version": (s) => { s.v = 2; },
  "no version": (s) => { delete s.v; },
  "a generation above 16 bits": (s) => { s.generation = 65536; },
  "a generation as text": (s) => { s.generation = "7"; },
  "no tick": (s) => { delete s.tick; },
  "a tick as text": (s) => { s.tick = "1234567890"; },
  "a tick above 32 bits": (s) => { s.tick = 4294967296; },
  "a fractional tick": (s) => { s.tick = 1.5; },
  "no revision": (s) => { delete s.revision; },
  "a negative revision": (s) => { s.revision = -1; },
  "an unknown scene": (s) => { s.scene = "lobby"; },
  "an inherited name as scene": (s) => { s.scene = "constructor"; },
  "an unsupported locale": (s) => { s.locale = "fr"; },
  "an inherited name as locale": (s) => { s.locale = "toString"; },
  "no match in the match scene": (s) => { s.match = null; },
  "a match in the break scene": (s) => { s.scene = "break"; s.nextInMs = 5000; },
  "a countdown in the match scene": (s) => { s.nextInMs = 5000; },
  "no countdown in the result scene": (s) => { s.scene = "result"; s.match.winner = "left"; },
  "a negative countdown": (s) => { s.scene = "result"; s.match.winner = "left"; s.nextInMs = -1; },
  "no winner in the result scene": (s) => { s.scene = "result"; s.nextInMs = 5000; },
  "an unknown winner": (s) => { s.scene = "result"; s.nextInMs = 5000; s.match.winner = "fox"; },
  "a winner before the result": (s) => { s.match.winner = "left"; },
  "an empty match id": (s) => { s.match.id = ""; },
  "no operations": (s) => { s.match.operations = []; },
  "an unknown operation": (s) => { s.match.operations = ["%"]; },
  "a repeated operation": (s) => { s.match.operations = ["+", "+"]; },
  "an unknown difficulty": (s) => { s.match.difficulty = 4; },
  "a zero time limit": (s) => { s.match.limitSec = 0; },
  "negative remaining time": (s) => { s.match.remainingMs = -1; },
  "no remaining time": (s) => { s.match.remainingMs = null; },
  "no rope": (s) => { delete s.match.rope; },
  "a rope past its limit": (s) => { s.match.rope.position = 301; },
  "a rope without a limit": (s) => { s.match.rope.limit = 0; },
  "one side missing": (s) => { delete s.match.sides.right; },
  "an unknown alias key": (s) => { s.match.sides.left.alias.key = "dragon"; },
  "an inherited name as alias key": (s) => { s.match.sides.left.alias.key = "constructor"; },
  "an alias number below ten": (s) => { s.match.sides.left.alias.n = 9; },
  "an alias number above 99": (s) => { s.match.sides.left.alias.n = 100; },
  "a bot mark that is not a boolean": (s) => { s.match.sides.left.bot = 1; },
  "no bot mark": (s) => { delete s.match.sides.right.bot; },
  "a negative score": (s) => { s.match.sides.left.score = -1; },
  "a score as text": (s) => { s.match.sides.left.score = "7"; },
  "no question field": (s) => { delete s.match.sides.right.question; },
  "letters in a question": (s) => { question(s).text = "Ali + 5 = ?"; },
  "an empty question": (s) => { question(s).text = ""; },
  "two options": (s) => { question(s).options = ["1", "2"]; },
  "five options": (s) => { question(s).options = ["1", "2", "3", "4", "5"]; },
  "an option as a number": (s) => { question(s).options = [11, 12, 13, 14]; },
  "a word as an option": (s) => { question(s).options = ["salom", "12", "13", "14"]; },
  "an answered question without a verdict": (s) => { question(s).answered = true; },
  "a verdict before the answer": (s) => { question(s).isCorrect = true; },
  "a chosen option before the answer": (s) => { question(s).picked = 1; },
  "a chosen option past the last one": (s) => { answered(s).picked = 4; },
  "a chosen option past the last of three": (s) => { answered(s).options = ["<", "=", ">"]; question(s).picked = 3; },
  "a chosen option below zero": (s) => { answered(s).picked = -1; },
  "a fractional chosen option": (s) => { answered(s).picked = 1.5; },
  "a chosen option as text": (s) => { answered(s).picked = "1"; },
  "an empty chosen option": (s) => { answered(s).picked = null; },
};

test("the contract example is accepted", async () => {
  const { isValidState } = await load();
  assert.equal(isValidState(example()), true);
});

for (const [name, edit] of Object.entries(BROKEN)) {
  test(`refused: ${name}`, async () => {
    const { isValidState } = await load();
    assert.equal(isValidState(change(edit)), false);
  });
}

test("refused: an answer that is not an object", async () => {
  const { isValidState } = await load();
  for (const value of [null, undefined, 1, "match", [], [example()]]) {
    assert.equal(isValidState(value), false);
  }
});

test("the other scenes are accepted in the shape the contract gives them", async () => {
  const { isValidState } = await load();
  const quiet = { match: null, nextInMs: null };
  assert.equal(isValidState({ ...example(), ...quiet, scene: "idle" }), true);
  assert.equal(isValidState({ ...example(), ...quiet, scene: "end" }), true);
  assert.equal(isValidState({ ...example(), ...quiet, scene: "break", nextInMs: 0 }), true);
  for (const winner of ["left", "right", "draw"]) {
    assert.equal(isValidState(change((s) => { s.scene = "result"; s.nextInMs = 8000; s.match.winner = winner; })), true);
  }
});

test("an answered question is accepted with every option as the chosen one, and without one", async () => {
  const { isValidState } = await load();
  assert.equal(isValidState(change((s) => { answered(s); })), true);
  for (const picked of [0, 1, 2, 3]) {
    assert.equal(isValidState(change((s) => { answered(s).picked = picked; })), true);
  }
});

test("an unknown field does not refuse the state", async () => {
  const { isValidState } = await load();
  assert.equal(isValidState(change((s) => { s.extra = 1; s.match.note = "x"; s.match.sides.left.name = "x"; })), true);
});

test("a comparison question with its three signs is accepted", async () => {
  const { isValidState } = await load();
  assert.equal(isValidState(change((s) => {
    s.match.operations = ["compare"];
    question(s).text = "45 ? 45";
    question(s).options = ["<", "=", ">"];
  })), true);
});

test("a late answer is stale, a clock that wrapped or was set back is not", async () => {
  const { isStale } = await load();
  const at = (order, tick, generation = 7) => ({ order, state: { tick, generation } });
  assert.equal(isStale(at(1, 100), null), false);
  assert.equal(isStale(at(2, 200), at(1, 100)), false);
  assert.equal(isStale(at(1, 200), at(2, 100)), true);
  assert.equal(isStale(at(3, 900), at(2, 1000)), true);
  assert.equal(isStale(at(3, 5), at(2, 4294967290)), false);
  assert.equal(isStale(at(3, 4294967290), at(2, 5)), true);
  assert.equal(isStale(at(3, 1000), at(2, 3601000)), false);
  assert.equal(isStale(at(3, 900, 8), at(2, 1000, 7)), false);
});

test("the clock counts a started second as whole", async () => {
  const { formatClock } = await load();
  assert.deepEqual([0, 1, 1000, 41200, 60000, 600000].map(formatClock), ["0:00", "0:01", "0:01", "0:42", "1:00", "10:00"]);
});

test("a question is written with mathematical signs", async () => {
  const { formatQuestion } = await load();
  assert.equal(formatQuestion("999 x 9 = ?"), "999 × 9 = ?");
  assert.equal(formatQuestion("864 / 4 = ?"), "864 ÷ 4 = ?");
  assert.equal(formatQuestion("9 - 4 = ?"), "9 − 4 = ?");
});
