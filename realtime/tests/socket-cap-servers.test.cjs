"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const { loadGameServer } = require("./support/game-server-harness.cjs");
const { loadQuizServer } = require("./support/quiz-server-harness.cjs");
const { goSilent, startLive, until } = require("./support/live-sockets.cjs");

const servers = [
  {
    name: "game",
    start: (t, limit) =>
      startLive(t, loadGameServer, "GAME_ONLINE", "/socket.io", "online-game", { GAME_ONLINE_MAX_SOCKETS_PER_IDENTITY: limit }),
  },
  {
    name: "quiz",
    start: (t, limit) =>
      startLive(t, loadQuizServer, "ONLINE_QUIZ", "/socket.io-quiz", "online-quiz", { ONLINE_QUIZ_MAX_SOCKETS_PER_IDENTITY: limit }),
  },
];

function answers(client) {
  return client.timeout(3000).emitWithAck("session:refresh", { token: "" }).then((reply) => typeof reply.ok === "boolean");
}

for (const { name, start } of servers) {
  test("the " + name + " server refuses an account above its limit and keeps its open connections", async (t) => {
    const live = await start(t, "3");
    const held = [1, 2, 3].map((session) => live.open(live.account(7, session)));
    assert.deepEqual(await Promise.all(held.map((client) => client.settled)), ["connected", "connected", "connected"]);

    assert.equal(await live.open(live.account(7, 4)).settled, "too_many_connections");
    assert.equal(await live.open(live.account(8)).settled, "connected");
    assert.equal(await live.open(live.guest("visitor")).settled, "connected");
    assert.deepEqual(held.map((client) => client.connected), [true, true, true]);
    assert.deepEqual(await Promise.all(held.map(answers)), [true, true, true]);

    held[0].disconnect();
    await until(() => live.io.sockets.sockets.size === 4, "one connection to leave");
    assert.equal(await live.open(live.account(7, 4)).settled, "connected");
    assert.equal(await live.open(live.account(7, 5)).settled, "too_many_connections");
  });

  test("the " + name + " server refuses a visitor above the limit and leaves another visitor alone", async (t) => {
    const live = await start(t, "2");
    assert.equal(await live.open(live.guest("first", 1)).settled, "connected");
    assert.equal(await live.open(live.guest("first", 2)).settled, "connected");
    assert.equal(await live.open(live.guest("first", 3)).settled, "too_many_connections");
    assert.equal(await live.open(live.guest("second", 1)).settled, "connected");
  });

  test("refused " + name + " handshakes do not use up places", async (t) => {
    const live = await start(t, "1");
    for (let index = 0; index < 4; index += 1) {
      assert.equal(await live.open({ uid: 7, sid: "ended-session" }).settled, "unauthorized");
    }
    const held = live.open(live.account(7));
    assert.equal(await held.settled, "connected");
    for (let index = 0; index < 4; index += 1) {
      assert.equal(await live.open(live.account(7)).settled, "too_many_connections");
    }
    held.disconnect();
    await until(() => live.io.sockets.sockets.size === 0, "the connection to leave");
    assert.equal(await live.open(live.account(7)).settled, "connected");
  });

  test("a class on one " + name + " account returns while its lost connections are still open on the server", async (t) => {
    const live = await start(t, "not-a-number");
    const seats = Array.from({ length: 35 }, (_, index) => live.account(7, index + 1));
    const lost = seats.map((claims) => live.open(claims));
    assert.deepEqual(new Set(await Promise.all(lost.map((client) => client.settled))), new Set(["connected"]));
    lost.forEach(goSilent);

    const returned = await Promise.all(seats.map((claims) => live.open(claims).settled));
    assert.deepEqual(new Set(returned), new Set(["connected"]));
    assert.equal(live.io.sockets.sockets.size, 70);

    const rest = Array.from({ length: 130 }, () => live.open(live.account(7)).settled);
    assert.deepEqual(new Set(await Promise.all(rest)), new Set(["connected"]));
    assert.equal(live.io.sockets.sockets.size, 200);
    assert.equal(await live.open(live.account(7)).settled, "too_many_connections");
    assert.equal(await live.open(live.account(8)).settled, "connected");
  });
}

test("a full quiz room of a hundred seats opens on one account", async (t) => {
  const live = await servers.find((server) => server.name === "quiz").start(t, "");
  const seats = Array.from({ length: 100 }, (_, index) => live.open(live.account(7, index + 1)).settled);
  assert.deepEqual(new Set(await Promise.all(seats)), new Set(["connected"]));
  assert.equal(live.io.sockets.sockets.size, 100);
});
