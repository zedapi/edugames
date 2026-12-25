"use strict";

const crypto = require("node:crypto");
const http = require("node:http");
const net = require("node:net");
const { Server } = require("socket.io");
const { io: openClient } = require("socket.io-client");

const SECRET = "s".repeat(40);
const ORIGIN = "https://example.test";

function freePort() {
  return new Promise((resolve, reject) => {
    const probe = net.createServer();
    probe.listen(0, "127.0.0.1", () => {
      const { port } = probe.address();
      probe.close(() => resolve(port));
    });
    probe.on("error", reject);
  });
}

async function until(check, label, timeoutMs = 8000) {
  const deadline = Date.now() + timeoutMs;
  while (!(await check())) {
    if (Date.now() > deadline) throw new Error("timed out waiting for " + label);
    await new Promise((resolve) => setTimeout(resolve, 10));
  }
}

function sessionDigest(sessionId) {
  return crypto.createHmac("sha256", SECRET).update(sessionId).digest("hex");
}

function mintToken(audience, claims) {
  const now = Math.floor(Date.now() / 1000);
  const payload = {
    uid: 0,
    uname: "",
    role: "guest",
    support_admin: false,
    sid: sessionDigest("session-1"),
    gid: "",
    iat: now,
    exp: now + 300,
    nonce: crypto.randomBytes(8).toString("hex"),
    aud: audience,
    purpose: "socket-auth",
    ...claims,
  };
  const part = Buffer.from(JSON.stringify(payload)).toString("base64url");

  return part + "." + crypto.createHmac("sha256", SECRET).update(part).digest("hex");
}

function track(t) {
  const clients = [];
  t.after(() =>
    clients.forEach((client) => {
      if (client.wire) client.wire.resume();
      client.disconnect();
    }));

  return function open(port, path, auth, extraHeaders = {}) {
    const client = openClient("http://127.0.0.1:" + port, {
      path,
      auth,
      extraHeaders,
      transports: ["websocket"],
      reconnection: false,
      forceNew: true,
      timeout: 5000,
    });
    clients.push(client);
    client.settled = new Promise((resolve) => {
      client.once("connect", () => resolve("connected"));
      client.once("connect_error", (error) => resolve(error.message));
    });

    return client;
  };
}

function goSilent(client) {
  client.wire = client.io.engine.transport.ws._socket;
  client.wire.pause();
}

class QuietRedis {
  on() {}

  listenerCount() {
    return 2;
  }

  duplicate() {
    return new QuietRedis();
  }

  async connect() {}

  async quit() {}

  psubscribe() {}

  subscribe() {}

  publish() {}
}

async function startLive(t, load, prefix, path, audience, env = {}) {
  let io = null;
  class LiveServer extends Server {
    constructor(...args) {
      super(...args);
      io = this;
    }
  }
  const port = await freePort();
  const sessions = Array.from({ length: 100 }, (_, index) => ({ id: "session-" + (index + 1) }));
  const harness = load({
    now: Date.now(),
    rowsFor: (sql) => (sql.includes("FROM sessions") ? sessions : []),
    env: {
      [prefix + "_TOKEN_SECRET"]: SECRET,
      [prefix + "_PORT"]: String(port),
      [prefix + "_CORS_ORIGINS"]: ORIGIN,
      ...env,
    },
    stubs: {
      http,
      ioredis: QuietRedis,
      "socket.io": { Server: LiveServer },
      "@socket.io/redis-adapter": require("@socket.io/redis-adapter"),
    },
  });
  await until(() => io.httpServer.listening, "the server to listen");
  const open = track(t);
  t.after(async () => {
    await io.close();
    harness.dispose();
  });

  return {
    io,
    open: (claims) => open(port, path, { token: mintToken(audience, claims) }, { origin: ORIGIN }),
    account: (uid, session = 1) => ({ uid, sid: sessionDigest("session-" + session) }),
    guest: (gid, session = 1) => ({ gid, sid: sessionDigest("visitor-" + session) }),
  };
}

module.exports = { goSilent, startLive, track, until };
