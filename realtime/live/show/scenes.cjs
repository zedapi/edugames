"use strict";

const { sideName, tableAfter } = require("./tournament.cjs");

const FAREWELL_MS = 10000;
const EMPTY = { match: null, left: null, right: null, question: null, winner: null, table: null, closing: null };

function sidesOf({ match, round, scores }, { asked, shown }) {
  const [left, right] = [match.left, match.right].map((key, side) => {
    const answer = round && round.answers[side];
    const answered = shown || (asked !== null && asked >= round.reading + answer.thinking);
    return {
      key,
      score: (scores || [0, 0])[side],
      thinking: asked !== null && asked >= round.reading && !answered,
      answered,
      pick: shown ? answer.pick : null,
      right: shown ? answer.right : null,
      gained: shown ? answer.gained : 0,
      faster: shown && answer.faster,
    };
  });
  return { left, right };
}

function monthOf(points) {
  return Object.entries(points)
    .map(([key, own]) => ({ key, points: own }))
    .sort((one, two) => two.points - one.points);
}

const closingOf = ({ champion, finalist, half, month }) => ({ champion, finalist, half: half.slice(), month: monthOf(month) });

function sceneFactory({ scenes, tournament, places }) {
  function matchOf({ match, number, round }) {
    const position = round || { number: 0, extra: false };
    return {
      stage: match.stage,
      number,
      of: tournament.matches.length,
      round: position.number,
      rounds: tournament.rounds,
      extra: position.extra,
    };
  }

  function questionOf({ round }, { asked, shown }) {
    const { id, text, options, correct } = round.question;
    return {
      id,
      text,
      options: options.slice(),
      correct: shown ? correct : null,
      reading: asked !== null && asked < round.reading,
      readingMs: round.reading,
    };
  }

  const builders = {
    opening: ({ played }) => ({ table: tableAfter(tournament, played) }),
    pair: (scene) => ({ match: matchOf(scene), ...sidesOf(scene, { asked: null, shown: false }) }),
    question: (scene, moment) => {
      const view = { asked: moment, shown: false };
      return { match: matchOf(scene), ...sidesOf(scene, view), question: questionOf(scene, view) };
    },
    answer: (scene) => {
      const view = { asked: null, shown: true };
      return { match: matchOf(scene), ...sidesOf(scene, view), question: questionOf(scene, view) };
    },
    result: ({ match, number }) => {
      const scene = { match, number, round: match.rounds.at(-1), scores: match.scores };
      return { match: matchOf(scene), ...sidesOf(scene, { asked: null, shown: false }), winner: sideName(match.side) };
    },
    table: ({ played }) => ({ table: tableAfter(tournament, played) }),
    closing: () => ({ closing: closingOf(places) }),
  };

  function indexAt(at) {
    let low = 0;
    let high = scenes.length - 1;
    while (low < high) {
      const middle = Math.ceil((low + high) / 2);
      if (scenes[middle].at <= at) low = middle;
      else high = middle - 1;
    }
    return low;
  }

  const end = scenes.at(-1).at + scenes.at(-1).length;

  return (ms) => {
    const at = Math.floor(Math.min(end, Math.max(0, Number(ms) || 0)));
    const scene = scenes[indexAt(at)];
    const moment = at - scene.at;
    return { scene: scene.scene, moment, length: scene.length, ...EMPTY, ...builders[scene.scene](scene, moment) };
  };
}

function farewellScene(points) {
  const places = { champion: null, finalist: null, half: [], month: points };
  return { scene: "closing", moment: 0, length: FAREWELL_MS, ...EMPTY, closing: closingOf(places) };
}

module.exports = { farewellScene, sceneFactory };
