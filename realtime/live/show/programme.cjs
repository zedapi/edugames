"use strict";

const { answerQuestion } = require("./bots.cjs");
const { cuesOf, layOut, layOutEmpty } = require("./timeline.cjs");
const { sceneFactory } = require("./scenes.cjs");
const { playTournament, pointsAfter } = require("./tournament.cjs");

const RESERVE_MS = 30000;
const SIZES = [
  ["groups", 15],
  ["groups", 13],
  ["groups", 11],
  ["knockout8", 15],
  ["knockout8", 13],
  ["knockout8", 11],
  ["knockout8", 9],
  ["knockout4", 15],
  ["knockout4", 13],
  ["knockout4", 11],
  ["knockout4", 9],
];
const NOBODY = { champion: null, finalist: null, half: [] };
const EMPTY = { format: "none", rounds: 0, ranks: [], groups: [], matches: [], used: [0, 0], ...NOBODY };

const seconds = (ms) => Math.floor(ms / 1000);
const secondsUp = (ms) => Math.ceil(ms / 1000);

function choose({ left, ...input }) {
  for (const [format, rounds] of SIZES) {
    const tournament = playTournament({ ...input, format, rounds });
    const layout = layOut(tournament);
    if (layout.endsAt + RESERVE_MS <= left) return { tournament, ...layout };
  }
  return { tournament: EMPTY, ...layOutEmpty(left) };
}

function planOf({ version, tournament, scenes, endsAt }) {
  const { format, rounds, used, matches, champion, finalist, half } = tournament;
  const starts = scenes.filter(({ scene, round }) => scene === "question" && round.number === 1).map(({ at }) => at);
  const final = scenes.findLast(({ scene }) => scene === "result");
  return {
    version,
    format,
    rounds,
    used: used.slice(),
    matches: matches.map(({ stage, left, right, scores }, index) => [seconds(starts[index]), stage, left, right, ...scores]),
    champion,
    finalist,
    half: half.slice(),
    final_second: final ? secondsUp(final.at) : null,
    end_second: secondsUp(endsAt),
  };
}

function createProgramme({ version, answer = answerQuestion, ...input }) {
  const { tournament, scenes, endsAt } = choose({ ...input, answer });
  const month = tournament.champion ? pointsAfter(input.points, tournament) : input.points;
  return {
    format: tournament.format,
    rounds: tournament.rounds,
    endsAt,
    plan: planOf({ version, tournament, scenes, endsAt }),
    cues: cuesOf(scenes),
    sceneAt: sceneFactory({ scenes, tournament, places: { ...tournament, month } }),
  };
}

module.exports = { SIZES, createProgramme };
