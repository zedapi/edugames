"use strict";

const fs = require("node:fs");
const os = require("node:os");
const path = require("node:path");
const crypto = require("node:crypto");

// Known exclusion: this harness calls the server's "connection" handler directly and
// hand-builds socket.data.session, so the io.use() handshake middleware - token
// verification and sessionIsActive() - never runs. A case over handshake auth or identity
// would be born green here; cover those through socket-token.test.cjs instead.
const REALTIME_DIR = path.resolve(__dirname, "../..");
const SERVER_SOURCE = fs.readFileSync(path.join(REALTIME_DIR, "online-game-server.cjs"), "utf8");

function loadGameServer(options = {}) {
  const clock = { now: options.now || 1_800_000_000_000 };
  const RealDate = Date;
  class FakeDate extends RealDate {
    constructor(...args) {
      if (args.length === 0) super(clock.now);
      else super(...args);
    }

    static now() {
      return clock.now;
    }
  }

  const intervals = [];
  const timeouts = new Map();
  let timeoutSeq = 0;
  const emitted = [];
  const logs = [];
  const prints = [];
  const writes = [];
  const sockets = new Map();
  const seatedCodes = new Map();
  const record = (entry) => {
    emitted.push(entry);
    const seated = entry.event === "room:you" && sockets.get(entry.to);
    if (seated) seatedCodes.set(seated.data.identityId, entry.payload.code);
  };
  const exits = [];
  const processHandlers = new Map();
  const broken = { emit: false, log: false };
  let connectionHandler = null;
  let handshakeHandler = null;
  let socketSeq = 0;

  const connections = { released: 0, destroyed: 0 };
  const connection = {
    async execute(sql, params) {
      const answer = options.db ? await options.db(sql, params || []) : undefined;
      writes.push({ sql, params: params || [] });
      return answer || [[]];
    },
    async query() {
      return [[{ acquired: 1 }]];
    },
    async beginTransaction() {},
    async commit() {},
    async rollback() {},
    release() {
      connections.released += 1;
    },
    destroy() {
      connections.destroyed += 1;
    },
  };

  const pool = {
    async query(sql) {
      writes.push({ sql, params: [] });
      return [[]];
    },
    async execute(sql, params) {
      const answer = options.db ? await options.db(sql, params || []) : undefined;
      return answer || [options.rowsFor ? options.rowsFor(sql) : []];
    },
    async getConnection() {
      if (options.connectionFails) throw new Error("connection refused");
      return options.connection ? options.connection() : connection;
    },
    async end() {},
  };

  class FakeServer {
    constructor() {
      this.engine = { on() {} };
      this.sockets = { sockets };
    }

    use(handler) {
      handshakeHandler = handler;
    }

    on(event, handler) {
      if (event === "connection") connectionHandler = handler;
    }

    to(target) {
      const channel = (except) => ({
        except: (ids) => channel([].concat(ids)),
        emit: (event, payload) => {
          if (broken.emit) throw new Error("emit failed");
          record(except.length ? { to: target, except, event, payload } : { to: target, event, payload });
        },
      });
      return channel([]);
    }

    adapter() {}

    close() {}
  }

  class FakeRedis {
    on() {}

    duplicate() {
      return new FakeRedis();
    }

    async connect() {}

    async quit() {}
  }

  const stubs = {
    dotenv: { config() {} },
    os: { ...os, tmpdir: () => appRoot },
    "mysql2/promise": { createPool: () => pool },
    ioredis: FakeRedis,
    "socket.io": { Server: FakeServer },
    "@socket.io/redis-adapter": { createAdapter: () => ({}) },
    http: { createServer: () => ({ listen() {}, close() {}, on() {} }) },
    ...(options.stubs || {}),
  };
  const localRequire = (id) => {
    if (Object.prototype.hasOwnProperty.call(stubs, id)) return stubs[id];
    if (id.startsWith("./") || id.startsWith("../")) return require(path.resolve(REALTIME_DIR, id));
    return require(id);
  };

  const appRoot = fs.mkdtempSync(path.join(os.tmpdir(), "game-server-harness-"));
  const detachedDir = path.join(appRoot, "realtime");
  const fakeProcess = {
    env: {
      GAME_ONLINE_TOKEN_SECRET: crypto.randomBytes(16).toString("hex"),
      GAME_ONLINE_INTERNAL_SECRET: crypto.randomBytes(16).toString("hex"),
      GAME_ONLINE_APP_URL: "https://example.test",
      ...(options.env || {}),
    },
    cwd: () => detachedDir,
    on: (event, handler) => processHandlers.set(event, handler),
    stderr: { write: (message) => logs.push(String(message)) },
    exit(code) {
      exits.push(code);
      throw new Error("process.exit(" + code + ")");
    },
    pid: 1,
  };
  const fakeConsole = {
    log: (message) => prints.push(String(message)),
    warn: (message) => logs.push(String(message)),
    error: (message) => {
      if (broken.log) throw new Error("log failed");
      logs.push(String(message));
    },
  };
  const timer = () => ({ unref() {} });

  const run = new Function(
    "require",
    "module",
    "exports",
    "__dirname",
    "__filename",
    "process",
    "console",
    "Date",
    "setInterval",
    "setTimeout",
    "clearTimeout",
    "clearInterval",
    SERVER_SOURCE,
  );
  const serverModule = { exports: {} };
  run(
    localRequire,
    serverModule,
    serverModule.exports,
    detachedDir,
    path.join(detachedDir, "online-game-server.cjs"),
    fakeProcess,
    fakeConsole,
    FakeDate,
    (fn, ms) => {
      intervals.push({ fn, ms });
      return timer();
    },
    (fn, ms) => {
      timeoutSeq += 1;
      const handle = { id: timeoutSeq, unref() {} };
      timeouts.set(timeoutSeq, { fn, ms, at: clock.now + ms });
      return handle;
    },
    (handle) => {
      if (handle && handle.id) timeouts.delete(handle.id);
    },
    () => {},
  );

  if (!connectionHandler && !options.stubs) throw new Error("game server did not register its connection handler");

  function connect(identity = {}) {
    socketSeq += 1;
    const id = "socket-" + socketSeq;
    const uid = Number(identity.uid || 0);
    const sid = String(identity.sid || "session-" + socketSeq);
    const handlers = new Map();
    const middlewares = [];
    const dispatch = (event, args) => {
      const packet = [event, ...args];
      let index = 0;
      let result;
      const next = () => {
        const middleware = middlewares[index];
        index += 1;
        if (middleware) middleware(packet, next);
        else result = handlers.get(event)(...args);
      };
      next();
      return result;
    };
    const identityId = uid > 0 ? "u:" + uid + ":s:" + sid : "g:" + String(identity.gid || "guest-" + socketSeq);
    const socket = {
      id,
      connected: true,
      data: {
        session: {
          uid,
          gid: String(identity.gid || (uid > 0 ? "" : "guest-" + socketSeq)),
          sid,
          username: String(identity.username || "Player"),
          role: uid > 0 ? "user" : "guest",
          authenticated: uid > 0,
          supportAdmin: false,
          exp: 4_000_000_000,
        },
        roomCodeHint: identity.roomCodeHint === undefined ? seatedCodes.get(identityId) || "" : identity.roomCodeHint,
        proto: identity.proto === undefined ? 2 : identity.proto,
      },
      handshake: { headers: {}, address: identity.ip || "203.0.113.10", auth: {} },
      emit: (event, payload) => record({ to: id, event, payload }),
      use: (middleware) => middlewares.push(middleware),
      on: (event, handler) => handlers.set(event, handler),
      join() {},
      leave() {},
      disconnect() {
        if (!socket.connected) return;
        leave();
      },
      timeout: (ms) => ({
        emit: (event, answer) => {
          record({ to: id, event, payload: undefined });
          if (!socket.silent) {
            answer(null);
            return;
          }
          timeoutSeq += 1;
          timeouts.set(timeoutSeq, { fn: () => answer(new Error("no answer")), ms, at: clock.now + ms });
        },
      }),
    };
    const leave = (reason) => {
      socket.connected = false;
      sockets.delete(id);
      const handler = handlers.get("disconnect");
      if (handler) handler(reason);
    };
    socket.data.identityId = identityId;
    socket.silent = identity.muted === true;
    sockets.set(id, socket);
    connectionHandler(socket);

    return {
      id,
      events: () => Array.from(handlers.keys()),
      send(event, args) {
        const sent = { failure: null };
        try {
          Promise.resolve(dispatch(event, args)).catch((error) => { sent.failure = error; });
        } catch (error) {
          sent.failure = error;
        }
        return sent;
      },
      drop: leave,
      vanish() {
        sockets.delete(id);
      },
      mute() {
        socket.silent = true;
      },
      connected: () => socket.connected,
      call(event, payload) {
        if (!handlers.has(event)) throw new Error("no handler for " + event);
        return new Promise((resolve) => {
          dispatch(event, [payload || {}, resolve]);
        });
      },
    };
  }

  return {
    clock,
    connections,
    logs,
    prints,
    emitted,
    exits,
    broken,
    connect,
    raise(event, value) {
      try {
        processHandlers.get(event)(value);
      } catch (error) {
        if (!/^process\.exit\(/.test(error.message)) throw error;
      }
    },
    handshake(auth) {
      return new Promise((resolve, reject) => {
        try {
          handshakeHandler({ data: {}, handshake: { headers: {}, auth: { proto: 2, ...auth } } }, resolve);
        } catch (error) {
          reject(error);
        }
      });
    },
    unsavedResults() {
      const dir = path.join(appRoot, "storage", "logs");
      const file = fs.existsSync(dir) ? fs.readdirSync(dir).find((name) => name.endsWith("-unsaved.jsonl")) : "";
      return file ? fs.readFileSync(path.join(dir, file), "utf8").trim().split("\n").map((line) => JSON.parse(line)) : [];
    },
    makeLogDirectory() {
      fs.mkdirSync(path.join(appRoot, "storage", "logs"), { recursive: true });
    },
    writes,
    roomUpserts() {
      return writes
        .filter((entry) => entry.sql.startsWith("INSERT INTO online_game_rooms "))
        .map((entry) => namedRoomUpsert(entry));
    },
    lastRoomUpsert() {
      const all = this.roomUpserts();
      return all.length ? all[all.length - 1] : null;
    },
    probeColumns(table) {
      const probe = writes.find(
        (entry) => entry.sql.includes(" FROM " + table + " LIMIT 0"),
      );
      if (!probe) return [];
      return probe.sql
        .replace("SELECT ", "")
        .replace(" FROM " + table + " LIMIT 0", "")
        .split(", ")
        .map((column) => column.trim());
    },
    advance(ms) {
      clock.now += ms;
    },
    tick(ms) {
      intervals.filter((entry) => entry.ms === ms).forEach((entry) => entry.fn());
    },
    elapse(ms) {
      const end = clock.now + ms;
      for (;;) {
        const nextSecond = Math.floor(clock.now / 1000 + 1) * 1000;
        const nextTimer = Math.min(...Array.from(timeouts.values(), (entry) => entry.at));
        const next = Math.max(clock.now, Math.min(nextSecond, nextTimer));
        if (next > end) break;
        clock.now = next;
        this.runDueTimeouts();
        if (next === nextSecond) this.tick(1000);
      }
      clock.now = end;
    },
    pendingTimeouts() {
      return timeouts.size;
    },
    msToNextTimeout() {
      return Math.min(...Array.from(timeouts.values(), (entry) => Math.max(1, entry.at - clock.now)));
    },
    runDueTimeouts() {
      const due = Array.from(timeouts.entries())
        .filter(([, entry]) => entry.at <= clock.now)
        .sort(([, a], [, b]) => a.at - b.at);
      due.forEach(([key, entry]) => {
        if (!timeouts.delete(key)) return;
        entry.fn();
      });
    },
    flushTimeouts() {
      const pending = Array.from(timeouts.values());
      timeouts.clear();
      pending.forEach((entry) => entry.fn());
    },
    runOldestTimeout() {
      const keys = Array.from(timeouts.keys());
      if (!keys.length) return false;
      const entry = timeouts.get(keys[0]);
      timeouts.delete(keys[0]);
      entry.fn();
      return true;
    },
    dispose() {
      fs.rmSync(appRoot, { recursive: true, force: true });
    },
    async settle() {
      for (let turn = 0; turn < 10; turn += 1) {
        await new Promise((resolve) => setImmediate(resolve));
      }
    },
  };
}

function namedRoomUpsert(entry) {
  const open = entry.sql.indexOf("(");
  const close = entry.sql.indexOf(")", open);
  const columns = entry.sql
    .slice(open + 1, close)
    .split(",")
    .map((column) => column.trim());
  const row = {};
  columns.forEach((column, index) => {
    row[column] = entry.params[index];
  });
  return row;
}

async function waitingRoom(harness, options = {}) {
  const host = harness.connect({ uid: options.hostUid || 7 });
  const created = await host.call("room:create", {
    mode: "math",
    visibility: "private",
    teamName: "Host",
    timeLimitSec: 60,
    math: { operations: ["+"], difficulty: "1" },
    opponentType: options.opponentType || "human",
    bot: options.opponentType === "bot" ? { difficulty: "2" } : undefined,
  });
  if (!created.ok) throw new Error("create refused: " + created.error);

  return { host, code: created.code };
}

module.exports = { loadGameServer, waitingRoom };
