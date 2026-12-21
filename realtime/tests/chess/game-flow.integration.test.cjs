"use strict";

const assert = require("node:assert/strict");
const { test } = require("./support/gate.cjs");
const Redis = require("ioredis");
const { startStack, pair, playLine, sleep, until, containsKey } = require("./support/harness.cjs");
const { contract } = require("./support/contract.cjs");

const MATE = "f2f3 e7e5 g2g4 d8h4";

test("a quick match played to checkmate is stored once with the shared body and rated by Laravel", async (t) => {
  const stack = await startStack();
  t.after(() => stack.cleanup());
  const game = await pair(stack, 1, 2);

  const startA = game.a.all("game:start");
  assert.equal(startA.length, 1);
  assert.deepEqual(Object.keys(startA[0]), ["id"]);

  const state = await game.white.data("game:sync", { id: game.id });
  assert.equal(state.mode, "quick");
  assert.equal(state.rated, true);
  assert.equal(state.control, "5+3");
  assert.equal(state.ratingClass, "blitz");
  assert.equal(state.status, "active");
  assert.equal(state.ply, 0);
  assert.equal(state.turn, "white");
  assert.equal(state.you, "white");
  assert.deepEqual(state.clock, { white: 300000, black: 300000, running: false });
  assert.equal(state.fen, "rnbqkbnr/pppppppp/8/8/8/8/PPPPPPPP/RNBQKBNR w KQkq - 0 1");

  await playLine(game, MATE);
  const over = await game.black.waitFor("game:over");
  assert.deepEqual(over, { id: game.id, result: "black", reason: "checkmate" });

  const rating = await game.white.waitFor("game:rating");
  assert.deepEqual(rating, {
    id: game.id,
    note: "too_short",
    white: { before: 1000, after: 1000, delta: 0, games: 1 },
    black: { before: 1000, after: 1000, delta: 0, games: 1 },
  });

  const posts = stack.laravel.posts();
  assert.equal(posts.length, 1);
  assert.equal(posts[0].secret, "i".repeat(40));
  assert.deepEqual(Object.keys(posts[0].body).sort(), Object.keys(contract.result_request).sort());
  assert.equal(posts[0].body.id, game.id);
  assert.equal(posts[0].body.mode, "quick");
  assert.equal(posts[0].body.control, "5+3");
  assert.equal(posts[0].body.rated, true);
  assert.equal(posts[0].body.rating_class, "blitz");
  assert.equal(posts[0].body.result, "black");
  assert.equal(posts[0].body.reason, "checkmate");
  assert.deepEqual(posts[0].body.moves, ["f2f3", "e7e5", "g2g4", "d8h4"]);
  assert.equal(posts[0].body.ply_count, 4);
  assert.equal(posts[0].body.arena_id, null);
  assert.equal(posts[0].body.white_user_id, game.white.person.uid);
  assert.equal(posts[0].body.black_user_id, game.black.person.uid);
  assert.equal(Number.isInteger(posts[0].body.started_at), true);
  assert.equal(posts[0].body.ended_at >= posts[0].body.started_at, true);

  await sleep(600);
  assert.equal(stack.laravel.posts().length, 1);
  const finished = await game.white.data("game:sync", { id: game.id });
  assert.equal(finished.status, "over");
  assert.equal(finished.result, "black");
  assert.equal(finished.reason, "checkmate");
  assert.equal(finished.moves.length, 4);
});

test("illegal, out-of-turn, stale and foreign moves are refused and leave the state unchanged", async (t) => {
  const stack = await startStack();
  t.after(() => stack.cleanup());
  const game = await pair(stack, 1, 2);
  const stranger = await stack.connect(3);
  const before = await game.white.data("game:sync", { id: game.id });

  assert.deepEqual(await game.white.call("game:move", { id: game.id, ply: 0, uci: "e2e5" }), { ok: false, code: "illegal" });
  assert.deepEqual(await game.white.call("game:move", { id: game.id, ply: 0, uci: "--" }), { ok: false, code: "bad_request" });
  assert.deepEqual(await game.black.call("game:move", { id: game.id, ply: 0, uci: "e7e5" }), { ok: false, code: "not_your_turn" });
  assert.deepEqual(await game.white.call("game:move", { id: game.id, ply: 3, uci: "e2e4" }), { ok: false, code: "stale_ply" });
  assert.deepEqual(await stranger.call("game:move", { id: game.id, ply: 0, uci: "e2e4" }), { ok: false, code: "not_found" });
  assert.deepEqual(await stranger.call("game:sync", { id: game.id }), { ok: false, code: "not_found" });
  assert.deepEqual(await stranger.call("game:resign", { id: game.id }), { ok: false, code: "not_found" });
  assert.deepEqual(await game.white.call("game:move", { id: "not-a-game", ply: 0, uci: "e2e4" }), { ok: false, code: "not_found" });

  const after = await game.white.data("game:sync", { id: game.id });
  assert.equal(after.fen, before.fen);
  assert.equal(after.ply, 0);
  assert.equal(game.white.count("game:move"), 0);

  assert.deepEqual(await game.white.call("game:move", { id: game.id, ply: 0, uci: "e2e4q" }), { ok: true, data: { ply: 1 } });
  assert.deepEqual(await game.white.call("game:move", { id: game.id, ply: 0, uci: "e2e4q" }), { ok: true, data: { ply: 1 } });
  const moved = await game.black.data("game:sync", { id: game.id });
  assert.deepEqual(moved.moves, [{ uci: "e2e4", san: "e4" }]);
  assert.equal(game.black.count("game:move"), 1);
  const broadcast = game.black.all("game:move")[0];
  assert.deepEqual({ id: broadcast.id, ply: broadcast.ply, uci: broadcast.uci, san: broadcast.san }, { id: game.id, ply: 1, uci: "e2e4", san: "e4" });
  assert.equal(broadcast.clock.running, false);
  assert.equal(broadcast.firstMoveMs > 0 && broadcast.firstMoveMs <= 30000, true);
});

test("a second socket of the same account plays the game and is never paired with itself", async (t) => {
  const stack = await startStack();
  t.after(() => stack.cleanup());

  const first = await stack.connect(1);
  const twin = await stack.connect(1);
  await first.data("queue:join", { control: "5+3" });
  await twin.data("queue:join", { control: "5+3" });
  await sleep(1800);
  assert.equal((await stack.health()).games, 0);
  assert.equal(first.count("game:start"), 0);

  const room = await first.data("room:create", { control: "5+3", color: "white" });
  assert.match(room.code, /^[0-9]{6}$/);
  assert.deepEqual(await twin.call("room:join", { code: room.code }), { ok: false, code: "not_allowed" });

  await first.data("lobby:enter", { visible: true });
  await twin.data("lobby:enter", { visible: true });
  assert.deepEqual(await twin.call("challenge:send", { pid: stack.person(1).pid, control: "5+3", color: "white" }), { ok: false, code: "unavailable" });

  const other = await stack.connect(2);
  const joined = await other.call("room:join", { code: room.code });
  assert.equal(joined.ok, true);
  const started = await first.waitFor("game:start");
  await twin.waitFor("game:start");
  const state = await twin.data("game:sync", { id: started.id });
  assert.equal(state.you, "white");
  assert.deepEqual(await twin.call("game:move", { id: started.id, ply: 0, uci: "e2e4" }), { ok: true, data: { ply: 1 } });
  const seen = await first.waitFor("game:move");
  assert.equal(seen.uci, "e2e4");
  assert.equal(first.count("game:start"), 1);
});

test("a rematch swaps colours, is casual, and a block stops it", async (t) => {
  const stack = await startStack();
  t.after(() => stack.cleanup());
  const game = await pair(stack, 1, 2);
  await playLine(game, MATE);
  await game.white.waitFor("game:over");

  assert.equal((await game.white.call("game:rematch", { id: game.id, action: "offer" })).ok, true);
  assert.deepEqual(await game.white.call("game:rematch", { id: game.id, action: "offer" }), { ok: false, code: "not_allowed" });
  assert.deepEqual(await game.white.call("game:rematch", { id: game.id, action: "accept" }), { ok: false, code: "not_allowed" });
  const offered = await game.black.waitFor("game:rematch");
  assert.deepEqual(offered, { id: game.id, by: "white", action: "offer" });
  assert.equal((await game.black.call("game:rematch", { id: game.id, action: "accept" })).ok, true);

  const second = await game.white.waitFor("game:start", (body) => body.id !== game.id);
  assert.notEqual(second.id, game.id);
  const next = await game.white.data("game:sync", { id: second.id });
  assert.equal(next.mode, "challenge");
  assert.equal(next.rated, false);
  assert.equal(next.control, "5+3");
  assert.equal(next.you, "black");

  await game.white.call("game:resign", { id: second.id });
  await game.white.waitFor("game:over", (body) => body.id === second.id);
  const blocker = await stack.connect(1, { mint: { blocked: ["100002"] } });
  const rematchGame = await blocker.data("game:sync", { id: second.id });
  assert.equal(rematchGame.status, "over");
  assert.deepEqual(await blocker.call("game:rematch", { id: second.id, action: "offer" }), { ok: false, code: "unavailable" });
});

test("rematch offers expire", async (t) => {
  const stack = await startStack({ env: { CHESS_REMATCH_MS: "600" } });
  t.after(() => stack.cleanup());
  const game = await pair(stack, 1, 2);
  await game.white.call("game:resign", { id: game.id });
  await game.black.waitFor("game:over");
  await game.white.call("game:rematch", { id: game.id, action: "offer" });
  const expired = await game.black.waitFor("game:rematch", (body) => body.action === "expire", 4000);
  assert.deepEqual(expired, { id: game.id, by: "white", action: "expire" });
  assert.deepEqual(await game.black.call("game:rematch", { id: game.id, action: "accept" }), { ok: false, code: "not_allowed" });
});

test("draw offers, resignation, abort and phrases follow the rules", async (t) => {
  const stack = await startStack();
  t.after(() => stack.cleanup());
  const game = await pair(stack, 1, 2);

  assert.deepEqual(await game.white.call("game:draw", { id: game.id, action: "offer" }), { ok: false, code: "not_allowed" });
  assert.deepEqual(await game.white.call("game:phrase", { id: game.id, code: "free text" }), { ok: false, code: "bad_request" });
  assert.equal((await game.white.call("game:phrase", { id: game.id, code: "good_luck" })).ok, true);
  assert.deepEqual(await game.black.waitFor("game:phrase"), { id: game.id, by: "white", code: "good_luck" });
  assert.deepEqual(await game.white.call("game:phrase", { id: game.id, code: "hello" }), { ok: false, code: "rate_limited" });

  await playLine(game, "e2e4 e7e5");
  assert.deepEqual(await game.white.call("game:abort", { id: game.id }), { ok: false, code: "not_allowed" });

  assert.equal((await game.white.call("game:draw", { id: game.id, action: "offer" })).ok, true);
  assert.deepEqual(await game.black.waitFor("game:draw"), { id: game.id, by: "white", action: "offer" });
  assert.equal((await game.black.call("game:draw", { id: game.id, action: "decline" })).ok, true);
  assert.deepEqual(await game.white.waitFor("game:draw", (body) => body.action === "decline"), { id: game.id, by: "black", action: "decline" });

  assert.equal((await game.white.call("game:draw", { id: game.id, action: "offer" })).ok, true);
  assert.equal((await game.white.call("game:move", { id: game.id, ply: 2, uci: "g1f3" })).ok, true);
  assert.equal((await game.black.call("game:move", { id: game.id, ply: 3, uci: "b8c6" })).ok, true);
  assert.deepEqual(await game.white.waitFor("game:draw", (body) => body.action === "expire"), { id: game.id, by: "white", action: "expire" });
  assert.deepEqual(await game.black.call("game:draw", { id: game.id, action: "accept" }), { ok: false, code: "not_allowed" });
  assert.equal((await game.black.call("game:draw", { id: game.id, action: "offer" })).ok, true);
  assert.deepEqual(await game.black.call("game:draw", { id: game.id, action: "accept" }), { ok: false, code: "not_allowed" });
  assert.equal((await game.white.call("game:draw", { id: game.id, action: "accept" })).ok, true);
  assert.deepEqual(await game.white.waitFor("game:over"), { id: game.id, result: "draw", reason: "agreement" });
  await until(() => stack.laravel.posts().length === 1, 4000, "result post");
  assert.equal(stack.laravel.posts()[0].body.result, "draw");
  assert.equal(stack.laravel.posts()[0].body.reason, "agreement");
});

test("abort before both sides moved ends the game as aborted", async (t) => {
  const stack = await startStack();
  t.after(() => stack.cleanup());
  const game = await pair(stack, 1, 2);
  await game.white.call("game:move", { id: game.id, ply: 0, uci: "e2e4" });
  assert.equal((await game.black.call("game:abort", { id: game.id })).ok, true);
  assert.deepEqual(await game.white.waitFor("game:over"), { id: game.id, result: "aborted", reason: "aborted" });
  await until(() => stack.laravel.posts().length === 1, 4000, "aborted result post");
  assert.equal(stack.laravel.posts()[0].body.result, "aborted");
  assert.equal(stack.laravel.posts()[0].body.ply_count, 1);
  assert.deepEqual(await game.black.call("game:move", { id: game.id, ply: 1, uci: "e7e5" }), { ok: false, code: "game_over" });
});

test("a first move that never comes aborts a casual game and posts nothing for zero moves", async (t) => {
  const stack = await startStack({ env: { CHESS_FIRST_MOVE_MS: "700" } });
  t.after(() => stack.cleanup());
  const game = await pair(stack, 1, 2);
  assert.deepEqual(await game.white.waitFor("game:over", null, 4000), { id: game.id, result: "aborted", reason: "no_start" });
  await sleep(500);
  assert.equal(stack.laravel.posts().length, 0);
  assert.equal((await stack.health()).pending_results, 0);
});

test("the clock of a running game is on the wire in remaining milliseconds", async (t) => {
  const stack = await startStack();
  t.after(() => stack.cleanup());
  const game = await pair(stack, 1, 2, "5+3");
  await playLine(game, "e2e4 e7e5");
  const state = await game.white.data("game:sync", { id: game.id });
  assert.equal(state.clock.running, true);
  assert.equal(state.clock.white <= 300000 && state.clock.white > 290000, true);
  assert.equal(state.firstMoveMs, null);
});

test("a result is posted once even when the opponent's socket also receives it", async (t) => {
  const stack = await startStack();
  t.after(() => stack.cleanup());
  const game = await pair(stack, 1, 2);
  await game.white.call("game:resign", { id: game.id });
  await until(() => stack.laravel.posts().length === 1, 4000, "post");
  await sleep(700);
  assert.equal(stack.laravel.posts().length, 1);
  assert.equal(stack.laravel.posts()[0].body.result, "black");
  assert.equal(stack.laravel.posts()[0].body.reason, "resign");
  assert.equal(game.white.count("game:rating"), 1);
  assert.equal(game.black.count("game:rating"), 1);
});

test("Laravel down when a game ends: stored once after it returns, and the server tells the players then", async (t) => {
  const stack = await startStack();
  t.after(() => stack.cleanup());
  stack.laravel.state.mode = "down";
  const game = await pair(stack, 1, 2);
  await playLine(game, MATE);
  await game.white.waitFor("game:over");
  await until(async () => (await stack.health()).pending_results === 1, 3000, "one pending result");
  await sleep(900);
  assert.equal(stack.laravel.state.results.size, 0);
  assert.equal(game.white.count("game:rating"), 0);
  const state = await game.white.data("game:sync", { id: game.id });
  assert.equal(state.status, "over");

  const stored = stack.laravel.posts().length;
  stack.laravel.state.mode = "up";
  await until(() => stack.laravel.state.results.size === 1, 5000, "result stored");
  await game.white.waitFor("game:rating");
  await until(async () => (await stack.health()).pending_results === 0, 3000, "no pending results");
  const after = stack.laravel.posts().length;
  await sleep(900);
  assert.equal(stack.laravel.posts().length, after);
  assert.equal(stack.laravel.state.results.size, 1);
  assert.equal(after > stored, true);

  const redis = new Redis(stack.redis.port, "127.0.0.1");
  t.after(() => redis.quit());
  assert.equal(await redis.hlen("chess:v1:results"), 0);
});

test("a rejected result moves to the rejected hash and is not retried", async (t) => {
  const stack = await startStack();
  t.after(() => stack.cleanup());
  stack.laravel.state.status = 422;
  const game = await pair(stack, 1, 2);
  await playLine(game, MATE);
  await game.white.waitFor("game:over");
  const redis = new Redis(stack.redis.port, "127.0.0.1");
  t.after(() => redis.quit());
  await until(async () => (await redis.hlen("chess:v1:results:rejected")) === 1, 4000, "rejected hash");
  assert.equal(await redis.hlen("chess:v1:results"), 0);
  assert.equal((await redis.hkeys("chess:v1:results:rejected"))[0], game.id);
  const ttl = await redis.ttl("chess:v1:results:rejected");
  assert.ok(ttl > 2591000 && ttl <= 2592000, "rejected hash lifetime " + ttl);
  const calls = stack.laravel.posts().length;
  await sleep(800);
  assert.equal(stack.laravel.posts().length, calls);
  assert.equal((await stack.health()).pending_results, 0);
  await until(() => stack.server.logs.join("").includes("result rejected game=" + game.id), 3000, "rejection logged");
});

test("a result left in Redis by a stopped server is posted by the next one", async (t) => {
  const stack = await startStack();
  t.after(() => stack.cleanup());
  stack.laravel.state.mode = "down";
  const game = await pair(stack, 1, 2);
  await playLine(game, MATE);
  await game.white.waitFor("game:over");
  await until(async () => (await stack.health()).pending_results === 1, 3000, "pending");
  const exit = await stack.stopServer("SIGTERM");
  assert.equal(exit.code, 0);
  stack.laravel.state.mode = "up";
  await stack.startServer();
  await until(() => stack.laravel.state.results.size === 1, 6000, "stored after restart");
  assert.equal(stack.laravel.state.results.get(game.id).result, "black");
});

test("traffic captured from two players carries no account id, e-mail or account name", async (t) => {
  const stack = await startStack();
  t.after(() => stack.cleanup());
  const game = await pair(stack, 1, 2);
  await game.white.data("lobby:enter", { visible: true });
  await game.black.data("lobby:enter", { visible: true });
  await playLine(game, MATE);
  await game.white.waitFor("game:rating");
  await game.white.data("lobby:search", { q: "player" });

  const traffic = [...game.a.events, ...game.b.events].map((entry) => entry.body);
  assert.equal(traffic.length > 8, true);
  assert.deepEqual(containsKey(traffic, ["uid", "user_id", "email"]), []);
  const text = JSON.stringify(traffic);
  assert.equal(text.includes("Realname Secret"), false);
  assert.equal(JSON.stringify(await stack.health()).includes("uid"), false);
});
