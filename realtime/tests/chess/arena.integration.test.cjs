"use strict";

const assert = require("node:assert/strict");
const { test } = require("./support/gate.cjs");
const { startStack, sleep, until, containsKey } = require("./support/harness.cjs");

const ARENA = "5e8f6f0c-3b1a-4c1d-8a77-9a8b7c6d5e4f";

function open(stack, overrides = {}) {
  const now = Date.now();
  stack.laravel.state.arenas = [
    { id: ARENA, title: "Juma arenasi", time_control: "5+3", starts_at: now - 1000, ends_at: now + 20 * 60000, ...overrides },
  ];
}

async function enter(stack, uid) {
  const client = await stack.connect(uid);
  const watched = await until(async () => {
    const answer = await client.call("arena:watch", { id: ARENA });
    return answer.ok ? answer : null;
  }, 4000, "arena known to the server");
  assert.equal((await client.call("arena:join", { id: ARENA })).ok, true);
  return { client, watched };
}

function autoResign(client, loop) {
  client.socket.on("game:start", (body) => {
    if (loop.stopped) return;
    const call = client.call("game:resign", { id: body.id });
    loop.pending.add(call);
    call.catch(() => {}).finally(() => loop.pending.delete(call));
  });
}

test("four players are paired, results come back from Laravel and the standings equal its rows", async (t) => {
  const stack = await startStack();
  t.after(() => stack.cleanup());
  open(stack);
  const players = [];
  for (const uid of [1, 2, 3, 4]) players.push((await enter(stack, uid)).client);
  assert.deepEqual((await players[0].call("arena:watch", { id: ARENA })).data.joined, true);

  for (const client of players) await client.waitFor("game:start", null, 6000);
  const starts = players.map((client) => client.all("game:start")[0].id);
  assert.equal(new Set(starts).size, 2);
  for (const client of players) await client.call("arena:pause", { id: ARENA });

  const states = await Promise.all(players.map((client) => client.call("game:sync", { id: client.all("game:start")[0].id })));
  for (const state of states) {
    assert.equal(state.data.mode, "arena");
    assert.equal(state.data.rated, true);
    assert.equal(state.data.arenaId, ARENA);
  }
  assert.deepEqual(await players[0].call("game:abort", { id: players[0].all("game:start")[0].id }), { ok: false, code: "not_allowed" });

  for (const [index, state] of states.entries()) {
    if (state.data.you === "black") await players[index].call("game:resign", { id: state.data.id });
  }
  await until(() => stack.laravel.state.results.size === 2, 6000, "two results");
  for (const result of stack.laravel.state.results.values()) {
    assert.equal(result.mode, "arena");
    assert.equal(result.arena_id, ARENA);
    assert.equal(result.control, "5+3");
    assert.equal(result.rated, true);
    assert.equal(result.reason, "resign");
  }

  const expected = (await (await fetch(stack.laravel.url + "/api/chess/internal/arenas/" + ARENA + "/standings", { headers: { "X-Chess-Secret": "i".repeat(40) } })).json()).rows;
  assert.equal(expected.length, 4);
  assert.deepEqual(expected.map((row) => row.points), [2, 2, 0, 0]);

  const wanted = expected.map(({ user_id: _omitted, ...row }) => row);
  const seen = await players[0].waitFor("arena:state", (body) => JSON.stringify(body.rows) === JSON.stringify(wanted), 8000);
  assert.deepEqual(seen.rows, wanted);
  assert.equal(seen.status, "running");
  assert.equal(seen.title, "Juma arenasi");
  assert.equal(seen.control, "5+3");
  assert.equal(seen.joined, true);
  assert.equal(seen.paused, true);
  assert.equal(seen.searching, false);
  assert.equal(seen.endsInMs > 19 * 60000, true);
  assert.equal(seen.startsInMs, 0);

  const traffic = players.flatMap((client) => client.events.map((entry) => entry.body));
  assert.deepEqual(containsKey(traffic, ["uid", "user_id"]), []);

  const over = players[0].all("game:over").length;
  const lastGame = players[0].all("game:start")[0].id;
  assert.equal(over, 1);
  assert.deepEqual(await players[0].call("game:rematch", { id: lastGame, action: "offer" }), { ok: false, code: "not_allowed" });
});

test("with three players nobody sits out more than two games in a row", async (t) => {
  const stack = await startStack();
  t.after(() => stack.cleanup());
  open(stack);
  const clients = [];
  const loop = { stopped: false, pending: new Set() };
  for (const uid of [1, 2, 3]) {
    const { client } = await enter(stack, uid);
    autoResign(client, loop);
    clients.push(client);
  }
  const startsOf = () => clients.flatMap((client, index) => client.all("game:start").map((body, nth) => ({ index, id: body.id, nth })));
  await until(() => new Set(startsOf().map((entry) => entry.id)).size >= 7, 25000, "seven games");
  loop.stopped = true;
  await Promise.allSettled(Array.from(loop.pending));

  const games = [];
  for (const entry of startsOf()) {
    let game = games.find((item) => item.id === entry.id);
    if (!game) {
      game = { id: entry.id, players: new Set(), at: 0 };
      games.push(game);
    }
    game.players.add(entry.index);
  }
  const stamps = new Map();
  for (const client of clients) {
    for (const event of client.events) {
      if (event.event === "game:start") stamps.set(event.body.id, Math.min(stamps.get(event.body.id) || Infinity, event.at));
    }
  }
  games.sort((a, b) => stamps.get(a.id) - stamps.get(b.id));
  games.pop();
  const misses = [0, 0, 0];
  let worst = 0;
  for (const game of games) {
    assert.equal(game.players.size, 2);
    for (let index = 0; index < 3; index += 1) {
      if (game.players.has(index)) misses[index] = 0;
      else {
        misses[index] += 1;
        worst = Math.max(worst, misses[index]);
      }
    }
  }
  assert.equal(worst <= 2, true, "a player sat out " + worst + " games in a row");
  assert.equal(games.every((game) => game.players.size === 2), true);
  assert.equal(clients.every((client) => client.count("game:start") >= 3), true);
});

test("only members who watch the arena are paired, and a member who pauses is not", async (t) => {
  const stack = await startStack();
  t.after(() => stack.cleanup());
  open(stack);
  const watcher = (await enter(stack, 1)).client;
  const quiet = await stack.connect(2);
  const joined = await (async () => {
    await until(async () => (await watcher.call("arena:watch", { id: ARENA })).ok, 4000, "arena");
    return quiet.call("arena:join", { id: ARENA });
  })();
  assert.equal(joined.ok, true);
  await sleep(1500);
  assert.equal(watcher.count("game:start"), 0);
  assert.equal(quiet.count("game:start"), 0);

  assert.equal((await quiet.call("arena:watch", { id: ARENA })).ok, true);
  await watcher.waitFor("game:start", null, 5000);
  await quiet.waitFor("game:start");
  assert.equal(quiet.count("game:start"), 1);
});

test("a missed first move loses the arena game and pauses that player", async (t) => {
  const stack = await startStack({ env: { CHESS_FIRST_MOVE_MS: "800" } });
  t.after(() => stack.cleanup());
  open(stack);
  const a = (await enter(stack, 1)).client;
  const b = (await enter(stack, 2)).client;
  const startA = await a.waitFor("game:start", null, 5000);
  const state = (await a.call("game:sync", { id: startA.id })).data;
  const missing = state.you === "white" ? a : b;
  const other = missing === a ? b : a;

  const over = await other.waitFor("game:over", null, 4000);
  assert.deepEqual(over, { id: startA.id, result: "black", reason: "no_start" });
  await until(() => stack.laravel.state.results.size === 1, 4000, "stored");
  assert.equal(stack.laravel.state.results.get(startA.id).reason, "no_start");
  assert.equal(stack.laravel.state.results.get(startA.id).mode, "arena");

  const paused = await missing.waitFor("arena:state", (body) => body.paused === true && body.searching === false, 6000);
  assert.equal(paused.joined, true);
  await sleep(1200);
  assert.equal(other.count("game:start"), 1);
  assert.equal(missing.count("game:start"), 1);
});

test("a cancelled arena stops pairing and tells its watchers, a failed poll keeps the last list", async (t) => {
  const stack = await startStack();
  t.after(() => stack.cleanup());
  open(stack, { starts_at: Date.now() + 2500 });
  const a = (await enter(stack, 1)).client;
  const b = (await enter(stack, 2)).client;
  const upcoming = await a.data("arena:watch", { id: ARENA });
  assert.equal(upcoming.status, "upcoming");
  assert.equal(upcoming.startsInMs > 1000 && upcoming.startsInMs <= 2500, true);

  stack.laravel.state.arenaFailing = true;
  await sleep(700);
  assert.equal((await b.call("arena:watch", { id: ARENA })).ok, true);

  stack.laravel.state.arenaFailing = false;
  stack.laravel.state.arenas = [];
  const cancelled = await a.waitFor("arena:state", (body) => body.status === "cancelled", 4000);
  assert.equal(cancelled.joined, true);
  await sleep(3200);
  assert.equal(a.count("game:start"), 0);
  assert.equal(b.count("game:start"), 0);
});

test("joining is closed more than ten minutes before the start, and nothing is paired in the last minute", async (t) => {
  const stack = await startStack();
  t.after(() => stack.cleanup());
  open(stack, { starts_at: Date.now() + 30 * 60000, ends_at: Date.now() + 90 * 60000 });
  const early = await stack.connect(1);
  await until(async () => (await early.call("arena:watch", { id: ARENA })).ok, 4000, "arena");
  assert.deepEqual(await early.call("arena:join", { id: ARENA }), { ok: false, code: "not_allowed" });
  assert.deepEqual(await early.call("arena:join", { id: "00000000-0000-4000-8000-000000000000" }), { ok: false, code: "not_found" });

  open(stack, { starts_at: Date.now() - 10 * 60000, ends_at: Date.now() + 40000 });
  await sleep(600);
  const a = (await enter(stack, 2)).client;
  const b = (await enter(stack, 3)).client;
  await sleep(1500);
  assert.equal(a.count("game:start"), 0);
  assert.equal(b.count("game:start"), 0);
});

test("arena membership survives a restart and a restored arena game is back in its arena", async (t) => {
  const stack = await startStack({ env: { CHESS_FREEZE_MS: "5000" } });
  t.after(() => stack.cleanup());
  open(stack);
  const a = (await enter(stack, 1)).client;
  const b = (await enter(stack, 2)).client;
  const start = await a.waitFor("game:start", null, 5000);
  await b.waitFor("game:start");
  await stack.restart("SIGTERM");
  const again = await stack.connect(1);
  assert.equal(again.all("session:state")[0].activeGameId, start.id);
  const state = (await again.call("game:sync", { id: start.id })).data;
  assert.equal(state.arenaId, ARENA);
  assert.equal(state.mode, "arena");
  const watched = await until(async () => {
    const answer = await again.call("arena:watch", { id: ARENA });
    return answer.ok ? answer : null;
  }, 4000, "arena after restart");
  assert.equal(watched.data.joined, true);
});
