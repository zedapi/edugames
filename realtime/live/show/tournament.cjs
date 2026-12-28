"use strict";

const { createRandom } = require("./random.cjs");
const { MIX_NAMES, createDealer } = require("./questions.cjs");
const { playMatch } = require("./match.cjs");

const GROUPS = ["a", "b"];
const GROUP_PAIRS = [
  [0, 1],
  [2, 3],
  [0, 2],
  [1, 3],
  [0, 3],
  [1, 2],
];
const GROUP_MATCHES = GROUP_PAIRS.length * GROUPS.length;
const GROUP_MIXES = MIX_NAMES.concat("mixed");
const PLACE_POINTS = { groups: [5, 3, 1], knockout8: [5, 3, 1], knockout4: [3, 1, 0] };

function standings(keys, games, ranks) {
  const rows = keys.map((key) => {
    const own = games
      .filter((game) => game.left === key || game.right === key)
      .map(({ left, scores }) => (left === key ? scores : [scores[1], scores[0]]));
    const won = own.filter(([mine, other]) => mine > other).length;
    const drawn = own.filter(([mine, other]) => mine === other).length;
    const total = own.reduce((sum, [mine]) => sum + mine, 0);
    const against = own.reduce((sum, [, other]) => sum + other, 0);
    return { key, played: own.length, won, drawn, difference: total - against, points: won * 3 + drawn, total };
  });
  return rows.sort(
    (one, two) =>
      two.points - one.points ||
      two.difference - one.difference ||
      two.total - one.total ||
      ranks.indexOf(one.key) - ranks.indexOf(two.key),
  );
}

function halves(characters, random) {
  const seeded = random.shuffled(characters.filter((character) => character.seeded));
  const others = random.shuffled(characters.filter((character) => !character.seeded));
  const half = Math.ceil(characters.length / 2);
  const first = others.splice(0, half - Math.min(1, seeded.length)).concat(seeded.slice(0, 1));
  return [first, others.concat(seeded.slice(1))].map((entrants) => random.shuffled(entrants).map(({ key }) => key));
}

function strongest(characters, points, ranks) {
  return characters
    .slice()
    .sort((one, two) => points[two.key] - points[one.key] || ranks.indexOf(one.key) - ranks.indexOf(two.key))
    .slice(0, 4);
}

function playTournament({ format, rounds, seed, points, cursor, characters, questions, answer }) {
  const label = format + "/" + rounds + "/";
  const draw = createRandom(seed, label + "draw");
  const ranks = draw.shuffled(characters.map(({ key }) => key));
  const entrants = format === "knockout4" ? strongest(characters, points, ranks) : characters;
  const sides = halves(entrants, draw);
  const dealer = createDealer({ ...questions, cursor });
  const byKey = Object.fromEntries(characters.map((character) => [character.key, character]));
  const matches = [];

  function play(stage, pair, knownAfter) {
    const random = createRandom(seed, label + matches.length);
    const [left, right] = random.shuffled(pair);
    const knockout = !GROUPS.includes(stage);
    const mix = knockout ? "mixed" : random.pick(GROUP_MIXES);
    const players = [byKey[left], byKey[right]];
    const result = playMatch({ players, rounds, mix, knockout, dealer, random, answer });
    const match = { stage, left, right, knownAfter, ...result };
    matches.push(match);
    return match;
  }

  const winner = ({ left, right, side }) => (side === 0 ? left : right);
  const loser = ({ left, right, side }) => (side === 0 ? right : left);
  let semis;
  if (format === "groups") {
    GROUP_PAIRS.forEach(([one, two]) => GROUPS.forEach((name, index) => play(name, [sides[index][one], sides[index][two]], 0)));
    const [a, b] = GROUPS.map((name, index) => {
      const games = matches.filter(({ stage }) => stage === name);
      return standings(sides[index], games, ranks);
    });
    semis = [
      [a[0].key, b[1].key],
      [b[0].key, a[1].key],
    ];
  } else if (format === "knockout8") {
    const quarters = sides.flatMap((keys) => [keys.slice(0, 2), keys.slice(2)]).map((pair) => winner(play("q", pair, 0)));
    semis = [quarters.slice(0, 2), quarters.slice(2)];
  } else {
    semis = sides;
  }
  const before = matches.length;
  const played = semis.map((pair, index) => play("s", pair, format === "knockout8" ? 2 * index + 2 : before));
  const final = play("f", played.map(winner), matches.length);

  return {
    format,
    rounds,
    ranks,
    groups: format === "groups" ? sides : [],
    matches,
    used: dealer.used(),
    champion: winner(final),
    finalist: loser(final),
    half: played.map(loser),
  };
}

function tableAfter({ groups, matches, ranks }, count) {
  const done = matches.slice(0, count);
  const next = matches[count];
  return {
    groups: groups.map((keys, index) => {
      const games = done.filter(({ stage }) => stage === GROUPS[index]);
      const rows = standings(keys, games, ranks);
      return {
        name: GROUPS[index],
        rows: rows.map(({ total, ...row }, place) => ({ ...row, through: games.length === GROUP_PAIRS.length && place < 2 })),
      };
    }),
    games: matches
      .filter(({ stage, knownAfter }) => !GROUPS.includes(stage) && knownAfter <= count)
      .map((match) => {
        const over = done.includes(match);
        return {
          stage: match.stage,
          left: match.left,
          right: match.right,
          scores: over ? match.scores.slice() : null,
          winner: over ? sideName(match.side) : null,
        };
      }),
    next: next ? { left: next.left, right: next.right, stage: next.stage } : null,
  };
}

const sideName = (side) => (side === null ? "draw" : side === 0 ? "left" : "right");

function pointsAfter(points, { format, champion, finalist, half }) {
  const [first, second, third] = PLACE_POINTS[format];
  const gained = Object.fromEntries([[champion, first], [finalist, second], ...half.map((key) => [key, third])]);
  return Object.fromEntries(Object.entries(points).map(([key, own]) => [key, own + (gained[key] || 0)]));
}

module.exports = { GROUP_MATCHES, playTournament, pointsAfter, sideName, standings, tableAfter };
