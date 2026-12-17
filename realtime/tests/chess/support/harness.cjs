"use strict";

const crypto = require("node:crypto");
const fs = require("node:fs");
const http = require("node:http");
const net = require("node:net");
const os = require("node:os");
const path = require("node:path");
const { spawn } = require("node:child_process");
const { io } = require("socket.io-client");

const SERVER = path.resolve(__dirname, "../../../chess-server.cjs");
const QA_ROOT = path.join(process.env.RUNNER_TEMP || os.tmpdir(), "chess-realtime-tests");
const TOKEN_SECRET = "t".repeat(40);
const INTERNAL_SECRET = "i".repeat(40);
const SOCKET_PATH = "/socket.io-chess";

function sleep(ms) {
  return new Promise((resolve) => setTimeout(resolve, ms));
}

async function until(check, timeoutMs, label) {
  const deadline = Date.now() + (timeoutMs || 5000);
  for (;;) {
    const value = await check();
    if (value) return value;
    if (Date.now() > deadline) throw new Error("timed out waiting for " + (label || "condition"));
    await sleep(15);
  }
}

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

function user(uid, extra = {}) {
  return {
    uid,
    pid: String(100000 + uid),
    handle: extra.handle || "player" + uid,
    realName: "Realname Secret " + uid,
    ratings: extra.ratings || { blitz: [1000, 0], rapid: [1000, 0] },
    blocked: extra.blocked || [],
  };
}

function mintToken(person, options = {}) {
  const now = options.now || Math.floor(Date.now() / 1000);
  const payload = {
    uid: person.uid,
    uname: person.realName,
    role: "user",
    support_admin: false,
    sid: options.sid || "session-" + person.uid,
    gid: "",
    iat: now,
    exp: now + (options.ttl || 300),
    nonce: crypto.randomBytes(8).toString("hex"),
    aud: options.aud || "chess",
    purpose: "socket-auth",
    pid: person.pid,
    handle: person.handle,
    ratings: options.ratings || person.ratings,
    blocked: options.blocked || person.blocked,
  };
  const part = Buffer.from(JSON.stringify(payload)).toString("base64").replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/, "");
  const secret = options.secret || TOKEN_SECRET;
  return part + "." + crypto.createHmac("sha256", secret).update(part).digest("hex");
}

async function startRedis() {
  fs.mkdirSync(QA_ROOT, { recursive: true });
  const dir = fs.mkdtempSync(path.join(QA_ROOT, "chess-redis-"));
  const port = await freePort();
  const proc = spawn("redis-server", ["--port", String(port), "--bind", "127.0.0.1", "--dir", dir, "--save", "", "--appendonly", "no", "--daemonize", "no"], { stdio: "ignore" });
  await until(
    () =>
      new Promise((resolve) => {
        const socket = net.connect(port, "127.0.0.1");
        socket.once("connect", () => {
          socket.destroy();
          resolve(true);
        });
        socket.once("error", () => resolve(false));
      }),
    5000,
    "redis-server",
  );
  return {
    port,
    dir,
    pid: proc.pid,
    async stop() {
      proc.kill("SIGTERM");
      await new Promise((resolve) => proc.once("exit", resolve));
      fs.rmSync(dir, { recursive: true, force: true });
    },
  };
}

function startLaravel(people) {
  const state = {
    mode: "up",
    status: 200,
    requests: [],
    results: new Map(),
    arenas: [],
    standingsCalls: 0,
    arenaFailing: false,
  };

  function personOf(uid) {
    return people.get(uid) || user(uid);
  }

  function arenaRows(arenaId) {
    const rows = new Map();
    const games = Array.from(state.results.values()).filter((game) => game.arena_id === arenaId);
    for (const game of games) {
      for (const color of ["white", "black"]) {
        const uid = game[color + "_user_id"];
        const row = rows.get(uid) || { user_id: uid, pid: personOf(uid).pid, handle: personOf(uid).handle, rank: 0, points: 0, games: 0, wins: 0, draws: 0, losses: 0, streak: 0, performance: null, last: [] };
        const score = game.result === color ? 1 : game.result === "draw" ? 0.5 : 0;
        row.games += 1;
        row.points += score === 1 ? 2 : score === 0.5 ? 1 : 0;
        row.wins += score === 1 ? 1 : 0;
        row.draws += score === 0.5 ? 1 : 0;
        row.losses += score === 0 ? 1 : 0;
        row.last.push(score);
        rows.set(uid, row);
      }
    }
    const sorted = Array.from(rows.values()).sort((a, b) => b.points - a.points || a.user_id - b.user_id);
    sorted.forEach((row, index) => {
      row.rank = index + 1;
    });
    return sorted;
  }

  function storeResult(payload) {
    const duplicate = state.results.has(payload.id);
    if (!duplicate) state.results.set(payload.id, payload);
    const note = payload.ply_count < 10 ? "too_short" : null;
    const decisive = payload.result === "white" || payload.result === "black";
    const delta = payload.rated && !note && decisive ? 16 : 0;
    const side = (color) => {
      if (!payload.rated) return null;
      const sign = payload.result === color ? 1 : payload.result === "draw" ? 0 : -1;
      return { before: 1000, after: 1000 + sign * delta, delta: sign * delta, games: 1 };
    };
    const rows = payload.arena_id ? arenaRows(payload.arena_id) : [];
    const rowOf = (color) => rows.find((row) => row.user_id === payload[color + "_user_id"]) || null;
    return {
      ok: true,
      duplicate,
      note,
      ratings: { white: side("white"), black: side("black") },
      arena: { white: payload.arena_id ? rowOf("white") : null, black: payload.arena_id ? rowOf("black") : null },
    };
  }

  const server = http.createServer((req, res) => {
    const chunks = [];
    req.on("data", (chunk) => chunks.push(chunk));
    req.on("end", () => {
      const url = req.url;
      const body = chunks.length > 0 ? JSON.parse(Buffer.concat(chunks).toString("utf8")) : null;
      state.requests.push({ method: req.method, url, secret: req.headers["x-chess-secret"], body });
      const send = (status, payload) => {
        res.statusCode = status;
        res.setHeader("Content-Type", "application/json");
        res.end(JSON.stringify(payload));
      };
      if (req.headers["x-chess-secret"] !== INTERNAL_SECRET) return send(403, { ok: false });
      if (url === "/api/chess/internal/results" && req.method === "POST") {
        if (state.mode === "down") {
          req.socket.destroy();
          return;
        }
        if (state.status !== 200) return send(state.status, { ok: false });
        return send(200, storeResult(body));
      }
      if (url === "/api/chess/internal/arenas") {
        if (state.arenaFailing) return send(500, { ok: false });
        return send(200, { ok: true, arenas: state.arenas });
      }
      const match = url.match(/^\/api\/chess\/internal\/arenas\/([^/]+)\/standings$/);
      if (match) {
        state.standingsCalls += 1;
        if (state.standingsRows) return send(200, { ok: true, rows: state.standingsRows });
        return send(200, { ok: true, rows: arenaRows(match[1]) });
      }
      return send(404, { ok: false });
    });
  });

  return new Promise((resolve) => {
    server.listen(0, "127.0.0.1", () => {
      resolve({
        state,
        port: server.address().port,
        url: "http://127.0.0.1:" + server.address().port,
        posts: () => state.requests.filter((request) => request.method === "POST"),
        close: () => new Promise((done) => server.close(() => done())),
      });
    });
  });
}

function startServer(options) {
  const env = {
    PATH: process.env.PATH,
    HOME: process.env.HOME,
    CHESS_HOST: "127.0.0.1",
    CHESS_PORT: String(options.port),
    CHESS_TOKEN_SECRET: TOKEN_SECRET,
    CHESS_INTERNAL_SECRET: INTERNAL_SECRET,
    CHESS_APP_URL: options.laravelUrl,
    CHESS_TRUSTED_PROXY_HOPS: "0",
    REDIS_HOST: "127.0.0.1",
    REDIS_PORT: String(options.redisPort),
    CHESS_RESULT_RETRY_MS: "150,300,300",
    CHESS_ARENA_POLL_MS: "200",
    CHESS_ARENA_PAIR_MS: "100",
    CHESS_FINISHED_KEEP_MS: "30000",
    ...options.env,
  };
  const proc = spawn("node", [SERVER], { env, cwd: options.cwd, stdio: ["ignore", "pipe", "pipe"] });
  const logs = [];
  proc.stdout.on("data", (chunk) => logs.push(String(chunk)));
  proc.stderr.on("data", (chunk) => logs.push(String(chunk)));
  const exited = new Promise((resolve) => proc.once("exit", (code, signal) => resolve({ code, signal })));
  return {
    proc,
    logs,
    exited,
    url: "http://127.0.0.1:" + options.port,
    async ready() {
      await until(() => logs.join("").includes("[chess:listening]") || proc.exitCode !== null, 8000, "chess server listening");
      if (proc.exitCode !== null) throw new Error("server exited: " + logs.join(""));
    },
    async stop(signal) {
      if (proc.exitCode !== null) return exited;
      proc.kill(signal || "SIGTERM");
      return exited;
    },
  };
}

function containsKey(value, names, found = []) {
  if (Array.isArray(value)) {
    value.forEach((item) => containsKey(item, names, found));
  } else if (value && typeof value === "object") {
    for (const [key, inner] of Object.entries(value)) {
      if (names.includes(key)) found.push(key);
      containsKey(inner, names, found);
    }
  }
  return found;
}

class Client {
  constructor(person, url, options = {}) {
    this.person = person;
    this.events = [];
    this.waiters = [];
    this.disconnects = [];
    this.token = options.token !== undefined ? options.token : mintToken(person, options.mint);
    this.socket = io(url, {
      path: SOCKET_PATH,
      transports: ["websocket"],
      auth: { token: this.token },
      reconnection: false,
      forceNew: true,
      timeout: 4000,
    });
    this.socket.onAny((event, body) => {
      const entry = { event, body, at: Date.now() };
      this.events.push(entry);
      this.waiters = this.waiters.filter((waiter) => !waiter(entry));
    });
    this.socket.on("disconnect", (reason) => this.disconnects.push(reason));
    this.connectError = null;
    this.socket.on("connect_error", (error) => {
      this.connectError = error;
    });
  }

  async ready() {
    await until(() => this.socket.connected || this.connectError, 5000, "client connect");
    if (this.connectError) throw this.connectError;
    await this.waitFor("session:state");
    return this;
  }

  call(event, payload, timeoutMs) {
    return new Promise((resolve, reject) => {
      const timer = setTimeout(() => reject(new Error("no ack for " + event)), timeoutMs || 5000);
      this.socket.emit(event, payload, (answer) => {
        clearTimeout(timer);
        resolve(answer);
      });
    });
  }

  async data(event, payload) {
    const answer = await this.call(event, payload);
    if (!answer || !answer.ok) throw new Error(event + " refused: " + JSON.stringify(answer));
    return answer.data;
  }

  waitFor(event, predicate, timeoutMs) {
    const match = (entry) => entry.event === event && (!predicate || predicate(entry.body));
    const existing = this.events.find(match);
    if (existing) return Promise.resolve(existing.body);
    return new Promise((resolve, reject) => {
      const timer = setTimeout(() => reject(new Error("timed out waiting for " + event)), timeoutMs || 5000);
      this.waiters.push((entry) => {
        if (!match(entry)) return false;
        clearTimeout(timer);
        resolve(entry.body);
        return true;
      });
    });
  }

  waitNext(event, predicate, timeoutMs) {
    const from = this.events.length;
    const match = (entry) => entry.event === event && (!predicate || predicate(entry.body));
    const existing = this.events.slice(from).find(match);
    if (existing) return Promise.resolve(existing.body);
    return new Promise((resolve, reject) => {
      const timer = setTimeout(() => reject(new Error("timed out waiting for next " + event)), timeoutMs || 5000);
      this.waiters.push((entry) => {
        if (!match(entry)) return false;
        clearTimeout(timer);
        resolve(entry.body);
        return true;
      });
    });
  }

  all(event) {
    return this.events.filter((entry) => entry.event === event).map((entry) => entry.body);
  }

  count(event) {
    return this.all(event).length;
  }

  close() {
    this.socket.disconnect();
  }
}

async function startStack(options = {}) {
  const people = new Map();
  const redis = options.redis || (await startRedis());
  const laravel = await startLaravel(people);
  const port = await freePort();
  fs.mkdirSync(QA_ROOT, { recursive: true });
  const cwd = fs.mkdtempSync(path.join(QA_ROOT, "chess-cwd-"));
  const clients = [];
  let server = startServer({ port, redisPort: redis.port, laravelUrl: laravel.url, cwd, env: options.env });
  await server.ready();

  const stack = {
    redis,
    laravel,
    port,
    people,
    get server() {
      return server;
    },
    person(uid, extra) {
      const existing = people.get(uid);
      if (existing && !extra) return existing;
      const created = user(uid, extra);
      people.set(uid, created);
      return created;
    },
    async connect(uid, clientOptions) {
      const person = stack.person(uid, clientOptions && clientOptions.person);
      const client = new Client(person, server.url, clientOptions);
      clients.push(client);
      return client.ready();
    },
    raw(uid, clientOptions) {
      const person = stack.person(uid, clientOptions && clientOptions.person);
      const client = new Client(person, server.url, clientOptions);
      clients.push(client);
      return client;
    },
    async health() {
      const response = await fetch(server.url + "/healthz");
      return response.json();
    },
    async restart(signal) {
      const result = await server.stop(signal);
      server = startServer({ port, redisPort: redis.port, laravelUrl: laravel.url, cwd, env: options.env });
      await server.ready();
      return result;
    },
    async stopServer(signal) {
      return server.stop(signal);
    },
    async startServer() {
      server = startServer({ port, redisPort: redis.port, laravelUrl: laravel.url, cwd, env: options.env });
      await server.ready();
    },
    clients,
    async cleanup() {
      for (const client of clients) client.close();
      await server.stop("SIGTERM");
      await laravel.close();
      if (!options.redis) await redis.stop();
      fs.rmSync(cwd, { recursive: true, force: true });
    },
  };
  return stack;
}

async function pair(stack, uidA, uidB, control) {
  const a = await stack.connect(uidA);
  const b = await stack.connect(uidB);
  await a.data("queue:join", { control: control || "5+3" });
  await b.data("queue:join", { control: control || "5+3" });
  const startA = await a.waitFor("game:start", null, 8000);
  const startB = await b.waitFor("game:start", null, 8000);
  const state = await a.data("game:sync", { id: startA.id });
  const white = state.you === "white" ? a : b;
  const black = white === a ? b : a;
  return { a, b, white, black, id: startA.id, startB };
}

async function playLine(game, line) {
  let ply = 0;
  const fresh = await game.white.data("game:sync", { id: game.id });
  ply = fresh.ply;
  for (const uci of line.split(" ")) {
    const mover = ply % 2 === 0 ? game.white : game.black;
    const answer = await mover.call("game:move", { id: game.id, ply, uci });
    if (!answer.ok) throw new Error("move " + uci + " refused " + JSON.stringify(answer));
    ply = answer.data.ply;
  }
  return ply;
}

const Redis = require("ioredis");
const { createChessServer, buildConfig } = require("../../../chess-server.cjs");

async function inProcess(t, options = {}) {
  const redisServer = await startRedis();
  const laravel = await startLaravel(new Map());
  const port = await freePort();
  const real = new Redis(redisServer.port, "127.0.0.1");
  const failing = { on: false };
  const hold = { gate: null, release: () => {} };
  hold.arm = () => {
    hold.gate = new Promise((resolve) => {
      hold.release = () => {
        hold.gate = null;
        resolve();
      };
    });
  };
  const redis = new Proxy(real, {
    get(target, prop) {
      if (prop === "multi") {
        return (...args) => {
          const pipeline = target.multi(...args);
          const exec = pipeline.exec.bind(pipeline);
          pipeline.exec = async () => {
            if (hold.gate) await hold.gate;
            if (failing.on) throw new Error("redis down");
            return exec();
          };
          return pipeline;
        };
      }
      const value = target[prop];
      return typeof value === "function" ? value.bind(target) : value;
    },
  });
  const cfg = buildConfig({
    CHESS_HOST: "127.0.0.1",
    CHESS_PORT: String(port),
    CHESS_TOKEN_SECRET: TOKEN_SECRET,
    CHESS_INTERNAL_SECRET: INTERNAL_SECRET,
    CHESS_APP_URL: laravel.url,
    CHESS_TRUSTED_PROXY_HOPS: "0",
    ...(options.env || {}),
  });
  const logs = [];
  const server = createChessServer(cfg, { redis, now: options.now, log: (tag, message) => logs.push(tag + " " + message) });
  await server.start();
  const sockets = [];
  t.after(async () => {
    for (const socket of sockets) socket.disconnect();
    await server.shutdown();
    real.disconnect();
    await laravel.close();
    await redisServer.stop();
  });
  const connect = async (uid, mint) => {
    const person = user(uid);
    const socket = io("http://127.0.0.1:" + port, { path: SOCKET_PATH, transports: ["websocket"], auth: { token: mintToken(person, mint) }, reconnection: false, forceNew: true });
    sockets.push(socket);
    const events = [];
    socket.onAny((event, body) => events.push({ event, body }));
    await until(() => socket.connected, 4000, "connect");
    const call = (event, payload) => new Promise((resolve) => socket.emit(event, payload, resolve));
    return { socket, events, call, uid };
  };
  return { failing, hold, connect, logs, server, laravel, redis: real };
}

module.exports = {
  inProcess,
  sleep,
  until,
  freePort,
  user,
  mintToken,
  startRedis,
  startLaravel,
  startStack,
  Client,
  pair,
  playLine,
  containsKey,
  SOCKET_PATH,
  TOKEN_SECRET,
  INTERNAL_SECRET,
};
