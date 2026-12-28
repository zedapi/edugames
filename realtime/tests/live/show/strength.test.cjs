"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { loadShow } = require("../../../live/show/index.cjs");
const { KEYS, PAIRS, at, characters, mean, measurePair, measureProgrammes } = require("./support/measure.cjs");
const { named, walk } = require("./support/walk.cjs");

const PAIR_SEEDS = 1500;
const PROGRAMME_SEEDS = 1000;

test("every pair of characters stays an open match in every mix of questions", () => {
  const results = PAIRS.map((players) => ({ name: players.map(({ key }) => key).join("-"), ...measurePair(players, PAIR_SEEDS) }));
  results.forEach(({ name, shares }) => {
    Object.entries(shares).forEach(([mix, share]) => assert.ok(share >= 0.2 && share <= 0.78, name + " " + mix + " " + share));
  });
  assert.ok(mean(results.map(({ draws }) => draws)) <= 0.1);
  assert.ok(mean(results.map(({ open }) => open)) >= 0.35);
  const longest = at(results.flatMap(({ lengths }) => lengths), 0.95);
  assert.ok(longest <= 160, String(longest));
});

test("neither side of a match has an advantage", () => {
  characters.forEach((character) => {
    const share = mean(Object.values(measurePair([character, character], PAIR_SEEDS).shares));
    assert.ok(share >= 0.47 && share <= 0.53, character.key + " " + share);
  });
});

const show = loadShow();

for (const [minutes, formats] of [
  [45, ["groups"]],
  [30, ["knockout8"]],
  [15, ["knockout4"]],
  [10, ["knockout4"]],
]) {
  test(minutes + " minutes hold a whole programme with a champion and no question twice", () => {
    const champions = Object.fromEntries(KEYS.map((key) => [key, 0]));
    measureProgrammes({ show, minutes, seeds: PROGRAMME_SEEDS }).forEach(({ left, programme }) => {
      assert.ok(formats.includes(programme.format), programme.format);
      assert.ok(programme.endsAt + 30000 <= left);
      champions[programme.plan.champion] += 1;
      const asked = named(walk(programme), "answer").map(({ state }) => state.question);
      assert.equal(new Set(asked.map(({ id }) => id)).size, asked.length);
      assert.equal(new Set(asked.map(({ text, options }) => text + options.toSorted().join("|"))).size, asked.length);
    });
    if (minutes !== 45) return;
    KEYS.forEach((key) => {
      const share = champions[key] / PROGRAMME_SEEDS;
      assert.ok(share >= 0.03 && share <= 0.3, key + " " + share);
    });
  });
}

test("five minutes hold the opening and the closing without a champion or points", () => {
  measureProgrammes({ show, minutes: 5, seeds: 20 }).forEach(({ programme }) => {
    const { version, ...plan } = programme.plan;
    assert.equal(version, show.version("uz"));
    assert.deepEqual(plan, {
      format: "none",
      rounds: 0,
      used: [0, 0],
      matches: [],
      champion: null,
      finalist: null,
      half: [],
      final_second: null,
      end_second: 150,
    });
    assert.deepEqual(programme.cues, []);
    assert.deepEqual(walk(programme).map(({ state }) => [state.scene, state.length]), [
      ["opening", 90000],
      ["closing", 60000],
    ]);
  });
});
