"use strict";

const assert = require("node:assert/strict");
const http = require("node:http");
const test = require("node:test");
const { Server } = require("socket.io");
const { Manager } = require("socket.io-client");
const { admitSocket, resolveSocketsPerIdentity } = require("../lib/socket-cap.cjs");
const { track, until } = require("./support/live-sockets.cjs");

async function startServer(t, limit, configure = () => {}, options = {}, before = (socket, next) => next()) {
  const httpServer = http.createServer();
  const io = new Server(httpServer, options);
  io.use(before);
  io.use((socket, next) => {
    const admitted = admitSocket(io, socket, socket.handshake.auth, limit);
    next(admitted ? undefined : new Error("full"));
  });
  configure(io);
  await new Promise((resolve) => httpServer.listen(0, "127.0.0.1", resolve));
  const open = track(t);
  t.after(() => io.close());

  return { io, open: (claims) => open(httpServer.address().port, "/socket.io", claims) };
}

test("the limit is read as a whole number and anything else becomes the default", () => {
  for (const value of [undefined, null, "", "   ", "0", "-1", "abc", "12abc", "1.5", "1e3", "Infinity", "NaN", "unlimited"]) {
    assert.equal(resolveSocketsPerIdentity(value), 200, String(value));
    assert.equal(resolveSocketsPerIdentity(value, 10), 10, String(value));
  }
  assert.equal(resolveSocketsPerIdentity("45"), 45);
  assert.equal(resolveSocketsPerIdentity("45", 10), 45);
  assert.equal(resolveSocketsPerIdentity(" 45 "), 45);
  assert.equal(resolveSocketsPerIdentity("999999999999999999999999"), 1000);
});

test("an account is counted across its sessions and a visitor by the guest session", async (t) => {
  const { open } = await startServer(t, 1);
  assert.equal(await open({ uid: 7, sid: "a", gid: "x" }).settled, "connected");
  assert.equal(await open({ uid: 7, sid: "b", gid: "y" }).settled, "full");
  assert.equal(await open({ uid: 0, sid: "c", gid: "x" }).settled, "connected");
  assert.equal(await open({ uid: 0, sid: "d", gid: "x" }).settled, "full");
  assert.equal(await open({ uid: 0, sid: "e", gid: "7" }).settled, "connected");
});

test("a visitor without a guest session is still counted", async (t) => {
  const { open } = await startServer(t, 1);
  assert.equal(await open({ uid: 0, sid: "a", gid: "" }).settled, "connected");
  assert.equal(await open({ uid: 0, sid: "a", gid: "" }).settled, "full");
  assert.equal(await open({ uid: 0, sid: "b", gid: "" }).settled, "connected");
});

test("connections that arrive together cannot pass the limit together", async (t) => {
  const { io, open } = await startServer(t, 3);
  const outcomes = await Promise.all(Array.from({ length: 12 }, () => open({ uid: 7 }).settled));
  assert.equal(outcomes.filter((outcome) => outcome === "connected").length, 3);
  assert.equal(io.sockets.sockets.size, 3);
});

test("several connects sent over one connection cannot pass the limit together", async (t) => {
  const waiting = [];
  const { io, open } = await startServer(t, 3, () => {}, {}, (socket, next) =>
    (socket.handshake.auth.wait ? waiting.push(next) : next()));
  const probe = open({ uid: 9 });
  assert.equal(await probe.settled, "connected");
  const manager = new Manager(probe.io.uri, { autoConnect: false, reconnection: false, transports: ["websocket"] });
  t.after(() => manager.engine.close());
  await new Promise((resolve, reject) => manager.open((error) => (error ? reject(error) : resolve())));
  const answers = [];
  manager.engine.on("data", (packet) => answers.push(String(packet).slice(0, 1)));
  for (let index = 0; index < 12; index += 1) manager.engine.write("0" + JSON.stringify({ uid: 7, wait: true }));
  await until(() => waiting.length === 12, "every connect to arrive");
  waiting.forEach((next) => next());
  await until(() => answers.length === 12, "every connect to be answered");
  assert.equal(answers.filter((type) => type === "0").length, 3);
  assert.equal(io.sockets.sockets.size, 4);
});

test("a handshake refused by a later step does not keep a place", async (t) => {
  const { open } = await startServer(t, 2, (io) =>
    io.use((socket, next) => next(socket.handshake.auth.refuse ? new Error("later") : undefined)));
  for (let index = 0; index < 6; index += 1) {
    assert.equal(await open({ uid: 7, refuse: true }).settled, "later");
  }
  assert.equal(await open({ uid: 7 }).settled, "connected");
  assert.equal(await open({ uid: 7 }).settled, "connected");
  assert.equal(await open({ uid: 7 }).settled, "full");
});

test("a client that leaves during the handshake does not keep a place", async (t) => {
  const waiting = [];
  const { io, open } = await startServer(t, 1, (server) =>
    server.use((socket, next) => (socket.handshake.auth.wait ? waiting.push({ socket, next }) : next())));
  const leaving = open({ uid: 7, wait: true });
  await until(() => waiting.length === 1, "the handshake to start");
  leaving.io.engine.close();
  await until(() => waiting[0].socket.conn.readyState === "closed", "the client to leave");
  waiting[0].next();
  await until(() => io.sockets.adapter.rooms.size === 0, "the place to be free");
  assert.equal(await open({ uid: 7 }).settled, "connected");
});

test("a connection handler that throws does not keep a place after the client leaves", async (t) => {
  const thrown = [];
  const { io, open } = await startServer(t, 1, (server) => {
    const emitReserved = server.sockets.emitReserved.bind(server.sockets);
    server.sockets.emitReserved = (...args) => {
      try {
        return emitReserved(...args);
      } catch (error) {
        thrown.push(error.message);
      }
    };
    server.on("connection", (socket) => {
      if (socket.handshake.auth.broken) throw new Error("broken handler");
    });
  });
  const broken = open({ uid: 7, broken: true });
  await broken.settled;
  assert.deepEqual(thrown, ["broken handler"]);
  assert.equal(await open({ uid: 7 }).settled, "full");
  broken.disconnect();
  await until(() => io.sockets.sockets.size === 0, "the client to leave");
  assert.equal(await open({ uid: 7 }).settled, "connected");
});

test("a recovered connection does not count itself", async (t) => {
  const { io, open } = await startServer(t, 2, () => {}, {
    connectionStateRecovery: { maxDisconnectionDuration: 60000, skipMiddlewares: false },
  });
  assert.equal(await open({ uid: 7 }).settled, "connected");
  const returning = open({ uid: 7 });
  const received = new Promise((resolve) => returning.once("note", resolve));
  assert.equal(await returning.settled, "connected");
  io.emit("note", "offset");
  await received;
  returning.io.engine.close();
  await until(() => io.sockets.sockets.size === 1, "the connection to drop");
  const outcome = new Promise((resolve) => {
    returning.once("connect", () => resolve("connected"));
    returning.once("connect_error", (error) => resolve(error.message));
  });
  returning.connect();
  assert.equal(await outcome, "connected");
  assert.equal(returning.recovered, true);
});
