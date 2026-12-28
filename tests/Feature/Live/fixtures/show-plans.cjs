"use strict";

const fs = require("node:fs");
const path = require("node:path");
const { loadShow } = require("../../../../realtime/live/show/index.cjs");

const SEED = "0123456789abcdef0123456789abcdef";
const POINTS = { sage: 5, counter: 0, steady: 3, watcher: 0, stubborn: 1, lucky: 1, swift: 0, hasty: 0 };
const CURSOR = { easy: 46, medium: 43 };
const TURNS = { opening: "opening", pair: "playing", question: "playing", answer: "playing", result: "break", table: "break", closing: "closing" };
const STEP_MS = 1000;

const show = loadShow();

function turnsOf({ sceneAt, endsAt, plan }) {
  const turns = [];
  let number = 0;
  const turnAt = (at) => {
    const { scene, match } = sceneAt(at);
    const isFinalResult = scene === "result" && match.number === plan.matches.length;
    return [isFinalResult ? "closing" : TURNS[scene], match ? match.number : number];
  };
  const isLast = ([turn, count]) => turns.length > 0 && turns.at(-1)[1] === turn && turns.at(-1)[2] === count;
  for (let at = 0; at < endsAt; at += STEP_MS) {
    const turn = turnAt(at);
    if (isLast(turn)) continue;
    let from = at;
    while (from > 0 && !isLast(turnAt(from - 1))) from -= 1;
    turns.push([from, ...turn]);
    number = turn[1];
  }
  return turns;
}

const plans = [
  [45, "uz"],
  [30, "uz"],
  [15, "uz"],
  [45, "de"],
  [5, "uz"],
].map(([minutes, locale]) => {
  const programme = show.programme({ seed: SEED, points: POINTS, cursor: CURSOR, locale, left: minutes * 60000 });
  return { minutes, locale, plan: programme.plan, turns: turnsOf(programme) };
});

const lines = plans.map((plan) => "  " + JSON.stringify(plan)).join(",\n");
fs.writeFileSync(path.join(__dirname, "show-plans.json"), "[\n" + lines + "\n]\n");
