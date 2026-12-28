"use strict";

const fs = require("node:fs");
const path = require("node:path");
const { loadShow } = require("../../../../realtime/live/show/index.cjs");

const SEED = "0123456789abcdef0123456789abcdef";
const POINTS = { sage: 5, counter: 0, steady: 3, watcher: 0, stubborn: 1, lucky: 1, swift: 0, hasty: 0 };
const CURSOR = { easy: 46, medium: 43 };
const TURNS = { opening: "opening", pair: "playing", question: "playing", answer: "playing", result: "break", table: "break", closing: "closing" };
const STEP_MS = 100;

const show = loadShow();

function turnsOf({ sceneAt, endsAt, plan }) {
  const turns = [];
  let number = 0;
  for (let at = 0; at < endsAt; at += STEP_MS) {
    const { scene, match } = sceneAt(at);
    number = match ? match.number : number;
    const isFinalResult = scene === "result" && number === plan.matches.length;
    const turn = isFinalResult ? "closing" : TURNS[scene];
    const last = turns.at(-1);
    if (!last || last[1] !== turn || last[2] !== number) turns.push([at, turn, number]);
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
