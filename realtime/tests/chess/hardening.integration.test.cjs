"use strict";

const assert = require("node:assert/strict");
const { test } = require("./support/gate.cjs");
const { startStack, pair, sleep, until, mintToken, inProcess } = require("./support/harness.cjs");

async function tenGames(game) {
  const people = [game.white, game.black];
  let id = game.id;
  let starts = 1;

  while (starts < 10) {
    const [resigner, offerer] = starts % 2 === 0 ? people : [people[1], people[0]];
    assert.equal((await resigner.call("game:resign", { id })).ok, true);
    await offerer.waitFor("game:over", (body) => body.id === id);
    assert.equal((await offerer.call("game:rematch", { id, action: "offer" })).ok, true);
    await resigner.waitFor("game:rematch", (body) => body.id === id && body.action === "offer");
    assert.equal((await resigner.call("game:rematch", { id, action: "accept" })).ok, true);
    const next = await offerer.waitFor("game:start", (body) => body.id !== id && !offerer.all("game:start").slice(0, starts).some((old) => old.id === body.id));
    id = next.id;
    starts += 1;
    await sleep(120);
  }
  assert.equal(starts, 10);
  return { people, id };
}

test("a player cannot start more than ten casual games a minute, by any path", async (t) => {
  const stack = await startStack();
  t.after(() => stack.cleanup());
  const game = await pair(stack, 1, 2);
  const { people, id } = await tenGames(game);

  const [resigner, offerer] = people;
  assert.equal((await resigner.call("game:resign", { id })).ok, true);
  await offerer.waitFor("game:over", (body) => body.id === id);
  assert.deepEqual(await offerer.call("game:rematch", { id, action: "offer" }), { ok: false, code: "rate_limited" });
  await sleep(1100);
  assert.deepEqual(await offerer.call("game:rematch", { id, action: "offer" }), { ok: false, code: "rate_limited" });
  assert.deepEqual(await offerer.call("queue:join", { control: "5+3" }), { ok: false, code: "rate_limited" });
  const room = await resigner.call("room:create", { control: "5+3", color: "white" });
  assert.equal(room.ok, true);
  assert.deepEqual(await offerer.call("room:join", { code: room.data.code }), { ok: false, code: "rate_limited" });

  const fresh = await stack.connect(3);
  assert.deepEqual(await fresh.call("room:join", { code: room.data.code }), { ok: false, code: "unavailable" });
  assert.equal((await stack.health()).games, 0);
});

test("alternating tokens do not make the server broadcast the lobby to everybody", async (t) => {
  const stack = await startStack();
  t.after(() => stack.cleanup());
  const watcher = await stack.connect(1);
  const flipper = await stack.connect(2);
  await watcher.data("lobby:enter", { visible: true });
  await flipper.data("lobby:enter", { visible: true });
  await watcher.waitFor("lobby:state", (body) => body.count === 1);
  await sleep(1100);
  const before = watcher.count("lobby:state");

  const now = Math.floor(Date.now() / 1000);
  const open = mintToken(stack.person(2), { now, blocked: [] });
  const shut = mintToken(stack.person(2), { now, blocked: ["100001"] });
  for (let index = 0; index < 14; index += 1) {
    assert.equal((await flipper.call("session:refresh", { token: index % 2 === 0 ? shut : open })).ok, true);
  }
  assert.equal(watcher.count("lobby:state") - before <= 1, true, "watcher received " + (watcher.count("lobby:state") - before));
  const own = flipper.all("lobby:state");
  assert.equal(own.length >= 14, true);
});

test("a block stops phrases in either direction, in a running and a finished game", async (t) => {
  const stack = await startStack();
  t.after(() => stack.cleanup());
  const game = await pair(stack, 1, 2);
  assert.equal((await game.white.call("game:phrase", { id: game.id, code: "hello" })).ok, true);

  const blocker = game.white;
  const token = mintToken(blocker.person, { blocked: [game.black.person.pid] });
  assert.equal((await blocker.call("session:refresh", { token })).ok, true);
  await sleep(2100);
  assert.deepEqual(await game.black.call("game:phrase", { id: game.id, code: "thanks" }), { ok: false, code: "unavailable" });
  assert.deepEqual(await blocker.call("game:phrase", { id: game.id, code: "thanks" }), { ok: false, code: "unavailable" });

  await blocker.call("game:resign", { id: game.id });
  await game.black.waitFor("game:over");
  assert.deepEqual(await game.black.call("game:phrase", { id: game.id, code: "good_game" }), { ok: false, code: "unavailable" });
});

async function fourQueued(ctx) {
  const clients = [];
  for (const uid of [1, 2, 3, 4]) clients.push(await ctx.connect(uid));
  ctx.hold.arm();
  for (const client of clients) await client.call("queue:join", { control: "5+3" });
  await until(() => ctx.server.state.games.size === 1, 6000, "first pair stuck in its write");
  return clients;
}

test("a block that lands while an earlier pair is being written stops the later pair", async (t) => {
  const ctx = await inProcess(t);
  const clients = await fourQueued(ctx);
  const token = mintToken({ uid: 3, pid: "100003", handle: "player3", realName: "x", ratings: { blitz: [1000, 0], rapid: [1000, 0] } }, { blocked: ["100004"] });
  assert.equal((await clients[2].call("session:refresh", { token })).ok, true);
  ctx.hold.release();
  await until(() => clients[0].events.some((entry) => entry.event === "game:start"), 4000, "first pair starts");
  await sleep(1500);
  assert.equal(clients[2].events.some((entry) => entry.event === "game:start"), false);
  assert.equal(clients[3].events.some((entry) => entry.event === "game:start"), false);
  assert.equal(ctx.server.state.games.size, 1);
});

test("a queue:leave that lands while an earlier pair is being written stops the later pair", async (t) => {
  const ctx = await inProcess(t);
  const clients = await fourQueued(ctx);
  assert.equal((await clients[3].call("queue:leave", {})).ok, true);
  ctx.hold.release();
  await until(() => clients[0].events.some((entry) => entry.event === "game:start"), 4000, "first pair starts");
  await sleep(1500);
  assert.equal(clients[2].events.some((entry) => entry.event === "game:start"), false);
  assert.equal(clients[3].events.some((entry) => entry.event === "game:start"), false);
  assert.equal(ctx.server.state.games.size, 1);
});

test("the online list needs an explicit visible true, from lobby:enter and from lobby:visibility", async (t) => {
  const stack = await startStack();
  t.after(() => stack.cleanup());
  const viewer = await stack.connect(1);
  const subject = await stack.connect(2);
  const listed = async () => (await viewer.data("lobby:search", { q: "player2" })).players.length;

  await viewer.data("lobby:enter", { visible: true });
  await subject.data("lobby:enter", {});
  assert.equal(await listed(), 0);
  await subject.data("lobby:visibility", { visible: true });
  assert.equal(await listed(), 1);
  await subject.data("lobby:visibility", {});
  assert.equal(await listed(), 0);
  await subject.data("lobby:leave", {});
  await subject.data("lobby:enter", { visible: true });
  assert.equal(await listed(), 1);
});

test("a refused join leaves the owner's room code working", async (t) => {
  const stack = await startStack();
  t.after(() => stack.cleanup());
  const game = await pair(stack, 1, 2);
  const { people, id } = await tenGames(game);
  const [resigner, offerer] = people;
  assert.equal((await resigner.call("game:resign", { id })).ok, true);
  await offerer.waitFor("game:over", (body) => body.id === id);
  const room = await resigner.call("room:create", { control: "5+3", color: "white" });
  assert.equal(room.ok, true);

  const fresh = await stack.connect(3);
  assert.deepEqual(await fresh.call("room:join", { code: room.data.code }), { ok: false, code: "unavailable" });
  assert.equal(resigner.all("room:state").some((body) => body.code === null), false);

  const again = await stack.connect(4);
  assert.deepEqual(await again.call("room:join", { code: room.data.code }), { ok: false, code: "unavailable" });
});
