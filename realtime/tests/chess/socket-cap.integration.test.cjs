"use strict";

const assert = require("node:assert/strict");
const { test } = require("./support/gate.cjs");
const { inProcess, mintToken, user, SOCKET_PATH } = require("./support/harness.cjs");
const { track, until } = require("../support/live-sockets.cjs");
const { buildConfig } = require("../../chess-server.cjs");

async function start(t, limit) {
  const { server } = await inProcess(t, { env: { CHESS_MAX_SOCKETS_PER_IDENTITY: limit } });
  const open = track(t);

  return {
    io: server.io,
    open: (uid, mint) => open(server.httpServer.address().port, SOCKET_PATH, { token: mintToken(user(uid), mint) }),
  };
}

test("an account above its chess limit is refused at the handshake and keeps its open connections", async (t) => {
  const { io, open } = await start(t, "3");
  const held = ["a", "b", "c"].map((sid) => open(7, { sid }));
  assert.deepEqual(await Promise.all(held.map((client) => client.settled)), ["connected", "connected", "connected"]);

  assert.equal(await open(7, { sid: "d" }).settled, "too_many_connections");
  assert.equal(await open(8).settled, "connected");
  assert.deepEqual(held.map((client) => client.connected), [true, true, true]);
  for (const client of held) {
    assert.equal((await client.timeout(3000).emitWithAck("lobby:leave", {})).ok, true);
  }

  held[0].disconnect();
  await until(() => io.sockets.sockets.size === 3, "one connection to leave");
  assert.equal(await open(7).settled, "connected");
  assert.equal(await open(7).settled, "too_many_connections");
});

test("refused chess handshakes do not use up places", async (t) => {
  const { io, open } = await start(t, "1");
  for (let index = 0; index < 4; index += 1) {
    assert.equal(await open(7, { secret: "x".repeat(40) }).settled, "unauthorized");
  }
  const held = open(7);
  assert.equal(await held.settled, "connected");
  for (let index = 0; index < 4; index += 1) {
    assert.equal(await open(7).settled, "too_many_connections");
  }
  held.disconnect();
  await until(() => io.sockets.sockets.size === 0, "the connection to leave");
  assert.equal(await open(7).settled, "connected");
});

test("by default the tenth chess connection of an account opens and the eleventh is refused", async (t) => {
  const { io, open } = await start(t, "");
  const held = Array.from({ length: 10 }, (_, index) => open(7, { sid: "seat-" + index }));
  assert.deepEqual(new Set(await Promise.all(held.map((client) => client.settled))), new Set(["connected"]));

  assert.equal(await open(7, { sid: "seat-10" }).settled, "too_many_connections");
  assert.equal(await open(8).settled, "connected");
  assert.equal(io.sockets.sockets.size, 11);
  for (const client of held) {
    assert.equal(client.connected, true);
    assert.equal((await client.timeout(3000).emitWithAck("session:refresh", { token: "" })).code, "unauthorized");
  }
});

test("the chess limit falls back to the default when it is empty or unreadable", () => {
  for (const value of [undefined, "", "0", "-3", "unlimited"]) {
    assert.equal(buildConfig({ CHESS_MAX_SOCKETS_PER_IDENTITY: value }).maxSocketsPerIdentity, 10);
  }
  assert.equal(buildConfig({ CHESS_MAX_SOCKETS_PER_IDENTITY: "25" }).maxSocketsPerIdentity, 25);
});
