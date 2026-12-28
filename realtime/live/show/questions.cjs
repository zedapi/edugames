"use strict";

const { KINDS, makeCalculation, sumOf } = require("./calculations.cjs");

const REDRAWS = 12;
const READY_DIFFICULTY = { easy: -100, medium: 50 };
const MIXES = {
  light: { calculations: { "-300": 2, "-50": 3, 10: 2, "-150": 2 }, ready: { easy: 4, medium: 1 } },
  middle: { calculations: { "-50": 1, 10: 3, 0: 4, 150: 1 }, ready: { easy: 1, medium: 1 } },
  hard: { calculations: { 10: 2, 0: 2, 250: 2, 150: 2 }, ready: { easy: 1, medium: 3 } },
};
const MIX_NAMES = Object.keys(MIXES);
const CALCULATIONS = Object.fromEntries(
  MIX_NAMES.map((name) => [
    name,
    KINDS.map((kind) => ({ kind, weight: MIXES[name].calculations[kind.difficulty] || 0 })).filter(({ weight }) => weight > 0),
  ]),
);
const READY = Object.fromEntries(
  MIX_NAMES.map((name) => [name, Object.entries(MIXES[name].ready).map(([level, weight]) => ({ level, weight }))]),
);

function createDealer({ easy, medium, cursor }) {
  const lists = { easy, medium };
  const taken = { easy: 0, medium: 0 };
  const calculated = new Set();

  function calculation(mix, random) {
    for (let draw = 0; draw < REDRAWS; draw += 1) {
      const question = makeCalculation(random.weighted(CALCULATIONS[mix]).kind, calculated, random);
      if (question) return question;
    }
    for (const kind of KINDS.toReversed()) {
      const question = makeCalculation(kind, calculated, random);
      if (question) return question;
    }
    throw new Error("no calculation is left");
  }

  function nextReady(level) {
    for (;;) {
      const question = lists[level][(cursor[level] + taken[level]) % lists[level].length];
      const sum = sumOf(question.text);
      taken[level] += 1;
      if (sum === null) return question;
      if (!calculated.has(sum)) {
        calculated.add(sum);
        return question;
      }
    }
  }

  function ready(mix, random) {
    const { level } = random.weighted(READY[mix]);
    const { id, text, options, correct } = nextReady(level);
    const order = random.shuffled(options.map((_, index) => index));
    return {
      id,
      text,
      skill: "ready",
      difficulty: READY_DIFFICULTY[level],
      options: order.map((index) => options[index]),
      correct: order.indexOf(correct),
      typical: [],
    };
  }

  return { calculation, ready, used: () => [taken.easy, taken.medium] };
}

module.exports = { MIX_NAMES, createDealer };
