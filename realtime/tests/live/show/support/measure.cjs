"use strict";

const characters = require("../../../../live/show/characters.json");
const uzbek = require("../../../../live/show/questions/uz.json");
const { answerQuestion } = require("../../../../live/show/bots.cjs");
const { playMatch } = require("../../../../live/show/match.cjs");
const { createDealer } = require("../../../../live/show/questions.cjs");
const { createRandom } = require("../../../../live/show/random.cjs");

const MIXES = ["light", "middle", "hard", "mixed"];
const ANSWER_MS = 2500;
const KEYS = characters.map(({ key }) => key);
const PAIRS = characters.flatMap((one, index) => characters.slice(index + 1).map((other) => [one, other]));
const NO_POINTS = Object.fromEntries(KEYS.map((key) => [key, 0]));

const seedOf = (number) => number.toString(16).padStart(32, "0");
const mean = (values) => values.reduce((sum, value) => sum + value, 0) / values.length;
const at = (values, share) => values.toSorted((one, two) => one - two)[Math.floor(share * values.length)];

function oneMatch({ players, seed, label, mix = "mixed", rounds = 15, knockout = false, answer = answerQuestion }) {
  return playMatch({
    players,
    rounds,
    mix,
    knockout,
    dealer: createDealer({ ...uzbek, cursor: { easy: seed * 7, medium: seed * 5 } }),
    random: createRandom(seedOf(seed), label || players.map(({ key }) => key).join("-") + "/" + mix),
    answer,
  });
}

function lengthOf({ rounds }) {
  return rounds.reduce((sum, { reading, answers }) => sum + reading + Math.max(...answers.map(({ thinking }) => thinking)) + ANSWER_MS, 0);
}

function measurePair(players, seeds) {
  const shares = {};
  const all = [];
  MIXES.forEach((mix) => {
    const results = Array.from({ length: seeds }, (_, index) => oneMatch({ players, seed: index + 1, mix }));
    shares[mix] = mean(results.map(({ side }) => (side === null ? 0.5 : side === 0 ? 1 : 0)));
    all.push(...results);
  });
  const open = ({ rounds }) => rounds.length === 15 && Math.abs(rounds[13].scores[0] - rounds[13].scores[1]) <= 3;
  return {
    shares,
    draws: mean(all.map(({ side }) => Number(side === null))),
    early: mean(all.map(({ rounds }) => Number(rounds.length < 15))),
    open: mean(all.map((match) => Number(open(match)))),
    lengths: all.map((match) => lengthOf(match) / 1000),
  };
}

function measureProgrammes({ show, locale = "uz", minutes, seeds, from = 1 }) {
  return Array.from({ length: seeds }, (_, index) => {
    const seed = from + index;
    const points = Object.fromEntries(KEYS.map((key, place) => [key, (seed * (place + 3)) % 9]));
    const cursor = { easy: seed * 11, medium: seed * 13 };
    const left = minutes * 60000;
    return { left, programme: show.programme({ seed: seedOf(seed), points, cursor, locale, left }) };
  });
}

module.exports = { KEYS, NO_POINTS, PAIRS, at, characters, mean, measurePair, measureProgrammes, oneMatch, seedOf, uzbek };
