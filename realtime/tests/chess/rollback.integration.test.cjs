"use strict";

const assert = require("node:assert/strict");
const { test } = require("./support/gate.cjs");
const { inProcess, sleep, until } = require("./support/harness.cjs");

async function started(ctx, a, b) {
  await a.call("queue:join", { control: "5+3" });
  await b.call("queue:join", { control: "5+3" });
  const startedA = await until(() => a.events.find((entry) => entry.event === "game:start"), 6000, "game start");
  const id = startedA.body.id;
  const state = (await a.call("game:sync", { id })).data;
  return { id, white: state.you === "white" ? a : b, black: state.you === "white" ? b : a };
}

test("a failed write answers unavailable, rolls the move back and the same move works after recovery", async (t) => {
  const ctx = await inProcess(t);
  const a = await ctx.connect(1);
  const b = await ctx.connect(2);
  const game = await started(ctx, a, b);

  assert.deepEqual(await game.white.call("game:move", { id: game.id, ply: 0, uci: "e2e4" }), { ok: true, data: { ply: 1 } });
  const before = (await game.black.call("game:sync", { id: game.id })).data;
  const broadcasts = game.black.events.filter((entry) => entry.event === "game:move").length;

  ctx.failing.on = true;
  assert.deepEqual(await game.black.call("game:move", { id: game.id, ply: 1, uci: "e7e5" }), { ok: false, code: "unavailable" });
  ctx.failing.on = false;

  const after = (await game.black.call("game:sync", { id: game.id })).data;
  assert.equal(after.fen, before.fen);
  assert.equal(after.ply, 1);
  assert.equal(after.turn, "black");
  assert.deepEqual(after.clock.running, before.clock.running);
  assert.equal(game.black.events.filter((entry) => entry.event === "game:move").length, broadcasts);

  assert.deepEqual(await game.black.call("game:move", { id: game.id, ply: 1, uci: "e7e5" }), { ok: true, data: { ply: 2 } });
});

test("a failed write of a game-ending action leaves the game running", async (t) => {
  const ctx = await inProcess(t);
  const a = await ctx.connect(1);
  const b = await ctx.connect(2);
  const game = await started(ctx, a, b);
  await game.white.call("game:move", { id: game.id, ply: 0, uci: "e2e4" });
  await game.black.call("game:move", { id: game.id, ply: 1, uci: "e7e5" });

  ctx.failing.on = true;
  assert.deepEqual(await game.white.call("game:resign", { id: game.id }), { ok: false, code: "unavailable" });
  ctx.failing.on = false;
  const state = (await game.white.call("game:sync", { id: game.id })).data;
  assert.equal(state.status, "active");
  assert.equal(state.result, null);
  assert.equal(game.black.events.some((entry) => entry.event === "game:over"), false);
  await sleep(300);
  assert.equal(ctx.laravel.posts().length, 0);

  assert.equal((await game.white.call("game:resign", { id: game.id })).ok, true);
  await until(() => ctx.laravel.posts().length === 1, 4000, "post");
});

test("a game whose start cannot be written is not started", async (t) => {
  const ctx = await inProcess(t);
  const a = await ctx.connect(1);
  const b = await ctx.connect(2);
  ctx.failing.on = true;
  await a.call("queue:join", { control: "5+3" });
  await b.call("queue:join", { control: "5+3" });
  await sleep(1800);
  assert.equal(a.events.some((entry) => entry.event === "game:start"), false);
  assert.equal(ctx.server.health().games, 0);
  ctx.failing.on = false;
  await until(() => a.events.some((entry) => entry.event === "game:start"), 4000, "start after recovery");
  assert.equal(ctx.server.health().games, 1);
});
