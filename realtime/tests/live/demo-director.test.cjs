"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { ALIASES, createDemoMatch } = require("../../live/demo-source.cjs");
const { BREAK_MS, RESULT_MS, createDirector } = require("../../live/director.cjs");
const { createClock } = require("./support/fakes.cjs");

const KEYS = {
  root: ["generation", "locale", "match", "nextInMs", "revision", "scene", "tick", "v"],
  match: ["difficulty", "id", "limitSec", "operations", "remainingMs", "rope", "sides", "winner"],
  side: ["alias", "bot", "question", "score"],
  question: ["answered", "isCorrect", "options", "seq", "text"],
};
const VIEW = { scene: "play", generation: 7, revision: 3, locale: "uz" };
const keys = (value) => Object.keys(value).sort();

function seeded(seed) {
  let state = seed;
  return () => {
    state = (Math.imul(state, 1664525) + 1013904223) >>> 0;
    return state / 2 ** 32;
  };
}

function solve(text) {
  const [, a, operation, b] = text.match(/^(\d+) ([-+x/]) (\d+) = \?$/);
  const left = Number(a);
  const right = Number(b);
  return { "+": left + right, "-": left - right, x: left * right, "/": left / right }[operation];
}

function checkSide(side, scene) {
  assert.deepEqual(keys(side), KEYS.side);
  assert.deepEqual(keys(side.alias), ["key", "n"]);
  assert.ok(ALIASES.includes(side.alias.key));
  assert.ok(Number.isInteger(side.alias.n) && side.alias.n >= 10 && side.alias.n <= 99);
  assert.equal(side.bot, true);
  assert.ok(Number.isInteger(side.score) && side.score >= 0);
  if (side.question === null) return;
  assert.equal(scene, "match");
  const { answered, isCorrect, options, picked, text } = side.question;
  assert.deepEqual(keys(side.question), answered ? KEYS.question.concat("picked").sort() : KEYS.question);
  if (answered) assert.equal(options[picked] === String(solve(text)), isCorrect);
  assert.ok(Number.isInteger(side.question.seq) && side.question.seq >= 1);
  assert.equal(new Set(side.question.options).size, 4);
  assert.ok(side.question.options.every((option) => /^\d+$/.test(option)));
  assert.ok(side.question.options.includes(String(solve(side.question.text))));
  assert.equal(typeof side.question.answered, "boolean");
  assert.equal(typeof side.question.isCorrect, side.question.answered ? "boolean" : "object");
}

function checkState(state) {
  assert.deepEqual(keys(state), KEYS.root);
  assert.deepEqual([state.v, state.generation, state.revision, state.locale], [1, 7, 3, "uz"]);
  assert.ok(Number.isInteger(state.tick) && state.tick >= 0 && state.tick < 2 ** 32);
  assert.equal(state.nextInMs !== null, state.scene === "result" || state.scene === "break");
  assert.equal(state.match !== null, state.scene === "match" || state.scene === "result");
  if (!state.match) return;
  const { match } = state;
  assert.deepEqual(keys(match), KEYS.match);
  assert.deepEqual(keys(match.rope), ["limit", "position"]);
  assert.ok(Number.isInteger(match.rope.position) && Math.abs(match.rope.position) <= match.rope.limit);
  assert.ok(match.operations.every((operation) => ["+", "-", "*", "/"].includes(operation)));
  assert.ok([1, 2, 3].includes(match.difficulty));
  assert.ok(Number.isInteger(match.remainingMs) && match.remainingMs >= 0 && match.remainingMs <= match.limitSec * 1000);
  assert.deepEqual(keys(match.sides), ["left", "right"]);
  assert.notEqual(match.sides.left.alias.key, match.sides.right.alias.key);
  checkSide(match.sides.left, state.scene);
  checkSide(match.sides.right, state.scene);
  assert.equal(match.winner === null, state.scene === "match");
  if (match.winner === null) return;
  const { left, right } = match.sides;
  const { position, limit } = match.rope;
  const byScore = left.score === right.score ? "draw" : left.score > right.score ? "left" : "right";
  assert.equal(match.winner, Math.abs(position) === limit ? (position < 0 ? "left" : "right") : byScore);
}

test("an hour of the demo keeps to the state format and runs match, result, break", () => {
  const clock = createClock();
  const random = seeded(11);
  const director = createDirector({ mono: clock.mono, createMatch: (options) => createDemoMatch({ ...options, random }) });
  const scenes = [];
  const ids = new Set();
  let since = clock.mono();
  for (let index = 0; index < 36000; index += 1) {
    const state = director.state(VIEW, clock.now());
    checkState(state);
    if (state.match) ids.add(state.match.id);
    if (state.scene !== scenes.at(-1)) {
      const lasted = clock.mono() - since;
      if (scenes.at(-1) === "result") assert.ok(Math.abs(lasted - RESULT_MS) <= 100);
      if (scenes.at(-1) === "break") assert.ok(Math.abs(lasted - BREAK_MS) <= 100);
      since = clock.mono();
      scenes.push(state.scene);
    }
    clock.pass(100);
  }
  scenes.forEach((scene, index) => assert.equal(scene, ["match", "result", "break"][index % 3]));
  assert.ok(ids.size > 40);
});

test("the rope follows the side that answers correctly", () => {
  const match = createDemoMatch({ index: 0, at: 0, random: seeded(3) });
  let before = match.view(0);
  for (let at = 0; at < 60000; at += 50) {
    match.advance(at);
    const after = match.view(at);
    const gained = { left: after.sides.left.score - before.sides.left.score, right: after.sides.right.score - before.sides.right.score };
    if (gained.left && !gained.right) assert.ok(after.rope.position < before.rope.position);
    if (gained.right && !gained.left) assert.ok(after.rope.position > before.rope.position);
    before = after;
  }
});

test("idle and end carry no match", () => {
  const clock = createClock();
  const director = createDirector({ mono: clock.mono, createMatch: createDemoMatch });
  ["idle", "end"].forEach((scene) => {
    const state = director.state({ ...VIEW, scene, locale: null }, clock.now());
    assert.deepEqual([state.scene, state.match, state.nextInMs, state.locale], [scene, null, null, "uz"]);
  });
});

test("a random source that never changes still deals a whole match", () => {
  [0, 0.5].forEach((value) => {
    const match = createDemoMatch({ index: 0, at: 0, random: () => value });
    match.advance(60000);
    assert.notEqual(match.finishedAt(), null);
  });
});

test("an answered question stays for a second before the next one", () => {
  const match = createDemoMatch({ index: 0, at: 0, random: seeded(5) });
  let answeredAt = null;
  let seen = 0;
  for (let at = 0; at < 60000 && match.finishedAt() === null; at += 10) {
    match.advance(at);
    const { question } = match.view(at).sides.left;
    if (question && question.answered && answeredAt === null) answeredAt = at;
    if (question && !question.answered && answeredAt !== null) {
      assert.ok(Math.abs(at - answeredAt - 1000) <= 10);
      answeredAt = null;
      seen += 1;
    }
  }
  assert.ok(seen > 5);
});
