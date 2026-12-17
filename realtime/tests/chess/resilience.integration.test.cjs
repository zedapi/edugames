"use strict";

const assert = require("node:assert/strict");
const { test } = require("./support/gate.cjs");
const Redis = require("ioredis");
const { startStack, pair, playLine, sleep, until } = require("./support/harness.cjs");

const LINE = "e2e4 e7e5 g1f3 b8c6";

test("a short disconnect keeps the game on the right position and shows the countdown to the opponent", async (t) => {
  const stack = await startStack({ env: { CHESS_AWAY_LIMIT_MS: "2500" } });
  t.after(() => stack.cleanup());
  const game = await pair(stack, 1, 2);
  await playLine(game, LINE);
  const before = await game.white.data("game:sync", { id: game.id });

  game.black.close();
  const away = await game.white.waitFor("game:presence", (body) => body.online === false);
  assert.deepEqual({ id: away.id, color: away.color, online: away.online }, { id: game.id, color: "black", online: false });
  assert.equal(away.awayMs > 1500 && away.awayMs <= 2500, true);

  await sleep(700);
  const back = await stack.connect(game.black.person.uid);
  assert.equal(back.all("session:state")[0].activeGameId, game.id);
  const online = await game.white.waitFor("game:presence", (body) => body.online === true);
  assert.deepEqual({ color: online.color, awayMs: online.awayMs }, { color: "black", awayMs: null });

  const state = await back.data("game:sync", { id: game.id });
  assert.equal(state.fen, before.fen);
  assert.deepEqual(state.moves, before.moves);
  assert.equal(state.status, "active");
  assert.deepEqual(await game.white.call("game:move", { id: game.id, ply: 4, uci: "f1c4" }), { ok: true, data: { ply: 5 } });
  await sleep(2200);
  assert.equal((await game.white.data("game:sync", { id: game.id })).status, "active");
});

test("an absence past the limit loses by abandonment", async (t) => {
  const stack = await startStack({ env: { CHESS_AWAY_LIMIT_MS: "1500" } });
  t.after(() => stack.cleanup());
  const game = await pair(stack, 1, 2);
  await playLine(game, LINE);
  game.black.close();
  const over = await game.white.waitFor("game:over", null, 6000);
  assert.deepEqual(over, { id: game.id, result: "white", reason: "abandoned" });
  await until(() => stack.laravel.posts().length === 1, 4000, "post");
  assert.equal(stack.laravel.posts()[0].body.reason, "abandoned");
  assert.equal(stack.laravel.posts()[0].body.result, "white");
});

test("a game survives SIGTERM and a start: same position, same clocks, and it can be finished and stored", async (t) => {
  const stack = await startStack({ env: { CHESS_FREEZE_MS: "6000" } });
  t.after(() => stack.cleanup());
  const game = await pair(stack, 1, 2);
  await playLine(game, LINE);
  await sleep(1500);
  const before = await game.white.data("game:sync", { id: game.id });
  assert.equal(before.clock.running, true);

  const exit = await stack.restart("SIGTERM");
  assert.equal(exit.code, 0);
  assert.equal(game.white.disconnects.length > 0 || !game.white.socket.connected, true);
  const exposed = await stack.health();
  assert.equal(exposed.rooms, 0);
  assert.equal(exposed.games, 1);

  const white = await stack.connect(game.white.person.uid);
  const frozen = await white.data("game:sync", { id: game.id });
  assert.equal(frozen.fen, before.fen);
  assert.deepEqual(frozen.moves, before.moves);
  assert.equal(frozen.status, "active");
  assert.equal(Math.abs(frozen.clock.white - before.clock.white) <= 1000, true);
  assert.equal(Math.abs(frozen.clock.black - before.clock.black) <= 1000, true);
  assert.equal(frozen.clock.running, false);
  assert.equal(frozen.firstMoveMs, null);
  await sleep(700);
  const still = await white.data("game:sync", { id: game.id });
  assert.deepEqual(still.clock, frozen.clock);
  const refused = await white.call("game:move", { id: game.id, ply: 4, uci: "f1c4" });
  assert.deepEqual(refused, { ok: false, code: "unavailable" });

  const black = await stack.connect(game.black.person.uid);
  const resumed = await white.waitFor("game:state", null, 4000);
  assert.equal(resumed.clock.running, true);
  assert.equal(resumed.you, "white");
  assert.equal((await black.waitFor("game:state", null, 4000)).you, "black");

  assert.equal((await white.data("game:sync", { id: game.id })).ply, 4);
  const youWhite = (await white.data("game:sync", { id: game.id })).you === "white";
  const finish = youWhite ? { white, black } : { white: black, black: white };
  const rest = "f1c4 g8f6 d2d3 d7d6";
  let at = 4;
  for (const uci of rest.split(" ")) {
    const side = at % 2 === 0 ? finish.white : finish.black;
    const answer = await side.call("game:move", { id: game.id, ply: at, uci });
    assert.equal(answer.ok, true, JSON.stringify(answer));
    at = answer.data.ply;
  }
  await finish.white.call("game:resign", { id: game.id });
  await until(() => stack.laravel.state.results.size === 1, 5000, "stored after restart");
  const stored = stack.laravel.state.results.get(game.id);
  assert.equal(stored.result, "black");
  assert.equal(stored.reason, "resign");
  assert.equal(stored.moves.length, 8);
  assert.equal(stored.moves.slice(0, 4).join(" "), LINE);
  assert.equal(stack.laravel.posts().length, 1);
});

test("a restart with nobody coming back aborts the game after the freeze", async (t) => {
  const stack = await startStack({ env: { CHESS_FREEZE_MS: "900" } });
  t.after(() => stack.cleanup());
  const game = await pair(stack, 1, 2);
  await playLine(game, LINE);
  game.a.close();
  game.b.close();
  await sleep(100);
  await stack.restart("SIGTERM");
  await until(async () => (await stack.health()).games === 0, 5000, "game closed");
  await until(() => stack.laravel.state.results.size === 1, 6000, "aborted result");
  assert.equal(stack.laravel.state.results.get(game.id).result, "aborted");
  assert.equal(stack.laravel.state.results.get(game.id).reason, "aborted");
});

test("a game record in Redis holds the move list and is dropped when the result is queued", async (t) => {
  const stack = await startStack();
  t.after(() => stack.cleanup());
  const game = await pair(stack, 1, 2);
  await playLine(game, "e2e4 e7e5");
  const redis = new Redis(stack.redis.port, "127.0.0.1");
  t.after(() => redis.quit());
  const record = JSON.parse(await redis.get("chess:v1:game:" + game.id));
  assert.deepEqual(record.moves, ["e2e4", "e7e5"]);
  assert.equal(record.mode, "quick");
  assert.equal(record.control, "5+3");
  assert.equal((await redis.ttl("chess:v1:game:" + game.id)) > 86000, true);
  assert.deepEqual(await redis.smembers("chess:v1:games"), [game.id]);

  stack.laravel.state.mode = "down";
  await game.white.call("game:resign", { id: game.id });
  await game.black.waitFor("game:over");
  assert.equal(await redis.exists("chess:v1:game:" + game.id), 0);
  assert.deepEqual(await redis.smembers("chess:v1:games"), []);
  assert.equal(await redis.hexists("chess:v1:results", game.id), 1);
});

test("the server exits non-zero when Redis is unreachable at start", async (t) => {
  const { freePort } = require("./support/harness.cjs");
  const { spawn } = require("node:child_process");
  const path = require("node:path");
  const port = await freePort();
  const deadRedis = await freePort();
  const proc = spawn("node", [path.resolve(__dirname, "../../chess-server.cjs")], {
    env: {
      PATH: process.env.PATH,
      CHESS_PORT: String(port),
      CHESS_TOKEN_SECRET: "t".repeat(40),
      CHESS_INTERNAL_SECRET: "i".repeat(40),
      REDIS_PORT: String(deadRedis),
    },
    cwd: "/tmp",
    stdio: "ignore",
  });
  const code = await new Promise((resolve) => proc.once("exit", resolve));
  t.after(() => proc.kill());
  assert.equal(code, 1);
});
