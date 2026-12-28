"use strict";

const { GROUP_MATCHES } = require("./tournament.cjs");

const OPENING_MS = 90000;
const CLOSING_MS = 60000;
const PAIR_MS = 8000;
const ANSWER_MS = 2500;
const RESULT_MS = 8000;
const TABLE_MS = 8000;
const LONG_TABLES = {
  groups: { after: GROUP_MATCHES, length: 40000 },
  knockout8: { after: 4, length: 20000 },
};

const roundTime = ({ reading, answers }) => reading + Math.max(...answers.map(({ thinking }) => thinking));

function layOut({ format, matches }) {
  const scenes = [];
  let at = 0;
  const add = (scene, length, more) => {
    scenes.push({ scene, at, length, ...more });
    at += length;
  };
  add("opening", OPENING_MS, { played: 0 });
  matches.forEach((match, index) => {
    const played = index + 1;
    const last = played === matches.length;
    add("pair", PAIR_MS, { match, number: played });
    match.rounds.forEach((round, position) => {
      const before = position ? match.rounds[position - 1].scores : [0, 0];
      add("question", roundTime(round), { match, number: played, round, scores: before });
      add("answer", ANSWER_MS, { match, number: played, round, scores: round.scores });
    });
    add("result", last ? RESULT_MS + TABLE_MS : RESULT_MS, { match, number: played });
    if (last) return;
    add("table", TABLE_MS, { played });
    if (LONG_TABLES[format]?.after === played) add("table", LONG_TABLES[format].length, { played });
  });
  add("closing", CLOSING_MS);
  return { scenes, endsAt: at };
}

function layOutEmpty(left) {
  const time = Math.min(Math.max(0, Math.floor(left)), OPENING_MS + CLOSING_MS);
  const opening = Math.round((time * OPENING_MS) / (OPENING_MS + CLOSING_MS));
  const scenes = [
    { scene: "opening", at: 0, length: opening, played: 0 },
    { scene: "closing", at: opening, length: time - opening },
  ];
  return { scenes, endsAt: time };
}

function cuesOf(scenes) {
  return scenes.flatMap(({ scene, at, match, round }) => {
    if (scene === "question") return round.number === 1 ? [{ at, name: "start" }] : [];
    if (scene === "answer") return [{ at, name: round.answers.some(({ right }) => right) ? "right" : "wrong" }];
    return scene === "result" && match.side !== null ? [{ at, name: "winner" }] : [];
  });
}

module.exports = { cuesOf, layOut, layOutEmpty };
