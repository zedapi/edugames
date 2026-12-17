"use strict";

const { Chess } = require("chess.js");
const protocol = require("./protocol.cjs");
const clockLib = require("./clock.cjs");
const { canMate } = require("./material.cjs");

const { ERRORS } = protocol;

function sideOfPly(index) {
  return index % 2 === 0 ? "white" : "black";
}

function colorOf(game, uid) {
  if (game.white.uid === uid) return "white";
  if (game.black.uid === uid) return "black";
  return null;
}

function turnOf(game) {
  return game.chess.turn() === "w" ? "white" : "black";
}

function create(options, limits, now) {
  const ratingClass = protocol.ratingClassOf(options.control);
  const rated = protocol.RATED_MODES.includes(options.mode) && ratingClass !== null;
  return {
    id: options.id,
    mode: options.mode,
    control: options.control,
    ratingClass,
    rated,
    arenaId: options.arenaId || null,
    white: options.white,
    black: options.black,
    limits,
    chess: new Chess(),
    moves: [],
    clock: clockLib.create(options.control, now),
    startedAt: now,
    lastMoveAt: now,
    firstDeadline: { white: now + limits.firstMoveMs, black: null },
    status: "active",
    result: null,
    reason: null,
    endedAt: null,
    drawOffer: null,
    drawCounts: { white: 0, black: 0 },
    phraseCounts: { white: 0, black: 0 },
    lastPhraseAt: { white: 0, black: 0 },
    online: { white: true, black: true },
    awaySince: { white: null, black: null },
    frozen: null,
  };
}

function finish(game, result, reason, now) {
  clockLib.pause(game.clock, now);
  game.status = "over";
  game.result = result;
  game.reason = reason;
  game.endedAt = now;
  game.drawOffer = null;
  game.firstDeadline = { white: null, black: null };
  return { result, reason };
}

function decide(game, winner, reason, now) {
  if (!canMate(game.chess.board(), winner)) {
    return finish(game, "draw", reason === "timeout" ? "timeout_insufficient" : "insufficient", now);
  }
  return finish(game, winner, reason, now);
}

function resume(game, now) {
  game.frozen = null;
  if (game.clock && game.moves.length >= 2) clockLib.start(game.clock, turnOf(game), now);
  game.firstDeadline = {
    white: game.moves.length === 0 ? now + game.limits.firstMoveMs : null,
    black: game.moves.length === 1 ? now + game.limits.firstMoveMs : null,
  };
  for (const color of protocol.COLORS) {
    game.awaySince[color] = game.online[color] ? null : now;
  }
}

function sweepFrozen(game, now) {
  if (game.online.white && game.online.black) {
    resume(game, now);
    return null;
  }
  if (now < game.frozen.until) return null;
  if (!game.online.white && !game.online.black) return finish(game, "aborted", "aborted", now);
  resume(game, now);
  return null;
}

function sweep(game, now) {
  if (game.status !== "active") return null;
  if (game.frozen) return sweepFrozen(game, now);

  for (const color of protocol.COLORS) {
    const deadline = game.firstDeadline[color];
    if (deadline !== null && now >= deadline) {
      if (game.mode === "arena") {
        const outcome = finish(game, protocol.opposite(color), "no_start", now);
        outcome.noStart = color;
        return outcome;
      }
      const outcome = finish(game, "aborted", "no_start", now);
      outcome.noStart = color;
      return outcome;
    }
  }

  const fallen = clockLib.flagged(game.clock, now);
  if (fallen) return decide(game, protocol.opposite(fallen), "timeout", now);

  const limit = game.clock ? game.limits.awayLimitMs : game.limits.noClockAwayLimitMs;
  const gone = protocol.COLORS.filter(
    (color) => !game.online[color] && game.awaySince[color] !== null && now - game.awaySince[color] >= limit,
  );
  if (gone.length > 0) {
    gone.sort((a, b) => game.awaySince[a] - game.awaySince[b]);
    return decide(game, protocol.opposite(gone[0]), "abandoned", now);
  }

  if (!game.clock && game.moves.length >= 2 && now - game.lastMoveAt >= game.limits.noClockIdleMs) {
    return decide(game, protocol.opposite(turnOf(game)), "abandoned", now);
  }

  return null;
}

function terminalOutcome(game) {
  const chess = game.chess;
  if (chess.isCheckmate()) return { result: protocol.opposite(turnOf(game)), reason: "checkmate" };
  if (chess.isStalemate()) return { result: "draw", reason: "stalemate" };
  if (chess.isInsufficientMaterial()) return { result: "draw", reason: "insufficient" };
  if (chess.isThreefoldRepetition()) return { result: "draw", reason: "threefold" };
  if (chess.isDrawByFiftyMoves()) return { result: "draw", reason: "fifty_moves" };
  return null;
}

function isDuplicate(game, color, ply, uci) {
  const earlier = game.moves[ply];
  return !!earlier && sideOfPly(ply) === color && earlier.uci === uci;
}

function applyMove(game, uid, ply, uci, now) {
  const color = colorOf(game, uid);
  if (color === null) return { ok: false, code: ERRORS.notFound };
  if (typeof uci !== "string" || !protocol.UCI_PATTERN.test(uci) || !Number.isInteger(ply) || ply < 0) {
    return { ok: false, code: ERRORS.badRequest };
  }
  if (isDuplicate(game, color, ply, uci) || (isDuplicate(game, color, ply, uci.slice(0, 4)) && uci.length === 5)) {
    return { ok: true, duplicate: true, ply: ply + 1 };
  }
  if (game.status !== "active") return { ok: false, code: ERRORS.gameOver };
  if (ply !== game.moves.length) return { ok: false, code: ERRORS.stalePly };

  const ended = sweep(game, now);
  if (ended) return { ok: false, code: ERRORS.gameOver, ended };
  if (game.frozen) return { ok: false, code: ERRORS.unavailable };
  if (turnOf(game) !== color) return { ok: false, code: ERRORS.notYourTurn };

  const from = uci.slice(0, 2);
  const to = uci.slice(2, 4);
  const promotion = uci.length === 5 ? uci[4] : undefined;
  if (from === to) return { ok: false, code: ERRORS.illegal };

  let played;
  try {
    played = game.chess.move({ from, to, promotion });
  } catch (_) {
    return { ok: false, code: ERRORS.illegal };
  }
  if (!played) return { ok: false, code: ERRORS.illegal };

  game.moves.push({ uci: played.lan, san: played.san });
  game.lastMoveAt = now;
  game.firstDeadline[color] = null;
  if (game.moves.length === 1) game.firstDeadline.black = now + game.limits.firstMoveMs;

  if (game.clock) {
    if (game.moves.length === 2) clockLib.start(game.clock, "white", now);
    else if (game.moves.length > 2) clockLib.press(game.clock, color, now, true);
  }

  let drawExpiredBy = null;
  if (game.drawOffer && game.drawOffer.by !== color) {
    drawExpiredBy = game.drawOffer.by;
    game.drawOffer = null;
  }

  const outcome = terminalOutcome(game);
  if (outcome) finish(game, outcome.result, outcome.reason, now);

  return {
    ok: true,
    ply: game.moves.length,
    move: { uci: played.lan, san: played.san },
    over: outcome ? { result: outcome.result, reason: outcome.reason } : null,
    drawExpiredBy,
  };
}

function resign(game, uid, now) {
  const color = colorOf(game, uid);
  if (color === null) return { ok: false, code: ERRORS.notFound };
  if (game.status !== "active") return { ok: false, code: ERRORS.gameOver };
  const ended = sweep(game, now);
  if (ended) return { ok: false, code: ERRORS.gameOver, ended };
  return { ok: true, over: decide(game, protocol.opposite(color), "resign", now) };
}

function abort(game, uid, now) {
  const color = colorOf(game, uid);
  if (color === null) return { ok: false, code: ERRORS.notFound };
  if (game.status !== "active") return { ok: false, code: ERRORS.gameOver };
  if (game.mode === "arena" || game.moves.length >= 2) return { ok: false, code: ERRORS.notAllowed };
  return { ok: true, over: finish(game, "aborted", "aborted", now) };
}

function draw(game, uid, action, now) {
  const color = colorOf(game, uid);
  if (color === null) return { ok: false, code: ERRORS.notFound };
  if (game.status !== "active") return { ok: false, code: ERRORS.gameOver };
  const ended = sweep(game, now);
  if (ended) return { ok: false, code: ERRORS.gameOver, ended };

  if (action === "offer") {
    if (game.moves.length < 2 || game.drawOffer) return { ok: false, code: ERRORS.notAllowed };
    if (game.drawCounts[color] >= protocol.LIMITS.drawOffersPerPlayer) return { ok: false, code: ERRORS.notAllowed };
    game.drawCounts[color] += 1;
    game.drawOffer = { by: color };
    return { ok: true, event: { by: color, action: "offer" } };
  }
  if (action === "accept" || action === "decline") {
    if (!game.drawOffer || game.drawOffer.by === color) return { ok: false, code: ERRORS.notAllowed };
    const by = game.drawOffer.by;
    if (action === "decline") {
      game.drawOffer = null;
      return { ok: true, event: { by: color, action: "decline" }, offeredBy: by };
    }
    return { ok: true, over: finish(game, "draw", "agreement", now) };
  }
  return { ok: false, code: ERRORS.badRequest };
}

function phrase(game, uid, code, now) {
  const color = colorOf(game, uid);
  if (color === null) return { ok: false, code: ERRORS.notFound };
  if (!protocol.PHRASES.includes(code)) return { ok: false, code: ERRORS.badRequest };
  if (
    game.phraseCounts[color] >= protocol.LIMITS.phrasesPerGame ||
    now - game.lastPhraseAt[color] < protocol.LIMITS.phraseGapMs
  ) {
    return { ok: false, code: ERRORS.rateLimited };
  }
  game.phraseCounts[color] += 1;
  game.lastPhraseAt[color] = now;
  return { ok: true, by: color };
}

function setOnline(game, color, online, now) {
  if (game.online[color] === online) return false;
  game.online[color] = online;
  game.awaySince[color] = online || game.frozen ? null : now;
  return true;
}

function awayMs(game, color, now) {
  if (game.online[color] || game.status !== "active" || game.frozen || game.awaySince[color] === null) return null;
  const limit = game.clock ? game.limits.awayLimitMs : game.limits.noClockAwayLimitMs;
  return Math.max(0, limit - (now - game.awaySince[color]));
}

function firstMoveMs(game, now) {
  if (game.status !== "active" || game.frozen) return null;
  for (const color of protocol.COLORS) {
    if (game.firstDeadline[color] !== null) return Math.max(0, game.firstDeadline[color] - now);
  }
  return null;
}

function clockView(game, now) {
  const snap = clockLib.snapshot(game.clock, now);
  if (!snap) return null;
  return { white: snap.white, black: snap.black, running: snap.running !== null };
}

function view(game, now, you, playerOf) {
  return {
    id: game.id,
    mode: game.mode,
    rated: game.rated,
    control: game.control,
    ratingClass: game.ratingClass,
    white: playerOf("white"),
    black: playerOf("black"),
    fen: game.chess.fen(),
    moves: game.moves.map((move) => ({ uci: move.uci, san: move.san })),
    ply: game.moves.length,
    turn: turnOf(game),
    clock: clockView(game, now),
    status: game.status,
    result: game.result,
    reason: game.reason,
    drawOfferBy: game.drawOffer ? game.drawOffer.by : null,
    presence: { white: game.online.white, black: game.online.black },
    firstMoveMs: firstMoveMs(game, now),
    arenaId: game.arenaId,
    you,
  };
}

function playerRecord(player) {
  return { uid: player.uid, pid: player.pid, handle: player.handle, ratings: player.ratings };
}

function toRecord(game, now) {
  const snap = clockLib.snapshot(game.clock, now);
  return {
    v: 1,
    id: game.id,
    mode: game.mode,
    control: game.control,
    arenaId: game.arenaId,
    white: playerRecord(game.white),
    black: playerRecord(game.black),
    moves: game.moves.map((move) => move.uci),
    startedAt: game.startedAt,
    lastMoveAt: game.lastMoveAt,
    clock: snap,
    firstDeadline: game.firstDeadline,
    status: game.status,
    result: game.result,
    reason: game.reason,
    endedAt: game.endedAt,
    drawOffer: game.drawOffer,
    drawCounts: game.drawCounts,
    phraseCounts: game.phraseCounts,
    lastPhraseAt: game.lastPhraseAt,
    online: game.online,
    awaySince: game.awaySince,
    frozen: game.frozen,
  };
}

function fromRecord(record, limits, now, restart) {
  if (!record || record.v !== 1 || !Array.isArray(record.moves)) return null;
  const game = create(
    {
      id: record.id,
      mode: record.mode,
      control: record.control,
      arenaId: record.arenaId,
      white: record.white,
      black: record.black,
    },
    limits,
    record.startedAt,
  );
  for (const uci of record.moves) {
    if (typeof uci !== "string" || !protocol.UCI_PATTERN.test(uci)) return null;
    let played;
    try {
      played = game.chess.move({ from: uci.slice(0, 2), to: uci.slice(2, 4), promotion: uci.length === 5 ? uci[4] : undefined });
    } catch (_) {
      return null;
    }
    game.moves.push({ uci: played.lan, san: played.san });
  }
  game.lastMoveAt = record.lastMoveAt;
  game.status = record.status;
  game.result = record.result;
  game.reason = record.reason;
  game.endedAt = record.endedAt;
  game.drawCounts = record.drawCounts;
  game.phraseCounts = record.phraseCounts;
  game.lastPhraseAt = record.lastPhraseAt;
  if (game.clock && record.clock) {
    game.clock.white = record.clock.white;
    game.clock.black = record.clock.black;
    game.clock.running = record.clock.running;
    game.clock.since = now;
  }

  if (restart) {
    game.online = { white: false, black: false };
    game.awaySince = { white: null, black: null };
    game.drawOffer = null;
    game.firstDeadline = { white: null, black: null };
    if (game.status === "active") {
      if (game.clock) game.clock.running = null;
      game.frozen = { until: now + limits.freezeMaxMs };
    }
    return game;
  }

  game.drawOffer = record.drawOffer;
  game.online = record.online;
  game.awaySince = record.awaySince;
  game.firstDeadline = record.firstDeadline;
  game.frozen = record.frozen;
  return game;
}

function resultPayload(game) {
  return {
    id: game.id,
    mode: game.mode,
    control: game.control,
    rated: game.rated,
    rating_class: game.rated ? game.ratingClass : null,
    white_user_id: game.white.uid,
    black_user_id: game.black.uid,
    result: game.result,
    reason: game.reason,
    moves: game.moves.map((move) => move.uci),
    ply_count: game.moves.length,
    arena_id: game.arenaId,
    started_at: game.startedAt,
    ended_at: game.endedAt,
  };
}

module.exports = {
  create,
  colorOf,
  turnOf,
  applyMove,
  resign,
  abort,
  draw,
  phrase,
  setOnline,
  sweep,
  finish,
  awayMs,
  firstMoveMs,
  clockView,
  view,
  toRecord,
  fromRecord,
  resultPayload,
};
