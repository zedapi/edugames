"use strict";

const fs = require("node:fs");
const os = require("node:os");
const path = require("node:path");

const REALTIME_DIR = path.resolve(__dirname, "../..");
const SERVER_SOURCE = fs.readFileSync(path.join(REALTIME_DIR, "online-quiz-server.cjs"), "utf8");
const MINUTE = 60 * 1000;

function playableRows(count) {
  return Array.from({ length: count }, (_, index) => ({
    id: index + 1,
    question_text: "Question " + (index + 1),
    option_a: "A" + index,
    option_b: "B" + index,
    option_c: "",
    option_d: "",
    correct_option: 0,
    time_limit_sec: 20,
    points: 1000,
    image_uuid: null,
    image_disk: null,
    image_path: null,
  }));
}

function selected(sql, row) {
  // Only the projection counts: matching the whole statement let a column dropped from the SELECT
  // keep coming back because the WHERE clause still named it
  const from = sql.indexOf(" FROM ");
  const projection = from === -1 ? sql : sql.slice(0, from);
  const picked = {};
  for (const column of Object.keys(row)) {
    if (projection.includes(" AS " + column) || projection.includes("s." + column) || projection.includes("q." + column)) {
      picked[column] = row[column];
    }
  }
  return picked;
}

function loadQuizServer(options = {}) {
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
  const emitted = [];
  const logs = [];
  const sockets = new Map();
  const subjects = new Map();
  const exits = [];
  const processHandlers = new Map();
  const broken = { emit: false, log: false };
  const bannedOwners = new Set();
  let connectionHandler = null;
  let handshakeHandler = null;
  let socketSeq = 0;

  const stalls = new Map();

  const pool = {
    async execute(sql, params) {
      if (sql.includes("FROM online_quiz_subjects")) {
        const stalled = stalls.get(Number(params[0]));
        if (stalled) await stalled;
        const subject = subjects.get(Number(params[0]));
        const hidden =
          subject &&
          bannedOwners.has(subject.ownerId) &&
          sql.includes("NOT EXISTS (SELECT 1 FROM users u WHERE u.id = s.user_id AND u.is_ban = 1)");
        const visible =
          subject && (subject.ownerId === Number(params[1]) || (subject.visibility === "public" && !hidden));
        if (!visible) return [[]];
        // Only the columns the statement actually names come back, so dropping one from the query
        // reddens the case that needs it instead of being covered by the fixture
        return [[selected(sql, {
          id: subject.id,
          user_id: subject.ownerId,
          name: subject.name,
          language: "uz",
          config: subject.config || "{}",
          visibility: subject.visibility,
          cover_uuid: subject.coverUuid || null,
          cover_disk: subject.coverDisk || null,
          cover_metadata: subject.coverMetadata || null,
        })]];
      }
      if (sql.includes("FROM online_quiz_questions")) {
        const subject = subjects.get(Number(params[0]));
        // Projected like the subject query, so a column dropped from the SELECT reddens the case
        // that needs it instead of coming back from the fixture anyway
        return [subject ? subject.rows.map((row) => selected(sql, row)) : []];
      }
      return [options.rowsFor ? options.rowsFor(sql) : []];
    },
    async query() {
      return [[]];
    },
    getConnection() {
      return new Promise(() => {});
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
      return {
        emit: (event, payload) => {
          if (broken.emit) throw new Error("emit failed");
          emitted.push({ to: target, event, payload });
        },
      };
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
  const appRoot = fs.mkdtempSync(path.join(os.tmpdir(), "quiz-server-harness-"));
  const detachedDir = path.join(appRoot, "realtime");
  const fakeProcess = {
    env: { ONLINE_QUIZ_TOKEN_SECRET: require("node:crypto").randomBytes(16).toString("hex"), ...(options.env || {}) },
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
    log() {},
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
    SERVER_SOURCE,
  );
  const serverModule = { exports: {} };
  run(
    localRequire,
    serverModule,
    serverModule.exports,
    detachedDir,
    path.join(detachedDir, "online-quiz-server.cjs"),
    fakeProcess,
    fakeConsole,
    FakeDate,
    (fn, ms) => {
      intervals.push({ fn, ms });
      return timer();
    },
    () => timer(),
    () => {},
  );

  const sweep = intervals.find((entry) => entry.ms === 5000);
  if ((!connectionHandler && !options.stubs) || !sweep) throw new Error("quiz server did not register its connection handler or room sweep");

  function connect(identity = {}) {
    socketSeq += 1;
    const id = "socket-" + socketSeq;
    const uid = Number(identity.uid || 0);
    const sid = String(identity.sid || "session-" + socketSeq);
    const handlers = new Map();
    const socket = {
      id,
      connected: true,
      data: {
        session: {
          uid,
          gid: uid > 0 ? "" : "guest-" + socketSeq,
          sid,
          username: String(identity.username || ""),
          role: uid > 0 ? "user" : "guest",
          minQuestions: identity.minQuestions || 5,
          identityId: uid > 0 ? "u:" + uid + ":s:" + sid : "g:guest-" + socketSeq + ":" + sid.slice(0, 12),
          exp: 4_000_000_000,
        },
      },
      handshake: { headers: {}, address: identity.ip || "203.0.113.10" },
      emit: (event, payload) => emitted.push({ to: id, event, payload }),
      on: (event, handler) => handlers.set(event, handler),
      join() {},
      leave() {},
      disconnect() {
        socket.connected = false;
      },
    };
    sockets.set(id, socket);
    connectionHandler(socket);

    return {
      id,
      events: () => Array.from(handlers.keys()),
      send(event, args) {
        const sent = { failure: null };
        try {
          Promise.resolve(handlers.get(event)(...args)).catch((error) => { sent.failure = error; });
        } catch (error) {
          sent.failure = error;
        }
        return sent;
      },
      call(event, payload) {
        const handler = handlers.get(event);
        if (!handler) throw new Error("no handler for " + event);
        return new Promise((resolve) => {
          handler(payload || {}, resolve);
        });
      },
      disconnect() {
        socket.connected = false;
        sockets.delete(id);
        handlers.get("disconnect")();
      },
      lastState() {
        for (let index = emitted.length - 1; index >= 0; index -= 1) {
          if (emitted[index].to === id && emitted[index].event === "quiz:state") return emitted[index].payload;
        }
        return null;
      },
      statesSince(mark) {
        return emitted.slice(mark).filter((entry) => entry.to === id && entry.event === "quiz:state").map((entry) => entry.payload);
      },
    };
  }

  return {
    clock,
    logs,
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
          handshakeHandler({ data: {}, handshake: { headers: {}, auth } }, resolve);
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
    addSubject(id, ownerId, rows = playableRows(5), visibility = "private", cover = null) {
      subjects.set(id, {
        id,
        ownerId,
        name: "Subject " + id,
        visibility,
        rows,
        config: cover ? JSON.stringify({ theme: cover.theme || { use_cover_image: true } }) : "{}",
        coverUuid: cover ? cover.uuid : null,
        coverDisk: cover ? cover.disk : null,
        coverMetadata: cover && cover.metadata ? JSON.stringify(cover.metadata) : null,
      });
    },
    banOwner(ownerId, banned = true) {
      if (banned) bannedOwners.add(ownerId);
      else bannedOwners.delete(ownerId);
    },
    // Holds one subject's load open, so a case can prove one stalled query owns one lane only.
    stallSubject(id) {
      let release = () => {};
      stalls.set(Number(id), new Promise((resolve) => { release = resolve; }));
      return () => {
        stalls.delete(Number(id));
        release();
      };
    },
    addMediaFile(relativePath) {
      const file = path.join(appRoot, "storage", "app", relativePath);
      fs.mkdirSync(path.dirname(file), { recursive: true });
      fs.writeFileSync(file, "image");
    },
    async settle() {
      for (let turn = 0; turn < 10; turn += 1) {
        await new Promise((resolve) => setImmediate(resolve));
      }
    },
    dispose() {
      fs.rmSync(appRoot, { recursive: true, force: true });
    },
    advance(ms) {
      clock.now += ms;
    },
    sweep() {
      sweep.fn();
    },
    mark() {
      return emitted.length;
    },
  };
}

async function startedRoom(harness, rows = playableRows(5), hostUid = 7) {
  harness.addSubject(100 + hostUid, hostUid, rows);
  const host = harness.connect({ uid: hostUid });
  const created = await host.call("quiz:host:create", { subjectId: 100 + hostUid, hostName: "Teacher" });
  if (!created.ok) throw new Error("create refused: " + created.error);
  const player = harness.connect({});
  const joined = await player.call("quiz:player:join", { pin: created.pin, nickname: "Pupil" });
  if (!joined.ok) throw new Error("join refused: " + joined.error);

  return { host, player, pin: created.pin };
}

module.exports = { MINUTE, playableRows, loadQuizServer, startedRoom };
