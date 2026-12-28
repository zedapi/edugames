"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { loadShow } = require("../../../live/show/index.cjs");
const { SIZES, createProgramme } = require("../../../live/show/programme.cjs");
const { KEYS, NO_POINTS, characters, measureProgrammes, seedOf, uzbek } = require("./support/measure.cjs");
const { named, walk } = require("./support/walk.cjs");

const FIXTURE = {
  plan: {
    version: "1-0123456789ab",
    format: "knockout4",
    rounds: 9,
    used: [10, 8],
    matches: [
      [90, "s", "sage", "swift", 21, 17],
      [230, "s", "steady", "hasty", 14, 0],
      [370, "f", "sage", "steady", 19, 18],
    ],
    champion: "sage",
    finalist: "steady",
    half: ["swift", "hasty"],
    final_second: 500,
    end_second: 576,
  },
};
const MINUTE = 60000;
const LONG = { groups: [12, 40000], knockout8: [4, 20000], knockout4: [0, 0] };
const PLACES = { groups: [5, 3, 1], knockout8: [5, 3, 1], knockout4: [3, 1, 0] };
const INPUT = { seed: seedOf(99), points: { ...NO_POINTS, lucky: 4 }, cursor: { easy: 46, medium: 43 }, locale: "uz", left: 45 * MINUTE };
const show = loadShow();
const sample = [45, 30, 15, 10].flatMap((minutes) => measureProgrammes({ show, minutes, seeds: 25, from: 500 }));

const shape = (value) =>
  value && typeof value === "object" && !Array.isArray(value)
    ? Object.keys(value).map((key) => [key, shape(value[key])])
    : Array.isArray(value)
      ? "list"
      : typeof value;
const types = (list) => list.map((part) => typeof part);

test("a programme follows the timeline of the contract without a gap", () => {
  sample.forEach(({ programme }) => {
    const scenes = walk(programme);
    const total = programme.plan.matches.length;
    const [after, long] = LONG[programme.format];
    const expected = [["opening", 90000]];
    let position = 2;
    for (let number = 1; number <= total; number += 1) {
      expected.push(["pair", 8000]);
      while (scenes[position].state.scene === "question") {
        const { state } = scenes[position];
        assert.equal(state.match.number, number);
        expected.push(["question", state.length], ["answer", 2500]);
        position += 2;
      }
      expected.push(["result", number === total ? 16000 : 8000]);
      if (number < total) expected.push(["table", 8000]);
      if (number === after) expected.push(["table", long]);
      position += number === after ? 4 : 3;
    }
    expected.push(["closing", 60000]);
    assert.deepEqual(scenes.map(({ state }) => [state.scene, state.length]), expected);
  });
});

test("the plan has the form of the fixture, stays under 2 KB and tells what the scenes show", () => {
  sample.forEach(({ programme }) => {
    const { plan } = programme;
    const scenes = walk(programme);
    assert.deepEqual(shape(plan), shape(FIXTURE.plan));
    plan.matches.forEach((match) => assert.deepEqual(types(match), types(FIXTURE.plan.matches[0])));
    assert.ok(Buffer.byteLength(JSON.stringify(plan)) <= 2048);
    assert.deepEqual(plan, JSON.parse(JSON.stringify(plan)));
    assert.equal(plan.version, show.version("uz"));
    assert.deepEqual([plan.format, plan.rounds], [programme.format, programme.rounds]);
    const results = named(scenes, "result");
    const starts = named(scenes, "question").filter(({ state }) => state.match.round === 1);
    assert.deepEqual(
      plan.matches,
      results.map(({ state }, index) => [
        Math.floor(starts[index].at / 1000),
        state.match.stage,
        state.left.key,
        state.right.key,
        state.left.score,
        state.right.score,
      ]),
    );
    const final = results.at(-1);
    const winner = final.state[final.state.winner].key;
    const { closing } = scenes.at(-1).state;
    assert.deepEqual([plan.champion, plan.finalist, plan.half], [closing.champion, closing.finalist, closing.half]);
    assert.equal(plan.champion, winner);
    assert.notEqual(plan.finalist, winner);
    assert.equal(plan.final_second, Math.ceil(final.at / 1000));
    assert.equal(plan.end_second, Math.ceil(programme.endsAt / 1000));
    const ready = named(scenes, "answer").filter(({ state }) => !state.question.text.endsWith("= ?"));
    const easy = new Set(uzbek.easy.map(({ id }) => id));
    const used = ready.filter(({ state }) => easy.has(state.question.id)).length;
    assert.deepEqual(plan.used, [used, ready.length - used]);
  });
});

test("a cue stands at the first question, at every answer and at every victory", () => {
  let drawn = 0;
  sample.forEach(({ programme }) => {
    const expected = walk(programme).flatMap(({ at, state }) => {
      if (state.scene === "question" && state.match.round === 1) return [{ at, name: "start" }];
      if (state.scene === "answer") return [{ at, name: state.left.right || state.right.right ? "right" : "wrong" }];
      if (state.winner === "draw") drawn += 1;
      return state.scene === "result" && state.winner !== "draw" ? [{ at, name: "winner" }] : [];
    });
    assert.deepEqual(programme.cues, expected);
  });
  assert.ok(drawn > 0);
});

test("the month in the closing has this show added and the highest first", () => {
  sample.forEach(({ programme }, index) => {
    const seed = 500 + (index % 25);
    const { closing } = programme.sceneAt(Infinity);
    const [first, second, third] = PLACES[programme.format];
    const expected = Object.fromEntries(KEYS.map((key, place) => [key, (seed * (place + 3)) % 9]));
    expected[closing.champion] += first;
    expected[closing.finalist] += second;
    closing.half.forEach((key) => (expected[key] += third));
    assert.equal(new Set([closing.champion, closing.finalist, ...closing.half]).size, 4);
    assert.deepEqual(Object.fromEntries(closing.month.map(({ key, points }) => [key, points])), expected);
    assert.ok(closing.month.every(({ points }, place) => place === 0 || points <= closing.month[place - 1].points));
  });
});

function events(programme) {
  return { ...programme, sceneAt: undefined, scenes: walk(programme) };
}

test("the same input gives the same programme event by event, also from a fresh start", () => {
  const first = events(show.programme(INPUT));
  assert.deepEqual(events(show.programme(structuredClone(INPUT))), first);
  assert.deepEqual(events(loadShow().programme(INPUT)), first);
});

test("seed, points, place, language and time left each give another programme", () => {
  const first = JSON.stringify(events(show.programme(INPUT)));
  [
    { seed: seedOf(100) },
    { points: { ...INPUT.points, lucky: 5 } },
    { cursor: { easy: 47, medium: 43 } },
    { cursor: { easy: 46, medium: 44 } },
    { locale: "ru" },
    { left: 30 * MINUTE },
  ].forEach((change) => assert.notEqual(JSON.stringify(events(show.programme({ ...INPUT, ...change }))), first, JSON.stringify(change)));
});

const forced = (left, answer) =>
  createProgramme({ version: "1-0123456789ab", characters, questions: uzbek, ...INPUT, points: NO_POINTS, left, answer });
const slowAndWrong = (_, question) => ({ thinking: 6000, pick: (question.correct + 1) % question.options.length });

test("the slowest answers and nothing but draws make the format smaller and cut no match", () => {
  const formats = [45, 30, 15, 10, 8].map((minutes) => {
    const programme = forced(minutes * MINUTE, slowAndWrong);
    if (programme.format === "none") return "none";
    assert.ok(programme.endsAt + 30000 <= minutes * MINUTE);
    const played = named(walk(programme), "result").map(({ state }) => state);
    played.forEach(({ match, winner }) => {
      const group = match.stage === "a" || match.stage === "b";
      assert.equal(match.round, group ? programme.rounds : programme.rounds + 5);
      assert.equal(match.extra, !group);
      assert.equal(winner === "draw", group);
    });
    assert.ok(programme.plan.champion);
    return programme.format + programme.rounds;
  });
  assert.deepEqual(formats, ["knockout815", "knockout811", "knockout411", "none", "none"]);
});

test("a programme is taken as soon as it fits with half a minute to spare and never before", () => {
  const { endsAt, format, rounds } = show.programme(INPUT);
  assert.deepEqual([format, rounds], SIZES[0]);
  const exact = show.programme({ ...INPUT, left: endsAt + 30000 });
  assert.equal(exact.endsAt, endsAt);
  const short = show.programme({ ...INPUT, left: endsAt + 29999 });
  assert.notEqual(short.format + short.rounds, format + rounds);
  assert.ok(short.endsAt + 30000 <= endsAt + 29999);
});

test("too little time shortens the opening and the closing in proportion", () => {
  [
    [8 * MINUTE, [90000, 60000]],
    [150000, [90000, 60000]],
    [100000, [60000, 40000]],
    [10001, [6001, 4000]],
    [0, [0, 0]],
    [-5000, [0, 0]],
  ].forEach(([left, lengths]) => {
    const programme = show.programme({ ...INPUT, left });
    assert.deepEqual([programme.format, programme.endsAt], ["none", lengths[0] + lengths[1]]);
    assert.equal(programme.sceneAt(Infinity).scene, "closing");
    assert.equal(programme.sceneAt(Infinity).length, lengths[1]);
    if (lengths[0]) assert.deepEqual([programme.sceneAt(0).scene, programme.sceneAt(0).length], ["opening", lengths[0]]);
    assert.deepEqual([programme.plan.champion, programme.plan.matches, programme.plan.final_second], [null, [], null]);
    assert.deepEqual(programme.sceneAt(Infinity).closing.month[0], { key: "lucky", points: 4 });
  });
});

test("a programme is ready in less than 300 ms and a scene in less than 0.2 ms", () => {
  const started = performance.now();
  const programme = show.programme({ ...INPUT, left: 9 * MINUTE });
  assert.ok(performance.now() - started < 300);
  const long = show.programme(INPUT);
  const asked = performance.now();
  for (let index = 0; index < 20000; index += 1) long.sceneAt((index * long.endsAt) / 20000);
  assert.ok((performance.now() - asked) / 20000 < 0.2);
  assert.ok(programme.endsAt > 0);
});
