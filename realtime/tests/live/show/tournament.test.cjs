"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { standings, playTournament, tableAfter } = require("../../../live/show/tournament.cjs");
const { answerQuestion } = require("../../../live/show/bots.cjs");
const { KEYS, NO_POINTS, characters, seedOf, uzbek } = require("./support/measure.cjs");

const game = (left, right, ...scores) => ({ left, right, scores });
const order = (rows) => rows.map(({ key }) => key);
const RANKS = ["swift", "hasty", "steady", "sage"];

function play(format, seed, points = NO_POINTS, answer = answerQuestion) {
  return playTournament({
    format,
    rounds: 11,
    seed: seedOf(seed),
    points,
    cursor: { easy: 0, medium: 0 },
    characters,
    questions: uzbek,
    answer,
  });
}

test("a table counts wins, draws, points and the difference", () => {
  const rows = standings(["sage", "steady", "swift", "hasty"], [game("sage", "steady", 20, 14), game("swift", "sage", 9, 9)], RANKS);
  assert.deepEqual(rows[0], { key: "sage", played: 2, won: 1, drawn: 1, difference: 6, points: 4, total: 29 });
  assert.deepEqual(rows[1], { key: "swift", played: 1, won: 0, drawn: 1, difference: 0, points: 1, total: 9 });
  assert.deepEqual(order(rows), ["sage", "swift", "hasty", "steady"]);
});

test("equal points are settled by the difference, then the sum of scores, then the seed", () => {
  const keys = ["sage", "steady", "swift", "hasty"];
  const byDifference = [game("sage", "hasty", 12, 10), game("steady", "swift", 20, 10)];
  assert.deepEqual(order(standings(keys, byDifference, RANKS)), ["steady", "sage", "hasty", "swift"]);
  const bySum = [game("sage", "hasty", 22, 20), game("steady", "swift", 12, 10)];
  assert.deepEqual(order(standings(keys, bySum, RANKS)), ["sage", "steady", "hasty", "swift"]);
  const bySeed = [game("sage", "hasty", 12, 10), game("steady", "swift", 12, 10)];
  assert.deepEqual(order(standings(keys, bySeed, RANKS)), ["steady", "sage", "swift", "hasty"]);
  assert.deepEqual(order(standings(keys, bySeed, RANKS.toReversed())), ["sage", "steady", "hasty", "swift"]);
});

test("three equal ones in a circle are settled by the seed alone", () => {
  const circle = [
    game("sage", "steady", 15, 10),
    game("steady", "swift", 15, 10),
    game("swift", "sage", 15, 10),
    game("sage", "hasty", 20, 8),
    game("steady", "hasty", 20, 8),
    game("swift", "hasty", 20, 8),
  ];
  const rows = standings(["sage", "steady", "swift", "hasty"], circle, RANKS);
  assert.deepEqual(rows.slice(0, 3).map(({ points, difference, total }) => [points, difference, total]), [
    [6, 12, 45],
    [6, 12, 45],
    [6, 12, 45],
  ]);
  assert.deepEqual(order(rows), ["swift", "steady", "sage", "hasty"]);
  assert.deepEqual(order(standings(["swift", "steady", "sage", "hasty"], circle, RANKS.toReversed())), ["sage", "steady", "swift", "hasty"]);
});

test("the two strongest never stand in one group or one half", () => {
  const apart = (one, other) => {
    const places = ["sage", "counter"].map((key) => [one, other].findIndex((keys) => keys.includes(key)));
    assert.deepEqual(places.toSorted(), [0, 1]);
  };
  const pairOf = ({ left, right }) => [left, right];
  for (let seed = 1; seed <= 150; seed += 1) {
    const { groups } = play("groups", seed);
    assert.deepEqual(groups.map((keys) => keys.length), [4, 4]);
    assert.equal(new Set(groups.flat()).size, 8);
    apart(...groups);
    const quarters = play("knockout8", seed).matches.slice(0, 4).map(pairOf);
    apart(quarters.slice(0, 2).flat(), quarters.slice(2).flat());
    const four = play("knockout4", seed, { ...NO_POINTS, sage: 9, counter: 8 }).matches.slice(0, 2).map(pairOf);
    apart(...four);
  }
});

test("everybody meets everybody in the group and the first of one group meets the second of the other", () => {
  for (let seed = 1; seed <= 40; seed += 1) {
    const tournament = play("groups", seed);
    const { groups, matches } = tournament;
    ["a", "b"].forEach((name, index) => {
      const own = matches.filter(({ stage }) => stage === name);
      assert.equal(new Set(own.map(({ left, right }) => [left, right].sort().join())).size, 6);
      assert.ok(own.every(({ left, right }) => groups[index].includes(left) && groups[index].includes(right)));
    });
    assert.deepEqual(matches.map(({ stage }) => stage).join(""), "ab".repeat(6) + "ssf");
    matches.slice(1, 12).forEach((match, index) => {
      const before = [matches[index].left, matches[index].right];
      assert.ok(!before.includes(match.left) && !before.includes(match.right));
    });
    const { groups: tables, games } = tableAfter(tournament, 12);
    const [a, b] = tables.map(({ rows }) => rows.map(({ key }) => key));
    assert.deepEqual(
      games.map(({ left, right, scores }) => [[left, right].sort().join(), scores]),
      [
        [[a[0], b[1]].sort().join(), null],
        [[b[0], a[1]].sort().join(), null],
      ],
    );
    assert.ok(tables.every(({ rows }) => rows.map(({ through }) => through).join() === "true,true,false,false"));
    const early = [0, 1, 10, 11].map((count) => tableAfter(tournament, count).groups.map(({ rows }) => rows.filter(({ through }) => through).length));
    assert.deepEqual(early, [[0, 0], [0, 0], [0, 0], [2, 0]]);
  }
});

test("four with the most points of the month play the small knockout, equal ones by the seed", () => {
  const points = { ...NO_POINTS, hasty: 7, lucky: 5, watcher: 3 };
  const fourth = new Set();
  for (let seed = 1; seed <= 60; seed += 1) {
    const keys = play("knockout4", seed, points).matches.slice(0, 2).flatMap(({ left, right }) => [left, right]);
    assert.ok(["hasty", "lucky", "watcher"].every((key) => keys.includes(key)));
    fourth.add(keys.find((key) => !points[key]));
  }
  assert.deepEqual(Array.from(fourth).sort(), KEYS.filter((key) => !points[key]).sort());
});

test("each match has a stream of its own, so a change in one does not move the others", () => {
  const course = ({ rounds }) => rounds.map(({ question, answers }) => [question.difficulty, ...answers.map(({ thinking, right }) => [thinking, right])]);
  const usual = play("groups", 8).matches.slice(0, 12).map(course);
  let asked = 0;
  const restless = (player, question, situation, random) => {
    asked += 1;
    if (asked <= 10) random.next();
    return answerQuestion(player, question, situation, random);
  };
  const changed = play("groups", 8, NO_POINTS, restless).matches.slice(0, 12).map(course);
  assert.notDeepEqual(changed[0], usual[0]);
  assert.deepEqual(changed.slice(1), usual.slice(1));
  assert.equal(new Set(usual.map((rounds) => rounds.map(([difficulty]) => difficulty).join())).size, 12);
});
