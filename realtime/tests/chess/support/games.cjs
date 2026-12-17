"use strict";

const { Chess } = require("chess.js");
const G = require("../../../lib/chess/game.cjs");
const clockLib = require("../../../lib/chess/clock.cjs");
const protocol = require("../../../lib/chess/protocol.cjs");

const limits = {
  firstMoveMs: 30000,
  awayLimitMs: 60000,
  noClockAwayLimitMs: 300000,
  noClockIdleMs: 900000,
  freezeMaxMs: 45000,
};

const WHITE = { uid: 1, pid: "100001", handle: "white.one", ratings: { blitz: [1000, 0], rapid: [1000, 0] } };
const BLACK = { uid: 2, pid: "100002", handle: "black.two", ratings: { blitz: [1000, 0], rapid: [1000, 0] } };
const T0 = 1_800_000_000_000;

function newGame(options = {}, now = T0) {
  return G.create(
    {
      id: options.id || "0b0f9a52-6c1e-4b52-9d4e-1f2a3b4c5d6e",
      mode: options.mode || "quick",
      control: options.control || "5+3",
      arenaId: options.arenaId || null,
      white: WHITE,
      black: BLACK,
    },
    limits,
    now,
  );
}

function play(game, line, start = T0, step = 1000) {
  let now = start;
  let last = null;
  for (const uci of line.split(" ")) {
    const uid = game.chess.turn() === "w" ? 1 : 2;
    last = G.applyMove(game, uid, game.moves.length, uci, now);
    if (!last.ok) throw new Error("move " + uci + " refused with " + last.code);
    now += step;
  }
  return { last, now };
}

function positioned(fen, options = {}, now = T0) {
  const game = newGame(options, now);
  game.chess = new Chess(fen);
  game.moves = [
    { uci: "e2e4", san: "e4" },
    { uci: "e7e5", san: "e5" },
  ];
  game.firstDeadline = { white: null, black: null };
  if (game.clock) clockLib.start(game.clock, game.chess.turn() === "w" ? "white" : "black", now);
  return game;
}

module.exports = { G, limits, WHITE, BLACK, T0, newGame, play, positioned, protocol };
