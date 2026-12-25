"use strict";

const assert = require("node:assert/strict");
const { test } = require("./support/gate.cjs");
const { startStack, sleep, until, mintToken } = require("./support/harness.cjs");

const nowSec = () => Math.floor(Date.now() / 1000);

test("a token for another audience, another secret or without an account is refused at the handshake", async (t) => {
  const stack = await startStack();
  t.after(() => stack.cleanup());
  const person = stack.person(1);
  const nested = Object.fromEntries(Object.getOwnPropertyNames(Object.prototype).map((name) => [name, {}]));

  for (const token of [
    mintToken(person, { aud: "online-game" }),
    mintToken(person, { secret: "x".repeat(40) }),
    mintToken({ ...person, uid: 0 }),
    mintToken({ ...person, pid: "" }),
    "",
    {},
    nested,
    [nested],
    5,
  ]) {
    const client = stack.raw(1, { token });
    await until(() => client.connectError, 4000, "refusal");
    assert.equal(client.connectError.message, "unauthorized");
    assert.equal(client.socket.connected, false);
  }
  const good = await stack.connect(1);
  assert.equal(good.socket.connected, true);
});

test("session:state names the account by public id and carries no internal id", async (t) => {
  const stack = await startStack();
  t.after(() => stack.cleanup());
  const client = await stack.connect(7, { person: { handle: "queen.of.7", ratings: { blitz: [1210, 12], rapid: [1000, 0] } } });
  const state = client.all("session:state")[0];
  assert.deepEqual(state, {
    you: { pid: "100007", handle: "queen.of.7", ratings: { blitz: [1210, 12], rapid: [1000, 0] }, status: "available" },
    activeGameId: null,
    queue: null,
    room: null,
  });
});

test("a block is effective at once after session:refresh, in both directions", async (t) => {
  const stack = await startStack();
  t.after(() => stack.cleanup());
  const blocker = await stack.connect(1);
  const blocked = await stack.connect(2);
  await blocker.data("lobby:enter", { visible: true });
  await blocked.data("lobby:enter", { visible: true });

  assert.deepEqual((await blocker.data("lobby:search", { q: "player2" })).players.map((player) => player.pid), ["100002"]);
  assert.deepEqual((await blocked.data("lobby:search", { q: "player1" })).players.map((player) => player.pid), ["100001"]);

  const open = await blocked.data("challenge:send", { pid: "100001", control: "5+3", color: "white" });
  await blocker.waitFor("challenge:incoming");
  assert.equal(typeof open.id, "string");

  const token = mintToken(stack.person(1), { blocked: ["100002"] });
  assert.deepEqual(await blocker.call("session:refresh", { token }), { ok: true, data: {} });

  const closed = await blocked.waitFor("challenge:closed");
  assert.deepEqual(closed, { id: open.id, why: "unavailable" });
  assert.deepEqual((await blocker.data("lobby:search", { q: "player2" })).players, []);
  assert.deepEqual((await blocked.data("lobby:search", { q: "player1" })).players, []);
  assert.deepEqual(await blocker.call("challenge:send", { pid: "100002", control: "5+3", color: "white" }), { ok: false, code: "unavailable" });
  assert.deepEqual(await blocked.call("challenge:send", { pid: "100001", control: "5+3", color: "white" }), { ok: false, code: "unavailable" });

  const room = await blocker.data("room:create", { control: "10+0", color: "white" });
  assert.deepEqual(await blocked.call("room:join", { code: room.code }), { ok: false, code: "unavailable" });

  await blocker.data("queue:join", { control: "5+3" });
  await blocked.data("queue:join", { control: "5+3" });
  await sleep(1800);
  assert.equal(blocker.count("game:start"), 0);
  assert.equal(blocked.count("game:start"), 0);

  const lobby = blocked.all("lobby:state").pop();
  assert.deepEqual(lobby.players.map((player) => player.pid), []);
});

test("a block held only by the other side keeps the pair apart and a stale token does not undo a block", async (t) => {
  const stack = await startStack();
  t.after(() => stack.cleanup());
  const older = nowSec() - 20;
  const a = await stack.connect(1, { mint: { now: older } });
  const b = await stack.connect(2, { mint: { blocked: ["100001"] } });

  await a.data("queue:join", { control: "10+0" });
  await b.data("queue:join", { control: "10+0" });
  await sleep(1800);
  assert.equal(a.count("game:start"), 0);

  const blocksFresh = mintToken(stack.person(1), { blocked: ["100003"] });
  assert.equal((await a.call("session:refresh", { token: blocksFresh })).ok, true);
  const stale = mintToken(stack.person(1), { now: older - 5, blocked: [] });
  assert.equal((await a.call("session:refresh", { token: stale })).ok, true);
  const c = await stack.connect(3);
  await a.data("lobby:enter", { visible: true });
  await c.data("lobby:enter", { visible: true });
  assert.deepEqual((await a.data("lobby:search", { q: "player3" })).players, []);

  const olderTab = await stack.connect(1, { mint: { now: older - 30, blocked: [] } });
  await olderTab.data("lobby:enter", { visible: true });
  assert.deepEqual((await olderTab.data("lobby:search", { q: "player3" })).players, []);
  assert.deepEqual((await c.data("lobby:search", { q: "player1" })).players, []);
});

test("ratings that came in a result are kept until a later token arrives", async (t) => {
  const stack = await startStack();
  t.after(() => stack.cleanup());
  const a = await stack.connect(1);
  const b = await stack.connect(2);
  await a.data("queue:join", { control: "10+0" });
  await b.data("queue:join", { control: "10+0" });
  const start = await a.waitFor("game:start");
  await b.waitFor("game:start");
  const sync = await a.data("game:sync", { id: start.id });
  const loser = sync.you === "white" ? a : b;
  const winner = loser === a ? b : a;
  for (let ply = 0; ply < 10; ply += 1) {
    const mover = ply % 2 === 0 ? (sync.you === "white" ? a : b) : sync.you === "white" ? b : a;
    const line = ["e2e4", "e7e5", "g1f3", "b8c6", "f1c4", "g8f6", "d2d3", "f8c5", "c1g5", "d7d6"];
    const answer = await mover.call("game:move", { id: start.id, ply, uci: line[ply] });
    assert.equal(answer.ok, true, JSON.stringify(answer));
  }
  await loser.call("game:resign", { id: start.id });
  const rating = await winner.waitFor("game:rating");
  assert.equal(rating.note, null);
  const winnerSide = sync.you === "white" ? (winner === a ? "white" : "black") : winner === a ? "black" : "white";
  assert.deepEqual(rating[winnerSide], { before: 1000, after: 1016, delta: 16, games: 1 });

  const stale = mintToken(stack.person(winner.person.uid), { now: nowSec() - 3, ratings: { blitz: [1000, 0], rapid: [1000, 0] } });
  assert.equal((await winner.call("session:refresh", { token: stale })).ok, true);
  const again = await stack.connect(winner.person.uid, { mint: { now: nowSec() - 3, ratings: { blitz: [1000, 0], rapid: [1000, 0] } } });
  assert.deepEqual(again.all("session:state")[0].you.ratings.rapid, [1016, 1]);

  const later = await stack.connect(winner.person.uid, { mint: { now: nowSec() + 2, ratings: { blitz: [1000, 0], rapid: [1500, 40] } } });
  assert.deepEqual(later.all("session:state")[0].you.ratings.rapid, [1500, 40]);
});

test("the lobby lists visible players, hides the switched-off ones and is searchable only by 2 to 32 characters", async (t) => {
  const stack = await startStack();
  t.after(() => stack.cleanup());
  const viewer = await stack.connect(1);
  const visible = await stack.connect(2);
  const hidden = await stack.connect(3);
  await stack.connect(4);

  const empty = await viewer.data("lobby:enter", { visible: true });
  assert.deepEqual(empty, { players: [], count: 0 });
  await visible.data("lobby:enter", { visible: true });
  await hidden.data("lobby:enter", { visible: false });

  const body = await viewer.waitFor("lobby:state", (state) => state.count === 1, 4000);
  assert.deepEqual(body.players, [{ pid: "100002", handle: "player2", ratings: { blitz: [1000, 0], rapid: [1000, 0] }, status: "available" }]);

  assert.deepEqual((await viewer.data("lobby:search", { q: "PLAYER" })).players.map((player) => player.pid), ["100002"]);
  assert.deepEqual(await viewer.call("lobby:search", { q: "p" }), { ok: false, code: "bad_request" });
  assert.deepEqual(await viewer.call("lobby:search", { q: "x".repeat(33) }), { ok: false, code: "bad_request" });
  assert.deepEqual((await viewer.data("lobby:search", { q: "player3" })).players, []);

  await hidden.data("lobby:visibility", { visible: true });
  assert.deepEqual((await viewer.data("lobby:search", { q: "player3" })).players.map((player) => player.pid), ["100003"]);
  await visible.data("lobby:leave", {});
  assert.deepEqual((await viewer.data("lobby:search", { q: "player2" })).players, []);
});

test("a challenge reaches only a listed player, expires, can be declined with a cooldown and starts a casual game", async (t) => {
  const stack = await startStack({ env: { CHESS_CHALLENGE_MS: "900", CHESS_DECLINE_COOLDOWN_MS: "1500" } });
  t.after(() => stack.cleanup());
  const a = await stack.connect(1);
  const b = await stack.connect(2);
  const c = await stack.connect(3);
  await a.data("lobby:enter", { visible: true });
  await b.data("lobby:enter", { visible: true });

  const d = await stack.connect(4);
  assert.deepEqual(await d.call("challenge:send", { pid: "100003", control: "5+3", color: "white" }), { ok: false, code: "unavailable" });
  assert.deepEqual(await d.call("challenge:send", { pid: "999999", control: "5+3", color: "white" }), { ok: false, code: "unavailable" });
  assert.deepEqual(await d.call("challenge:send", { pid: "100002", control: "7+7", color: "white" }), { ok: false, code: "bad_request" });
  const sent = await a.data("challenge:send", { pid: "100002", control: "3+2", color: "white" });
  assert.equal(sent.remainingMs, 900);
  const incoming = await b.waitFor("challenge:incoming");
  assert.equal(incoming.id, sent.id);
  assert.equal(incoming.control, "3+2");
  assert.equal(incoming.color, "black");
  assert.equal(incoming.from.pid, "100001");
  assert.equal(incoming.remainingMs, 900);
  assert.deepEqual(await a.call("challenge:send", { pid: "100002", control: "3+2", color: "white" }), { ok: false, code: "unavailable" });
  assert.deepEqual(await b.call("challenge:send", { pid: "100001", control: "3+2", color: "white" }), { ok: false, code: "unavailable" });
  assert.deepEqual(await c.call("challenge:respond", { id: sent.id, accept: true }), { ok: false, code: "not_found" });

  assert.deepEqual(await a.waitFor("challenge:closed", null, 4000), { id: sent.id, why: "expired" });
  assert.deepEqual(await b.call("challenge:respond", { id: sent.id, accept: true }), { ok: false, code: "not_found" });

  const declined = await a.data("challenge:send", { pid: "100002", control: "5+3", color: "random" });
  assert.equal((await b.call("challenge:respond", { id: declined.id, accept: false })).ok, true);
  assert.deepEqual(await a.waitFor("challenge:closed", (body) => body.id === declined.id), { id: declined.id, why: "declined" });
  assert.deepEqual(await a.call("challenge:send", { pid: "100002", control: "5+3", color: "white" }), { ok: false, code: "unavailable" });
  assert.equal((await b.call("challenge:send", { pid: "100001", control: "5+3", color: "white" })).ok, true);
  await a.waitFor("challenge:incoming", (body) => body.from.pid === "100002");
  await sleep(1900);
  const again = await a.data("challenge:send", { pid: "100002", control: "none", color: "black" });
  assert.equal((await a.call("challenge:cancel", { id: again.id })).ok, true);
  assert.deepEqual(await b.waitFor("challenge:closed", (body) => body.id === again.id), { id: again.id, why: "cancelled" });

  const final = await a.data("challenge:send", { pid: "100002", control: "none", color: "black" });
  assert.equal((await b.call("challenge:respond", { id: final.id, accept: true })).ok, true);
  assert.deepEqual(await a.waitFor("challenge:closed", (body) => body.id === final.id && body.why === "accepted"), { id: final.id, why: "accepted" });
  const start = await a.waitFor("game:start");
  const state = await a.data("game:sync", { id: start.id });
  assert.equal(state.mode, "challenge");
  assert.equal(state.rated, false);
  assert.equal(state.control, "none");
  assert.equal(state.clock, null);
  assert.equal(state.you, "black");
  assert.equal((await a.data("game:sync", { id: start.id })).white.pid, "100002");
  assert.equal((await stack.health()).games, 1);
  assert.deepEqual(await c.call("challenge:send", { pid: "100002", control: "5+3", color: "white" }), { ok: false, code: "unavailable" });
});

test("a friend room has a six digit code, is used once, refuses the owner and expires", async (t) => {
  const stack = await startStack({ env: { CHESS_ROOM_TTL_MS: "1200" } });
  t.after(() => stack.cleanup());
  const owner = await stack.connect(1);
  const guest = await stack.connect(2);
  const third = await stack.connect(3);

  const room = await owner.data("room:create", { control: "15+10", color: "black" });
  assert.match(room.code, /^[0-9]{6}$/);
  assert.equal(room.control, "15+10");
  assert.equal(room.color, "black");
  assert.equal(room.remainingMs > 0 && room.remainingMs <= 1200, true);
  assert.deepEqual(await guest.call("room:join", { code: "12ab56" }), { ok: false, code: "bad_request" });
  assert.deepEqual(await guest.call("room:join", { code: "000000" }), { ok: false, code: "not_found" });
  assert.deepEqual(await owner.call("room:join", { code: room.code }), { ok: false, code: "not_allowed" });

  assert.equal((await guest.call("room:join", { code: room.code })).ok, true);
  const start = await owner.waitFor("game:start");
  const state = await owner.data("game:sync", { id: start.id });
  assert.equal(state.mode, "friend");
  assert.equal(state.rated, false);
  assert.equal(state.ratingClass, "rapid");
  assert.equal(state.you, "black");
  assert.deepEqual(await third.call("room:join", { code: room.code }), { ok: false, code: "not_found" });
  assert.deepEqual(owner.all("room:state").pop(), { code: null });

  const lonely = await third.data("room:create", { control: "none", color: "random" });
  assert.deepEqual(await third.waitFor("room:state", (body) => body.code === null, 4000), { code: null });
  assert.deepEqual(await guest.call("room:join", { code: lonely.code }), { ok: false, code: "not_found" });
});

test("a queue entry survives a short disconnect and is dropped after a long one", async (t) => {
  const stack = await startStack({ env: { CHESS_QUEUE_AWAY_MS: "1200" } });
  t.after(() => stack.cleanup());
  const first = await stack.connect(1);
  await first.data("queue:join", { control: "10+0" });
  first.close();
  await sleep(300);
  const back = await stack.connect(1);
  assert.equal(back.all("session:state")[0].queue.control, "10+0");
  assert.equal((await stack.health()).queued, 1);

  back.close();
  await sleep(2600);
  const late = await stack.connect(1);
  assert.equal(late.all("session:state")[0].queue, null);
  assert.equal((await stack.health()).queued, 0);
});

test("limits: moves per second, payload size, joins per minute and search per minute", async (t) => {
  const stack = await startStack();
  t.after(() => stack.cleanup());
  const game = await (async () => {
    const a = await stack.connect(1);
    const b = await stack.connect(2);
    await a.data("queue:join", { control: "5+3" });
    await b.data("queue:join", { control: "5+3" });
    const start = await a.waitFor("game:start");
    await b.waitFor("game:start");
    return { a, b, id: start.id };
  })();

  const answers = await Promise.all(Array.from({ length: 16 }, () => game.a.call("game:move", { id: game.id, ply: 0, uci: "a1a5" })));
  const codes = answers.map((answer) => answer.code);
  assert.equal(codes.filter((code) => code === "rate_limited").length, 6);
  assert.equal(codes.filter((code) => code === "illegal" || code === "not_your_turn").length, 10);

  const joiner = await stack.connect(5);
  const results = [];
  for (let index = 0; index < 12; index += 1) results.push((await joiner.call("room:join", { code: "000001" })).code);
  assert.equal(results.filter((code) => code === "rate_limited").length, 2);

  const searcher = await stack.connect(6);
  await searcher.data("lobby:enter", { visible: true });
  await sleep(1100);
  const searches = [];
  for (let index = 0; index < 31; index += 1) {
    if (index % 15 === 0) await sleep(1050);
    searches.push((await searcher.call("lobby:search", { q: "pl" })).code || "ok");
  }
  assert.equal(searches.filter((code) => code === "rate_limited").length, 1);

  const big = await stack.connect(8);
  big.socket.emit("lobby:search", { q: "x".repeat(40000) });
  await until(() => !big.socket.connected, 4000, "oversized payload closes the socket");
});

test("a handshake from a foreign origin is refused when origins are configured", async (t) => {
  const stack = await startStack({ env: { CHESS_CORS_ORIGINS: "https://edugames.uz" } });
  t.after(() => stack.cleanup());
  const refused = stack.raw(1);
  const response = await fetch(stack.server.url + "/socket.io-chess/?EIO=4&transport=polling", { headers: { Origin: "https://evil.example" } });
  assert.equal(response.status, 403);
  const allowed = await fetch(stack.server.url + "/socket.io-chess/?EIO=4&transport=polling", { headers: { Origin: "https://edugames.uz" } });
  assert.equal(allowed.status, 200);
  const noOrigin = await fetch(stack.server.url + "/socket.io-chess/?EIO=4&transport=polling");
  assert.equal(noOrigin.status, 200);
  refused.close();
});

test("healthz reports no rooms and the process numbers", async (t) => {
  const stack = await startStack();
  t.after(() => stack.cleanup());
  const a = await stack.connect(1);
  const b = await stack.connect(2);
  await a.data("queue:join", { control: "5+3" });
  assert.deepEqual(await stack.health(), { ok: true, service: "chess", rooms: 0, games: 0, queued: 1, pending_results: 0, online: 2 });
  await b.data("queue:join", { control: "5+3" });
  await a.waitFor("game:start");
  assert.deepEqual(await stack.health(), { ok: true, service: "chess", rooms: 0, games: 1, queued: 0, pending_results: 0, online: 2 });
});
