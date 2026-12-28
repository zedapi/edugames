"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { loadShow } = require("../../../live/show/index.cjs");
const { KEYS, NO_POINTS, measureProgrammes } = require("./support/measure.cjs");
const { named, readingOf, walk } = require("./support/walk.cjs");

const FIELDS = {
  root: ["closing", "left", "length", "match", "moment", "question", "right", "scene", "table", "winner"],
  match: ["extra", "number", "of", "round", "rounds", "stage"],
  side: ["answered", "faster", "gained", "key", "pick", "right", "score", "thinking"],
  question: ["correct", "id", "options", "reading", "readingMs", "text"],
  table: ["games", "groups", "next"],
  row: ["difference", "drawn", "key", "played", "points", "through", "won"],
  game: ["left", "right", "scores", "stage", "winner"],
  closing: ["champion", "finalist", "half", "month"],
};
const FILLED = {
  opening: ["table"],
  pair: ["left", "match", "right"],
  question: ["left", "match", "question", "right"],
  answer: ["left", "match", "question", "right"],
  result: ["left", "match", "right", "winner"],
  table: ["table"],
  closing: ["closing"],
};
const keys = (value) => Object.keys(value).sort();
const show = loadShow();
const programmes = [45, 30, 15].flatMap((minutes) => measureProgrammes({ show, minutes, seeds: 4, from: 40 }).map(({ programme }) => programme));

function checkSide(side, state) {
  assert.deepEqual(keys(side), FIELDS.side);
  assert.ok(KEYS.includes(side.key));
  assert.ok(Number.isInteger(side.score) && side.score >= 0);
  const shown = state.scene === "answer";
  if (!shown) assert.deepEqual([side.pick, side.right, side.gained, side.faster], [null, null, 0, false]);
  if (state.scene !== "question" && !shown) assert.deepEqual([side.thinking, side.answered], [false, false]);
  if (state.question?.reading) assert.deepEqual([side.thinking, side.answered], [false, false]);
  if (state.scene === "question" && !state.question.reading) assert.equal(side.thinking, !side.answered);
  if (!shown) return;
  assert.deepEqual([side.thinking, side.answered], [false, true]);
  assert.ok(side.pick in state.question.options);
  assert.equal(side.right, side.pick === state.question.correct);
  assert.equal(side.gained, side.right ? 2 + Number(side.faster) : 0);
}

function checkState(state) {
  assert.deepEqual(keys(state), FIELDS.root);
  assert.ok(Number.isInteger(state.moment) && state.moment >= 0 && state.moment <= state.length);
  assert.deepEqual(keys(state).filter((key) => !["scene", "moment", "length"].includes(key) && state[key] !== null), FILLED[state.scene]);
  assert.deepEqual(state, JSON.parse(JSON.stringify(state)));
  if (state.match) {
    assert.deepEqual(keys(state.match), FIELDS.match);
    assert.ok(state.match.number >= 1 && state.match.number <= state.match.of);
    assert.equal(state.match.extra, state.match.round > state.match.rounds);
    assert.notEqual(state.left.key, state.right.key);
    checkSide(state.left, state);
    checkSide(state.right, state);
  }
  if (state.question) {
    assert.deepEqual(keys(state.question), FIELDS.question);
    assert.ok([3, 4].includes(state.question.options.length));
    assert.equal(state.question.correct === null, state.scene === "question");
    assert.equal(state.question.readingMs, readingOf(state.question));
    if (state.scene === "answer") assert.ok(!state.question.reading && !(state.left.faster && state.right.faster));
  }
  if (state.table) {
    assert.deepEqual(keys(state.table), FIELDS.table);
    state.table.groups.forEach(({ name, rows }, index) => {
      assert.equal(name, "ab"[index]);
      assert.equal(rows.length, 4);
      rows.forEach((row) => assert.deepEqual(keys(row), FIELDS.row));
    });
    state.table.games.forEach((game) => {
      assert.deepEqual(keys(game), FIELDS.game);
      assert.equal(game.scores === null, game.winner === null);
    });
    assert.deepEqual(keys(state.table.next), ["left", "right", "stage"]);
  }
  if (state.closing) assert.deepEqual(keys(state.closing), FIELDS.closing);
}

test("every tenth of a second of a programme keeps to the form of the stage state", () => {
  programmes.forEach((programme) => {
    for (let at = 0; at <= programme.endsAt; at += 100) checkState(programme.sceneAt(at));
  });
});

test("nobody answers while the question is read and an answer does not tell which one it is", () => {
  let singles = 0;
  programmes.forEach((programme) => {
    named(walk(programme), "question").forEach(({ at, state }) => {
      const reading = readingOf(state.question);
      const last = programme.sceneAt(at + reading - 1);
      assert.equal(state.question.readingMs, reading);
      assert.deepEqual([last.question.reading, last.left.answered, last.right.answered], [true, false, false]);
      assert.equal(programme.sceneAt(at + reading).question.reading, false);
      assert.ok(state.length >= reading + 600 && state.length <= reading + 6000);
      const waiting = programme.sceneAt(at + state.length - 1);
      const answered = [waiting.left.answered, waiting.right.answered].filter(Boolean).length;
      assert.ok(answered < 2);
      singles += answered;
      const { moment, question, left, right, ...rest } = waiting;
      assert.deepEqual({ ...rest, question: { ...question, reading: true } }, { ...rest, question: state.question });
      assert.deepEqual(
        [left, right].map((side) => ({ ...side, thinking: false, answered: false })),
        [state.left, state.right],
      );
      assert.equal(moment, state.length - 1);
    });
  });
  assert.ok(singles > 0);
});

test("the scores change in the answer and nowhere else", () => {
  programmes.forEach((programme) => {
    let scores = [0, 0];
    walk(programme).forEach(({ state }) => {
      if (!state.match) return;
      const now = [state.left.score, state.right.score];
      if (state.scene === "pair") scores = [0, 0];
      if (state.scene === "answer") scores = scores.map((score, side) => score + [state.left, state.right][side].gained);
      assert.deepEqual(now, scores);
      const winner = now[0] === now[1] ? null : now[0] > now[1] ? "left" : "right";
      if (state.scene === "result" && winner) assert.equal(state.winner, winner);
      if (state.scene === "result" && !winner) assert.equal(state.winner === "draw", "ab".includes(state.match.stage));
    });
  });
});

test("a table shows the matches so far, the next pair and nothing of what is to come", () => {
  programmes.forEach((programme) => {
    const { matches } = programme.plan;
    const scenes = walk(programme);
    scenes.forEach(({ state }, index) => {
      if (!state.table) return;
      const played = named(scenes.slice(0, index), "result").length;
      const [, stage, left, right] = matches[played];
      assert.deepEqual(state.table.next, { left, right, stage });
      assert.equal(
        state.table.groups.flatMap(({ rows }) => rows).reduce((sum, row) => sum + row.played, 0),
        2 * matches.slice(0, played).filter(([, name]) => "ab".includes(name)).length,
      );
      const done = matches.slice(0, played).filter(([, name]) => !"ab".includes(name));
      assert.deepEqual(
        state.table.games.filter(({ scores }) => scores).map((game) => [game.stage, game.left, game.right, ...game.scores]),
        done.map(([, ...match]) => match),
      );
      const open = state.table.games.filter(({ scores }) => !scores).map((game) => game.stage).join("");
      const groups = programme.format === "groups";
      const names = {
        groups: { 12: "ss", 13: "s", 14: "f" },
        knockout8: ["qqqq", "qqq", "qqs", "qs", "ss", "s", "f"],
        knockout4: ["ss", "s", "f"],
      };
      assert.equal(open, names[programme.format][played] || (groups ? "" : null));
    });
  });
});

test("any moment has a scene, before the beginning and after the end too", () => {
  const [programme] = programmes;
  assert.deepEqual(programme.sceneAt(-1), programme.sceneAt(0));
  assert.deepEqual(programme.sceneAt(NaN), programme.sceneAt(0));
  assert.deepEqual(programme.sceneAt(12.7), programme.sceneAt(12));
  const end = programme.sceneAt(programme.endsAt);
  assert.deepEqual([end.scene, end.moment, end.length], ["closing", 60000, 60000]);
  assert.deepEqual(programme.sceneAt(programme.endsAt + 1), end);
  assert.deepEqual(programme.sceneAt(Infinity), end);
});

test("a scene that was changed by its reader does not spoil the next one", () => {
  const [programme] = programmes;
  walk(programme).forEach(({ at, state }) => {
    const before = structuredClone(state);
    state.table?.groups.forEach(({ rows }) => rows.pop());
    state.table?.games.forEach(({ scores }) => scores?.pop());
    state.question?.options.pop();
    state.closing?.half.pop();
    state.closing?.month.pop();
    assert.deepEqual(programme.sceneAt(at), before);
  });
});

test("the farewell is a closing scene without a champion or new points", () => {
  const farewell = show.farewell({ locale: "uz", points: { ...NO_POINTS, swift: 6, sage: 2 } });
  checkState(farewell);
  assert.equal(farewell.scene, "closing");
  assert.deepEqual([farewell.closing.champion, farewell.closing.finalist, farewell.closing.half], [null, null, []]);
  assert.deepEqual(farewell.closing.month.slice(0, 3), [
    { key: "swift", points: 6 },
    { key: "sage", points: 2 },
    { key: "counter", points: 0 },
  ]);
  assert.equal(farewell.closing.month.length, 8);
});
