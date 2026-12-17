"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const { Chess } = require("chess.js");
const { G, limits, T0, newGame, play, positioned } = require("./support/games.cjs");
const { contract } = require("./support/contract.cjs");

test("a legal move is stored as the library's long form with its SAN", () => {
  const game = newGame();
  const answer = G.applyMove(game, 1, 0, "e2e4", T0);
  assert.equal(answer.ok, true);
  assert.deepEqual(answer.move, { uci: "e2e4", san: "e4" });
  assert.equal(answer.ply, 1);
  assert.equal(game.chess.fen(), "rnbqkbnr/pppppppp/8/8/4P3/8/PPPP1PPP/RNBQKBNR b KQkq - 0 1");
});

test("the null move is refused and changes nothing", () => {
  const game = newGame();
  const answer = G.applyMove(game, 1, 0, "--", T0);
  assert.deepEqual([answer.ok, answer.code], [false, "bad_request"]);
  assert.equal(game.moves.length, 0);
  assert.equal(game.chess.turn(), "w");
});

test("a same-square move is refused as illegal", () => {
  const game = newGame();
  const answer = G.applyMove(game, 1, 0, "e2e2", T0);
  assert.deepEqual([answer.ok, answer.code], [false, "illegal"]);
});

test("a superfluous promotion piece is stored without it", () => {
  const game = newGame();
  const answer = G.applyMove(game, 1, 0, "e2e4q", T0);
  assert.equal(answer.ok, true);
  assert.equal(answer.move.uci, "e2e4");
  assert.deepEqual(game.moves.map((move) => move.uci), ["e2e4"]);
  const again = G.applyMove(game, 1, 0, "e2e4q", T0 + 5);
  assert.deepEqual([again.ok, again.duplicate, again.ply], [true, true, 1]);
  assert.equal(game.moves.length, 1);
});

test("a pawn reaching the last rank without a piece is illegal and a piece promotes", () => {
  const game = positioned("8/P6k/8/8/8/8/8/K7 w - - 0 1", { control: "none" });
  game.moves = [];
  assert.equal(G.applyMove(game, 1, 0, "a7a8", T0).code, "illegal");
  const answer = G.applyMove(game, 1, 0, "a7a8n", T0);
  assert.equal(answer.move.uci, "a7a8n");
  assert.equal(answer.move.san, "a8=N");
});

test("an illegal move never throws and leaves the position alone", () => {
  const game = newGame();
  const before = game.chess.fen();
  for (const uci of ["e2e5", "e1e2", "a1a5", "e7e5", "g1g3", "d1d5"]) {
    const answer = G.applyMove(game, 1, 0, uci, T0);
    assert.equal(answer.ok, false, uci);
  }
  assert.equal(game.chess.fen(), before);
  assert.equal(game.moves.length, 0);
});

test("a move out of turn is refused", () => {
  const game = newGame();
  const answer = G.applyMove(game, 2, 0, "e7e5", T0);
  assert.deepEqual([answer.ok, answer.code], [false, "not_your_turn"]);
  assert.equal(game.moves.length, 0);
});

test("a stale or future ply is refused and a foreign account is not found", () => {
  const game = newGame();
  play(game, "e2e4 e7e5");
  assert.equal(G.applyMove(game, 1, 1, "g1f3", T0 + 9000).code, "stale_ply");
  assert.equal(G.applyMove(game, 1, 5, "g1f3", T0 + 9000).code, "stale_ply");
  assert.equal(G.applyMove(game, 99, 2, "g1f3", T0 + 9000).code, "not_found");
  assert.equal(game.moves.length, 2);
});

test("resending an accepted move is acknowledged and changes nothing", () => {
  const game = newGame();
  play(game, "e2e4 e7e5");
  const again = G.applyMove(game, 1, 0, "e2e4", T0 + 9000);
  assert.deepEqual([again.ok, again.duplicate, again.ply], [true, true, 1]);
  const otherSide = G.applyMove(game, 2, 0, "e2e4", T0 + 9000);
  assert.equal(otherSide.ok, false);
  assert.equal(game.moves.length, 2);
});

test("fool's mate ends the game by checkmate for black", () => {
  const game = newGame();
  const { last } = play(game, "f2f3 e7e5 g2g4 d8h4");
  assert.deepEqual(last.over, { result: "black", reason: "checkmate" });
  assert.equal(game.status, "over");
  assert.equal(G.applyMove(game, 1, 4, "a2a3", T0 + 99999).code, "game_over");
});

test("checkmate is tested before the fifty-move draw on the hundredth half-move", () => {
  const game = positioned("7k/5K2/6Q1/8/8/8/8/8 w - - 99 80", { control: "none" });
  game.moves = [];
  const probe = new Chess("7k/5K2/6Q1/8/8/8/8/8 w - - 99 80");
  probe.move({ from: "g6", to: "g7" });
  assert.equal(probe.isCheckmate(), true);
  assert.equal(probe.isDrawByFiftyMoves(), true);
  const answer = G.applyMove(game, 1, 0, "g6g7", T0);
  assert.deepEqual(answer.over, { result: "white", reason: "checkmate" });
});

test("stalemate is a draw", () => {
  const game = positioned("7k/5K2/4Q3/8/8/8/8/8 w - - 0 1", { control: "none" });
  game.moves = [];
  const answer = G.applyMove(game, 1, 0, "e6g6", T0);
  assert.deepEqual(answer.over, { result: "draw", reason: "stalemate" });
});

test("taking the last piece leaves insufficient material", () => {
  const game = positioned("7k/8/8/8/8/8/1p6/K7 w - - 0 1", { control: "none" });
  game.moves = [];
  const answer = G.applyMove(game, 1, 0, "a1b2", T0);
  assert.deepEqual(answer.over, { result: "draw", reason: "insufficient" });
});

test("the fifty-move rule ends the game at once without a claim", () => {
  const game = positioned("k7/8/8/8/8/8/8/K6R w - - 99 80", { control: "none" });
  game.moves = [];
  const answer = G.applyMove(game, 1, 0, "a1a2", T0);
  assert.deepEqual(answer.over, { result: "draw", reason: "fifty_moves" });
});

test("threefold repetition ends the game on the third occurrence, from the move list", () => {
  const game = newGame({ control: "none" });
  play(game, "g1f3 g8f6 f3g1 f6g8 g1f3 g8f6 f3g1");
  assert.equal(game.status, "active");
  const answer = G.applyMove(game, 2, 7, "f6g8", T0 + 99999);
  assert.deepEqual(answer.over, { result: "draw", reason: "threefold" });
});

test("a game restored from its move list still knows the repetitions", () => {
  const original = newGame({ control: "none" });
  play(original, "g1f3 g8f6 f3g1 f6g8 g1f3 g8f6 f3g1");
  const record = JSON.parse(JSON.stringify(G.toRecord(original, T0 + 20000)));
  const restored = G.fromRecord(record, limits, T0 + 30000, false);
  assert.deepEqual(restored.moves.map((move) => move.uci), original.moves.map((move) => move.uci));
  const answer = G.applyMove(restored, 2, 7, "f6g8", T0 + 31000);
  assert.deepEqual(answer.over, { result: "draw", reason: "threefold" });

  const fenOnly = new Chess(original.chess.fen());
  fenOnly.move("Ng8");
  assert.equal(fenOnly.isThreefoldRepetition(), false);
});

test("a record with an illegal move is refused instead of half-restored", () => {
  const record = JSON.parse(JSON.stringify(G.toRecord(newGame(), T0)));
  record.moves = ["e2e4", "e2e4"];
  assert.equal(G.fromRecord(record, limits, T0, true), null);
});

function clockGame() {
  const game = newGame({ control: "5+3" });
  play(game, "e2e4 e7e5", T0, 1000);
  return game;
}

test("the clock starts after both first moves and adds the increment from the third ply", () => {
  const game = clockGame();
  assert.deepEqual(G.clockView(game, T0 + 1000), { white: 300000, black: 300000, running: true });
  assert.deepEqual(G.clockView(game, T0 + 6000), { white: 295000, black: 300000, running: true });
  const answer = G.applyMove(game, 1, 2, "g1f3", T0 + 12000);
  assert.equal(answer.ok, true);
  assert.deepEqual(G.clockView(game, T0 + 12000), { white: 292000, black: 300000, running: true });
  G.applyMove(game, 2, 3, "b8c6", T0 + 19000);
  assert.deepEqual(G.clockView(game, T0 + 19000), { white: 292000, black: 296000, running: true });
});

test("time runs out for the side to move and the opponent with mating material wins", () => {
  const game = clockGame();
  assert.equal(G.sweep(game, T0 + 1000 + 299999), null);
  const outcome = G.sweep(game, T0 + 1000 + 300000);
  assert.deepEqual(outcome, { result: "black", reason: "timeout" });
  assert.equal(game.status, "over");
});

test("a move after the flag fell is refused as game over, not played", () => {
  const game = clockGame();
  const answer = G.applyMove(game, 1, 2, "g1f3", T0 + 1000 + 400000);
  assert.deepEqual([answer.ok, answer.code], [false, "game_over"]);
  assert.deepEqual(answer.ended, { result: "black", reason: "timeout" });
  assert.equal(game.moves.length, 2);
});

test("flag fall against a side that cannot mate is a draw", () => {
  const game = positioned("4k3/8/8/8/8/8/8/R3K3 w - - 0 1", { control: "5+3" });
  const outcome = G.sweep(game, T0 + 300000);
  assert.deepEqual(outcome, { result: "draw", reason: "timeout_insufficient" });
});

test("flag fall of the lone king loses against mating material", () => {
  const game = positioned("4k3/8/8/8/8/8/8/R3K3 b - - 0 1", { control: "5+3" });
  const outcome = G.sweep(game, T0 + 300000);
  assert.deepEqual(outcome, { result: "white", reason: "timeout" });
});

test("resigning loses against mating material and draws against a bare king", () => {
  const mating = positioned("4k3/8/8/8/8/8/8/R3K3 w - - 0 1", { control: "none" });
  assert.deepEqual(G.resign(mating, 2, T0).over, { result: "white", reason: "resign" });

  const bare = positioned("4k3/8/8/8/8/8/8/R3K3 w - - 0 1", { control: "none" });
  assert.deepEqual(G.resign(bare, 1, T0).over, { result: "draw", reason: "insufficient" });
});

test("a foreign account cannot resign a game", () => {
  const game = newGame();
  assert.equal(G.resign(game, 99, T0).code, "not_found");
  assert.equal(game.status, "active");
});

test("first move deadline aborts a casual game and gives the arena game to the other side", () => {
  const casual = newGame({ mode: "friend" });
  assert.equal(G.sweep(casual, T0 + 29999), null);
  assert.deepEqual(G.sweep(casual, T0 + 30000), { result: "aborted", reason: "no_start", noStart: "white" });

  const arena = newGame({ mode: "arena", arenaId: "5e8f6f0c-3b1a-4c1d-8a77-9a8b7c6d5e4f" });
  assert.deepEqual(G.sweep(arena, T0 + 30000), { result: "black", reason: "no_start", noStart: "white" });
});

test("black's thirty seconds start when white has moved", () => {
  const game = newGame({ mode: "friend" });
  G.applyMove(game, 1, 0, "e2e4", T0 + 20000);
  assert.equal(G.firstMoveMs(game, T0 + 30000), 20000);
  assert.equal(G.sweep(game, T0 + 49999), null);
  assert.deepEqual(G.sweep(game, T0 + 50000), { result: "aborted", reason: "no_start", noStart: "black" });
});

test("abort is open until both have moved and never in an arena", () => {
  const game = newGame({ mode: "friend" });
  G.applyMove(game, 1, 0, "e2e4", T0);
  const early = G.abort(game, 2, T0 + 1);
  assert.deepEqual(early.over, { result: "aborted", reason: "aborted" });

  const late = newGame({ mode: "friend" });
  play(late, "e2e4 e7e5");
  assert.equal(G.abort(late, 1, T0 + 9000).code, "not_allowed");
  assert.equal(late.status, "active");

  const arena = newGame({ mode: "arena", arenaId: "5e8f6f0c-3b1a-4c1d-8a77-9a8b7c6d5e4f" });
  assert.equal(G.abort(arena, 1, T0).code, "not_allowed");
});

test("a draw offer needs both sides to have moved, stands, and is capped at three per player", () => {
  const game = newGame({ control: "none" });
  assert.equal(G.draw(game, 1, "offer", T0).code, "not_allowed");
  play(game, "e2e4 e7e5");
  assert.deepEqual(G.draw(game, 1, "offer", T0 + 9000).event, { by: "white", action: "offer" });
  assert.equal(G.draw(game, 1, "offer", T0 + 9001).code, "not_allowed");
  assert.equal(G.draw(game, 1, "accept", T0 + 9002).code, "not_allowed");
  assert.deepEqual(G.draw(game, 2, "decline", T0 + 9003).event, { by: "black", action: "decline" });
  assert.equal(G.draw(game, 1, "offer", T0 + 9004).ok, true);
  assert.equal(G.draw(game, 2, "decline", T0 + 9005).ok, true);
  assert.equal(G.draw(game, 1, "offer", T0 + 9006).ok, true);
  assert.equal(G.draw(game, 2, "decline", T0 + 9007).ok, true);
  assert.equal(G.draw(game, 1, "offer", T0 + 9008).code, "not_allowed");
  assert.equal(G.draw(game, 2, "offer", T0 + 9009).ok, true);
});

test("an offer lapses when the opponent moves and agreement ends the game", () => {
  const second = newGame({ control: "none" });
  play(second, "e2e4 e7e5");
  G.draw(second, 2, "offer", T0 + 9000);
  const expired = G.applyMove(second, 1, 2, "g1f3", T0 + 9100);
  assert.equal(expired.drawExpiredBy, "black");
  assert.equal(second.drawOffer, null);

  const own = newGame({ control: "none" });
  play(own, "e2e4 e7e5");
  G.draw(own, 1, "offer", T0 + 9000);
  assert.equal(G.applyMove(own, 1, 2, "g1f3", T0 + 9100).drawExpiredBy, null);
  assert.deepEqual(own.drawOffer, { by: "white" });

  const third = newGame({ control: "none" });
  play(third, "e2e4 e7e5");
  G.draw(third, 1, "offer", T0 + 9000);
  assert.deepEqual(G.draw(third, 2, "accept", T0 + 9100).over, { result: "draw", reason: "agreement" });
});

test("phrases are limited to one per two seconds and twenty per game", () => {
  const game = newGame();
  assert.deepEqual(G.phrase(game, 1, "hello", T0 + 10000), { ok: true, by: "white" });
  assert.equal(G.phrase(game, 1, "thanks", T0 + 11999).code, "rate_limited");
  assert.equal(G.phrase(game, 2, "thanks", T0 + 11999).ok, true);
  assert.equal(G.phrase(game, 1, "free text", T0 + 12000).code, "bad_request");
  let now = T0 + 12000;
  let accepted = 1;
  for (let index = 0; index < 30; index += 1) {
    now += 2000;
    if (G.phrase(game, 1, "good_luck", now).ok) accepted += 1;
  }
  assert.equal(accepted, 20);
});

test("sixty seconds away loses by abandonment, fifty-nine do not", () => {
  const game = newGame();
  play(game, "e2e4 e7e5", T0, 100);
  G.setOnline(game, "black", false, T0 + 1000);
  assert.equal(G.awayMs(game, "black", T0 + 11000), 50000);
  assert.equal(G.sweep(game, T0 + 1000 + 59999), null);
  assert.deepEqual(G.sweep(game, T0 + 1000 + 60000), { result: "white", reason: "abandoned" });
});

test("ten seconds away and back changes nothing", () => {
  const game = newGame();
  play(game, "e2e4 e7e5", T0, 100);
  G.setOnline(game, "black", false, T0 + 1000);
  assert.equal(G.sweep(game, T0 + 11000), null);
  G.setOnline(game, "black", true, T0 + 11000);
  assert.equal(G.awayMs(game, "black", T0 + 12000), null);
  assert.equal(G.sweep(game, T0 + 80000), null);
  assert.equal(game.status, "active");
});

test("without a clock the away limit is five minutes", () => {
  const game = newGame({ control: "none" });
  play(game, "e2e4 e7e5", T0, 100);
  G.setOnline(game, "white", false, T0);
  assert.equal(G.sweep(game, T0 + 299999), null);
  assert.deepEqual(G.sweep(game, T0 + 300000), { result: "black", reason: "abandoned" });
});

test("fifteen minutes without a move ends a clockless game against the side to move", () => {
  const game = newGame({ control: "none" });
  play(game, "e2e4 e7e5", T0, 100);
  assert.equal(G.sweep(game, T0 + 100 + 899999), null);
  assert.deepEqual(G.sweep(game, T0 + 100 + 900000), { result: "black", reason: "abandoned" });
});

test("when both are away past the limit the one who left first loses", () => {
  const game = newGame();
  play(game, "e2e4 e7e5", T0, 100);
  G.setOnline(game, "black", false, T0 + 1000);
  G.setOnline(game, "white", false, T0 + 5000);
  assert.deepEqual(G.sweep(game, T0 + 70000), { result: "white", reason: "abandoned" });
});

test("abandonment against a side that cannot mate is a draw", () => {
  const game = positioned("4k3/8/8/8/8/8/8/R3K3 w - - 0 1", { control: "5+3" });
  G.setOnline(game, "white", false, T0);
  assert.deepEqual(G.sweep(game, T0 + 60000), { result: "draw", reason: "insufficient" });
});

test("a restored game is frozen until both are back and charges nobody for the downtime", () => {
  const original = newGame();
  play(original, "e2e4 e7e5 g1f3", T0, 1000);
  const savedAt = T0 + 10000;
  const record = JSON.parse(JSON.stringify(G.toRecord(original, savedAt)));
  const before = G.clockView(original, savedAt);

  const restartAt = savedAt + 600000;
  const game = G.fromRecord(record, limits, restartAt, true);
  assert.equal(game.status, "active");
  assert.equal(G.firstMoveMs(game, restartAt), null);
  assert.deepEqual(G.clockView(game, restartAt + 20000), { white: before.white, black: before.black, running: false });
  assert.equal(G.sweep(game, restartAt + 20000), null);

  G.setOnline(game, "white", true, restartAt + 3000);
  G.setOnline(game, "black", true, restartAt + 4000);
  assert.equal(G.sweep(game, restartAt + 5000), null);
  assert.equal(game.frozen, null);
  const after = G.clockView(game, restartAt + 8000);
  assert.equal(after.running, true);
  assert.equal(after.black, before.black - 3000);
  assert.equal(after.white, before.white);
});

test("a restored game with neither side back after the freeze is aborted", () => {
  const original = newGame();
  play(original, "e2e4 e7e5", T0, 1000);
  const record = JSON.parse(JSON.stringify(G.toRecord(original, T0 + 5000)));
  const game = G.fromRecord(record, limits, T0 + 100000, true);
  assert.equal(G.sweep(game, T0 + 100000 + 44999), null);
  assert.deepEqual(G.sweep(game, T0 + 100000 + 45000), { result: "aborted", reason: "aborted" });
});

test("a restored game with one side missing counts its absence from the end of the freeze", () => {
  const original = newGame();
  play(original, "e2e4 e7e5", T0, 1000);
  const record = JSON.parse(JSON.stringify(G.toRecord(original, T0 + 5000)));
  const restartAt = T0 + 100000;
  const game = G.fromRecord(record, limits, restartAt, true);
  G.setOnline(game, "white", true, restartAt + 1000);
  assert.equal(G.sweep(game, restartAt + 44999), null);
  assert.equal(G.sweep(game, restartAt + 45000), null);
  assert.equal(game.frozen, null);
  assert.equal(G.sweep(game, restartAt + 45000 + 59999), null);
  assert.deepEqual(G.sweep(game, restartAt + 45000 + 60000), { result: "white", reason: "abandoned" });
});

test("a restored game resets the first-move deadline to thirty seconds from the end of the freeze", () => {
  const original = newGame();
  const record = JSON.parse(JSON.stringify(G.toRecord(original, T0 + 25000)));
  const restartAt = T0 + 500000;
  const game = G.fromRecord(record, limits, restartAt, true);
  G.setOnline(game, "white", true, restartAt + 2000);
  G.setOnline(game, "black", true, restartAt + 2000);
  assert.equal(G.sweep(game, restartAt + 2000), null);
  assert.equal(G.firstMoveMs(game, restartAt + 2000), 30000);
});

test("a rollback record restores the position before a failed write", () => {
  const game = newGame();
  play(game, "e2e4 e7e5", T0, 100);
  const record = JSON.parse(JSON.stringify(G.toRecord(game, T0 + 1000)));
  G.applyMove(game, 1, 2, "g1f3", T0 + 2000);
  const restored = G.fromRecord(record, limits, T0 + 2000, false);
  assert.equal(restored.moves.length, 2);
  assert.equal(restored.chess.turn(), "w");
  assert.equal(G.applyMove(restored, 1, 2, "g1f3", T0 + 2100).ok, true);
});

test("the stored result carries the keys of the shared request example", () => {
  const game = newGame({ mode: "arena", arenaId: "5e8f6f0c-3b1a-4c1d-8a77-9a8b7c6d5e4f" });
  play(game, "e2e4 e7e5");
  G.resign(game, 2, T0 + 5000);
  const payload = G.resultPayload(game);
  assert.deepEqual(Object.keys(payload).sort(), Object.keys(contract.result_request).sort());
  assert.equal(payload.result, "white");
  assert.equal(payload.reason, "resign");
  assert.equal(payload.rated, true);
  assert.equal(payload.rating_class, "blitz");
  assert.deepEqual(payload.moves, ["e2e4", "e7e5"]);
  assert.equal(payload.ply_count, 2);
  assert.equal(payload.white_user_id, 1);
  assert.equal(payload.arena_id, "5e8f6f0c-3b1a-4c1d-8a77-9a8b7c6d5e4f");
  assert.equal(payload.ended_at, T0 + 5000);
});

test("friend and challenge games and clockless games are never rated", () => {
  assert.equal(newGame({ mode: "friend" }).rated, false);
  assert.equal(newGame({ mode: "challenge" }).rated, false);
  assert.equal(newGame({ mode: "quick", control: "none" }).rated, false);
  assert.equal(newGame({ mode: "quick", control: "10+0" }).ratingClass, "rapid");
  assert.equal(newGame({ mode: "quick", control: "10+0" }).rated, true);
});

test("the full state carries every field of the contract and no account id", () => {
  const game = newGame();
  play(game, "e2e4");
  const state = G.view(game, T0 + 1500, "white", (color) => ({ pid: game[color].pid, handle: game[color].handle, ratings: game[color].ratings, status: "playing" }));
  assert.deepEqual(
    Object.keys(state).sort(),
    ["arenaId", "black", "clock", "drawOfferBy", "fen", "firstMoveMs", "id", "mode", "moves", "presence", "ply", "rated", "ratingClass", "reason", "result", "status", "turn", "control", "white", "you"].sort(),
  );
  assert.equal(JSON.stringify(state).includes("uid"), false);
  assert.equal(state.turn, "black");
  assert.equal(state.firstMoveMs, 28500);
  assert.deepEqual(state.moves, [{ uci: "e2e4", san: "e4" }]);
});
