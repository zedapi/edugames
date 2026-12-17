"use strict";

const assert = require("node:assert/strict");
const { test } = require("./support/gate.cjs");
const { startStack, inProcess, pair, playLine, sleep, until } = require("./support/harness.cjs");

const ARENA = "5e8f6f0c-3b1a-4c1d-8a77-9a8b7c6d5e4f";

test("a result Laravel refuses still settles the players with an empty rating message", async (t) => {
  const stack = await startStack();
  t.after(() => stack.cleanup());
  stack.laravel.state.status = 422;
  const game = await pair(stack, 1, 2);
  await game.white.call("game:move", { id: game.id, ply: 0, uci: "f2f3" });
  await game.black.call("game:move", { id: game.id, ply: 1, uci: "e7e5" });
  await game.white.call("game:move", { id: game.id, ply: 2, uci: "g2g4" });
  await game.black.call("game:move", { id: game.id, ply: 3, uci: "d8h4" });
  for (const client of [game.white, game.black]) {
    const rating = await client.waitFor("game:rating", (body) => body.id === game.id, 4000);
    assert.deepEqual(rating, { id: game.id, note: "rejected", white: null, black: null });
  }
  const again = await game.white.call("game:sync", { id: game.id });
  assert.equal(again.ok, true);
  await until(() => game.white.all("game:rating").length >= 2, 4000, "rating re-sent on sync");
});

test("a viewer inside the top hundred is listed once and one below it is appended", async (t) => {
  const stack = await startStack();
  t.after(() => stack.cleanup());
  const now = Date.now();
  stack.laravel.state.arenas = [{ id: ARENA, title: "Juma arenasi", time_control: "5+3", starts_at: now - 1000, ends_at: now + 20 * 60000 }];
  const rows = [];
  for (let rank = 1; rank <= 101; rank += 1) {
    rows.push({ user_id: rank, pid: "10" + String(rank).padStart(4, "0"), handle: "player" + rank, rank, points: 200 - rank, games: 1, wins: 1, draws: 0, losses: 0, streak: 1, performance: null, last: [1] });
  }
  stack.laravel.state.standingsRows = rows;

  async function watch(uid) {
    const client = await stack.connect(uid);
    return until(async () => {
      const answer = await client.call("arena:watch", { id: ARENA });
      return answer.ok && answer.data.rows.length > 0 ? answer.data : null;
    }, 6000, "arena with standings");
  }

  const top = await watch(1);
  assert.equal(top.rows.length, 100);
  assert.equal(top.rows.filter((row) => row.handle === "player1").length, 1);
  const low = await watch(101);
  assert.equal(low.rows.length, 101);
  assert.equal(low.rows[100].handle, "player101");
});

test("a late finish write after the result was posted does not queue the result again", async (t) => {
  const ctx = await inProcess(t, { env: { CHESS_AWAY_LIMIT_MS: "700" } });
  const a = await ctx.connect(1);
  const b = await ctx.connect(2);
  await a.call("queue:join", { control: "5+3" });
  await b.call("queue:join", { control: "5+3" });
  const startA = await until(() => a.events.find((entry) => entry.event === "game:start"), 6000, "game start");
  const id = startA.body.id;
  const state = (await a.call("game:sync", { id })).data;
  const white = state.you === "white" ? a : b;
  const black = state.you === "white" ? b : a;
  assert.equal((await white.call("game:move", { id, ply: 0, uci: "e2e4" })).ok, true);
  assert.equal((await black.call("game:move", { id, ply: 1, uci: "e7e5" })).ok, true);

  ctx.failing.on = true;
  white.socket.disconnect();
  await until(() => ctx.laravel.posts().length === 1, 6000, "result posted");
  ctx.failing.on = false;
  await sleep(2500);
  assert.equal(await ctx.redis.hlen("chess:v1:results"), 0);
  assert.equal(ctx.server.health().pending_results, 0);
});
