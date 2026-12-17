"use strict";

const CONTROLS = {
  "5+3": { initial: 300, increment: 3, class: "blitz" },
  "10+0": { initial: 600, increment: 0, class: "rapid" },
  "3+2": { initial: 180, increment: 2, class: "blitz" },
  "15+10": { initial: 900, increment: 10, class: "rapid" },
  none: { initial: null, increment: null, class: null },
};

const QUEUE_CONTROLS = ["5+3", "10+0"];
const ARENA_CONTROLS = ["5+3", "10+0", "3+2"];
const MODES = ["quick", "challenge", "friend", "arena"];
const RATED_MODES = ["quick", "arena"];
const RESULTS = ["white", "black", "draw", "aborted"];
const REASONS = [
  "checkmate",
  "resign",
  "timeout",
  "stalemate",
  "agreement",
  "insufficient",
  "threefold",
  "fifty_moves",
  "timeout_insufficient",
  "abandoned",
  "no_start",
  "aborted",
];
const PHRASES = ["hello", "good_luck", "good_move", "thanks", "well_played", "sorry", "oops", "good_game"];
const COLORS = ["white", "black"];
const COLOR_CHOICES = ["white", "black", "random"];
const ARENA_MIN_DRAW_PLIES = 20;
const MIN_RATED_PLIES = 10;

const UCI_PATTERN = /^[a-h][1-8][a-h][1-8][qrbn]?$/;
const CODE_PATTERN = /^[0-9]{6}$/;
const UUID_PATTERN = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;

const ERRORS = {
  badRequest: "bad_request",
  unauthorized: "unauthorized",
  rateLimited: "rate_limited",
  unavailable: "unavailable",
  notFound: "not_found",
  notAllowed: "not_allowed",
  alreadyPlaying: "already_playing",
  notYourTurn: "not_your_turn",
  stalePly: "stale_ply",
  illegal: "illegal",
  gameOver: "game_over",
  blocked: "blocked",
};

const TIMING = {
  firstMoveMs: 30000,
  awayLimitMs: 60000,
  noClockAwayLimitMs: 300000,
  noClockIdleMs: 900000,
  freezeMaxMs: 45000,
  queueAwayMs: 10000,
  roomAwayMs: 120000,
  roomTtlMs: 600000,
  challengeMs: 30000,
  declineCooldownMs: 60000,
  rematchMs: 60000,
  finishedKeepMs: 600000,
  gameTtlSeconds: 86400,
  arenaPollMs: 15000,
  arenaPairEveryMs: 3000,
  arenaLastOpponentWaitMs: 15000,
  arenaNoPairLastMs: 60000,
  arenaJoinLeadMs: 600000,
  queueTickMs: 1000,
  lobbyPushMs: 1000,
  resultRetryMs: [1000, 5000, 15000, 60000, 300000],
};

const LIMITS = {
  payloadBytes: 16 * 1024,
  movesPerSecond: 10,
  phraseGapMs: 2000,
  phrasesPerGame: 20,
  drawOffersPerPlayer: 3,
  challengesPerMinute: 6,
  roomCreatePerMinute: 6,
  roomJoinPerMinute: 10,
  roomJoinPerAddressPerMinute: 30,
  newGamesPerMinute: 10,
  searchesPerMinute: 30,
  eventsPerSecond: 20,
  lobbyMax: 100,
  searchMax: 20,
  searchMin: 2,
  searchMaxLength: 32,
  queueWindowStart: 150,
  queueWindowStep: 50,
  queueWindowStepMs: 3000,
  queueWindowOpenMs: 30000,
};

function controlOf(name) {
  return Object.prototype.hasOwnProperty.call(CONTROLS, name) ? CONTROLS[name] : null;
}

function ratingClassOf(name) {
  const control = controlOf(name);
  if (!control || control.initial === null) return null;
  return control.initial + 40 * control.increment < 600 ? "blitz" : "rapid";
}

function opposite(color) {
  return color === "white" ? "black" : "white";
}

module.exports = {
  CONTROLS,
  QUEUE_CONTROLS,
  ARENA_CONTROLS,
  MODES,
  RATED_MODES,
  RESULTS,
  REASONS,
  PHRASES,
  COLORS,
  COLOR_CHOICES,
  ARENA_MIN_DRAW_PLIES,
  MIN_RATED_PLIES,
  UCI_PATTERN,
  CODE_PATTERN,
  UUID_PATTERN,
  ERRORS,
  TIMING,
  LIMITS,
  controlOf,
  ratingClassOf,
  opposite,
};
