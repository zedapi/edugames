"use strict";

const path = require("path");
const fs = require("fs");
const http = require("http");
const crypto = require("crypto");
const dotenv = require("dotenv");
const Redis = require("ioredis");
const { Server } = require("socket.io");
const { parseSignedSocketToken, sameSocketIdentity } = require("./lib/socket-token.cjs");
const { clientIpFromHandshake } = require("./lib/client-ip.cjs");
const { TOO_MANY_CONNECTIONS, admitSocket, resolveSocketsPerIdentity } = require("./lib/socket-cap.cjs");
const protocol = require("./lib/chess/protocol.cjs");
const G = require("./lib/chess/game.cjs");
const matchmaker = require("./lib/chess/matchmaker.cjs");
const arenaLib = require("./lib/chess/arena.cjs");
const { createLimiter } = require("./lib/chess/limiter.cjs");
const { createStore } = require("./lib/chess/store.cjs");
const { createLaravelClient } = require("./lib/chess/laravel.cjs");

const { ERRORS, LIMITS, TIMING } = protocol;

function loadEnvFiles() {
  const paths = [];
  if (process.env.CHESS_ENV) paths.push(path.resolve(String(process.env.CHESS_ENV)));
  paths.push(path.resolve(__dirname, ".env"));
  paths.push(path.resolve(process.cwd(), ".env"));
  const loaded = [];
  for (const envPath of new Set(paths)) {
    if (!fs.existsSync(envPath)) continue;
    dotenv.config({ path: envPath, override: false, quiet: true });
    loaded.push(envPath);
  }
  return loaded;
}

function toInt(value, fallback, min, max) {
  let number = parseInt(String(value == null ? "" : value), 10);
  if (!Number.isFinite(number)) number = fallback;
  if (typeof min === "number" && number < min) number = min;
  if (typeof max === "number" && number > max) number = max;
  return number;
}

function toText(value, fallback) {
  const text = String(value == null ? "" : value).trim();
  return text === "" ? String(fallback || "") : text;
}

function toList(value) {
  return String(value == null ? "" : value)
    .split(",")
    .map((item) => item.trim())
    .filter(Boolean);
}

function originsFrom(values) {
  const origins = new Set();
  for (const value of values) {
    const text = String(value == null ? "" : value).trim();
    if (!text) continue;
    try {
      const parsed = new URL(text);
      origins.add(parsed.origin.toLowerCase());
      const host = parsed.hostname.toLowerCase();
      if (host === "127.0.0.1" || host === "localhost") {
        const port = parsed.port ? ":" + parsed.port : "";
        origins.add(parsed.protocol + "//127.0.0.1" + port);
        origins.add(parsed.protocol + "//localhost" + port);
      }
    } catch (_) {}
  }
  return Array.from(origins);
}

function buildConfig(env) {
  const retry = toList(env.CHESS_RESULT_RETRY_MS)
    .map((item) => toInt(item, 0, 10))
    .filter((item) => item > 0);
  let socketPath = toText(env.CHESS_SOCKET_PATH, "/socket.io-chess");
  if (socketPath.charAt(0) !== "/") socketPath = "/" + socketPath;
  socketPath = socketPath.replace(/\/+$/, "") || "/socket.io-chess";

  const cors = toList(env.CHESS_CORS_ORIGINS);
  return {
    host: toText(env.CHESS_HOST, "127.0.0.1"),
    port: toInt(env.CHESS_PORT || env.PORT, 3300, 1, 65535),
    socketPath,
    tokenSecret: toText(env.CHESS_TOKEN_SECRET, ""),
    internalSecret: toText(env.CHESS_INTERNAL_SECRET, ""),
    appUrl: toText(env.CHESS_APP_URL, "http://127.0.0.1:8000"),
    corsOrigins: cors.length > 0 ? cors.map((item) => item.toLowerCase().replace(/\/+$/, "")) : originsFrom([env.CHESS_SOCKET_URL, env.CHESS_APP_URL, env.APP_URL]),
    redisHost: toText(env.REDIS_HOST, "127.0.0.1"),
    redisPort: toInt(env.REDIS_PORT, 6379, 1, 65535),
    redisPassword: ["", "null"].includes(toText(env.REDIS_PASSWORD, "").toLowerCase()) ? "" : toText(env.REDIS_PASSWORD, ""),
    redisDb: toInt(env.REDIS_DB, 0, 0, 15),
    redisTimeoutMs: toInt(env.REDIS_TIMEOUT_MS, 1500, 200, 10000),
    trustedProxyHops: toInt(env.CHESS_TRUSTED_PROXY_HOPS, 1, 0, 10),
    maxSocketsPerIdentity: resolveSocketsPerIdentity(env.CHESS_MAX_SOCKETS_PER_IDENTITY, 10),
    laravelTimeoutMs: toInt(env.CHESS_LARAVEL_TIMEOUT_MS, 5000, 200, 30000),
    timing: {
      ...TIMING,
      firstMoveMs: toInt(env.CHESS_FIRST_MOVE_MS, TIMING.firstMoveMs, 200),
      awayLimitMs: toInt(env.CHESS_AWAY_LIMIT_MS, TIMING.awayLimitMs, 200),
      noClockAwayLimitMs: toInt(env.CHESS_NO_CLOCK_AWAY_LIMIT_MS, TIMING.noClockAwayLimitMs, 200),
      noClockIdleMs: toInt(env.CHESS_NO_CLOCK_IDLE_MS, TIMING.noClockIdleMs, 200),
      freezeMaxMs: toInt(env.CHESS_FREEZE_MS, TIMING.freezeMaxMs, 200),
      queueAwayMs: toInt(env.CHESS_QUEUE_AWAY_MS, TIMING.queueAwayMs, 100),
      roomAwayMs: toInt(env.CHESS_ROOM_AWAY_MS, TIMING.roomAwayMs, 100),
      finishedKeepMs: toInt(env.CHESS_FINISHED_KEEP_MS, TIMING.finishedKeepMs, 100),
      challengeMs: toInt(env.CHESS_CHALLENGE_MS, TIMING.challengeMs, 100),
      rematchMs: toInt(env.CHESS_REMATCH_MS, TIMING.rematchMs, 100),
      roomTtlMs: toInt(env.CHESS_ROOM_TTL_MS, TIMING.roomTtlMs, 100),
      declineCooldownMs: toInt(env.CHESS_DECLINE_COOLDOWN_MS, TIMING.declineCooldownMs, 100),
      arenaPollMs: toInt(env.CHESS_ARENA_POLL_MS, TIMING.arenaPollMs, 100),
      arenaPairEveryMs: toInt(env.CHESS_ARENA_PAIR_MS, TIMING.arenaPairEveryMs, 50),
      resultRetryMs: retry.length > 0 ? retry : TIMING.resultRetryMs,
    },
  };
}

function ok(data) {
  return { ok: true, data: data === undefined ? {} : data };
}

function fail(code) {
  return { ok: false, code };
}

function objectOf(value) {
  return value && typeof value === "object" && !Array.isArray(value) ? value : {};
}

function readRating(value) {
  const rating = Array.isArray(value) && Number.isFinite(Number(value[0])) ? Math.round(Number(value[0])) : 1000;
  const games = Array.isArray(value) && Number.isInteger(Number(value[1])) && Number(value[1]) >= 0 ? Number(value[1]) : 0;
  return [rating, games];
}

function readClaims(payload) {
  const uid = Number(payload && payload.uid);
  const pid = String(payload && payload.pid != null ? payload.pid : "");
  const handle = String(payload && payload.handle != null ? payload.handle : "").replace(/[\u0000-\u001f<>]/g, "").trim();
  if (!Number.isInteger(uid) || uid <= 0 || !/^[0-9]{1,20}$/.test(pid) || handle === "" || handle.length > 64) return null;
  const ratings = objectOf(payload.ratings);
  const blocked = Array.isArray(payload.blocked)
    ? payload.blocked.map(String).filter((item) => /^[0-9]{1,20}$/.test(item)).slice(0, 200)
    : [];
  return {
    uid,
    pid,
    handle,
    ratings: { blitz: readRating(ratings.blitz), rapid: readRating(ratings.rapid) },
    blocked: new Set(blocked),
    iat: Number(payload.iat),
    exp: Number(payload.exp),
    sid: String(payload.sid || ""),
    gid: String(payload.gid || ""),
  };
}

function createChessServer(cfg, deps) {
  const clock = deps.now || Date.now;
  const random = deps.random || Math.random;
  const redis = deps.redis;
  const store = createStore(redis, cfg.timing.gameTtlSeconds);
  const laravel = deps.laravel || createLaravelClient({ baseUrl: cfg.appUrl, secret: cfg.internalSecret, timeoutMs: cfg.laravelTimeoutMs });
  const limiter = createLimiter();
  const timing = cfg.timing;
  const log = deps.log || ((tag, message) => console.error("[chess:" + tag + "] " + message));

  const users = new Map();
  const pidIndex = new Map();
  const games = new Map();
  const activeGame = new Map();
  const keepUntil = new Map();
  const finishedRating = new Map();
  const locks = new Map();
  const rooms = new Map();
  const challenges = new Map();
  const declineCooldown = new Map();
  const rematches = new Map();
  const jobs = new Map();
  const posted = new Set();
  const arenas = new Map();
  const arenaMembers = new Map();
  const arenaWatchers = new Map();
  const standings = new Map();
  const standingsFlight = new Map();
  const standingsAgain = new Set();
  const timers = [];
  let stopping = false;
  let lobbyDirty = false;
  let lastLobbyPush = 0;
  let lastArenaPair = 0;
  let lastArenaPush = 0;
  let lastStandingsRefresh = 0;

  const limits = {
    firstMoveMs: timing.firstMoveMs,
    awayLimitMs: timing.awayLimitMs,
    noClockAwayLimitMs: timing.noClockAwayLimitMs,
    noClockIdleMs: timing.noClockIdleMs,
    freezeMaxMs: timing.freezeMaxMs,
  };

  const httpServer = http.createServer((req, res) => {
    res.setHeader("X-Robots-Tag", "noindex, nofollow, noarchive");
    if (req.url === "/healthz") {
      res.statusCode = 200;
      res.setHeader("Content-Type", "application/json; charset=utf-8");
      res.end(JSON.stringify(health()));
      return;
    }
    res.statusCode = 404;
    res.setHeader("Content-Type", "text/plain; charset=utf-8");
    res.end("Not found");
  });

  const corsSet = new Set(cfg.corsOrigins);

  function originAllowed(req) {
    const origin = String((req.headers && req.headers.origin) || "").toLowerCase().replace(/\/+$/, "");
    if (!origin) return true;
    if (corsSet.size > 0) return corsSet.has(origin);
    try {
      return new URL(origin).host === String(req.headers.host || "").toLowerCase();
    } catch (_) {
      return false;
    }
  }

  const io = new Server(httpServer, {
    path: cfg.socketPath,
    serveClient: false,
    transports: ["polling", "websocket"],
    allowEIO3: false,
    maxHttpBufferSize: LIMITS.payloadBytes,
    pingInterval: 25000,
    pingTimeout: 20000,
    allowRequest: (req, callback) => callback(null, originAllowed(req)),
  });

  io.use((socket, next) => {
    const auth = objectOf(socket.handshake && socket.handshake.auth);
    const payload = parseSignedSocketToken(typeof auth.token === "string" ? auth.token.trim() : "", {
      secret: cfg.tokenSecret,
      audience: "chess",
      purpose: "socket-auth",
      maxTtlSeconds: 300,
    });
    const claims = payload ? readClaims(payload) : null;
    if (!claims) {
      next(new Error("unauthorized"));
      return;
    }
    if (!admitSocket(io, socket, claims, cfg.maxSocketsPerIdentity)) {
      log("auth", "too many connections uid=" + claims.uid);
      next(new Error(TOO_MANY_CONNECTIONS));
      return;
    }
    socket.data.claims = claims;
    next();
  });

  function health() {
    let online = 0;
    for (const user of users.values()) if (user.sockets.size > 0) online += 1;
    let queued = 0;
    for (const user of users.values()) if (user.queue) queued += 1;
    return {
      ok: true,
      service: "chess",
      rooms: 0,
      games: Array.from(games.values()).filter((game) => game.status === "active").length,
      queued,
      pending_results: jobs.size,
      online,
    };
  }

  function now() {
    return clock();
  }

  function getUser(uid) {
    return users.get(uid) || null;
  }

  function newUser(claims) {
    const user = {
      uid: claims.uid,
      pid: claims.pid,
      handle: claims.handle,
      ratings: claims.ratings,
      blocked: claims.blocked,
      iat: 0,
      ratingsAppliedSec: 0,
      sockets: new Set(),
      emptySince: now(),
      queue: null,
      roomCode: null,
      lastOpponentUid: null,
      lastWhiteAt: 0,
    };
    users.set(user.uid, user);
    return user;
  }

  function blockedEither(a, b) {
    return a.blocked.has(b.pid) || b.blocked.has(a.pid);
  }

  function applyClaims(user, claims) {
    if (user.iat && claims.iat < user.iat) return false;
    const blocksChanged = user.blocked.size !== claims.blocked.size || Array.from(claims.blocked).some((pid) => !user.blocked.has(pid));
    user.iat = claims.iat;
    user.pid = claims.pid;
    user.handle = claims.handle;
    user.blocked = claims.blocked;
    if (claims.iat > user.ratingsAppliedSec) user.ratings = claims.ratings;
    pidIndex.set(user.pid, user.uid);
    if (blocksChanged) onBlocksChanged(user);
    return true;
  }

  function onBlocksChanged(user) {
    for (const challenge of Array.from(challenges.values())) {
      if (challenge.fromUid !== user.uid && challenge.toUid !== user.uid) continue;
      const other = getUser(challenge.fromUid === user.uid ? challenge.toUid : challenge.fromUid);
      if (other && blockedEither(user, other)) closeChallenge(challenge, "unavailable");
    }
    lobbyDirty = true;
    for (const socket of user.sockets) {
      if (socket.data.lobby) socket.emit("lobby:state", lobbyBody(user));
    }
  }

  function atGameLimit(user, t) {
    return limiter.recent("ng:" + user.uid, 60000, t) >= LIMITS.newGamesPerMinute;
  }

  function emitUser(uid, event, body) {
    io.to("u:" + uid).emit(event, body);
  }

  function playerView(user) {
    return {
      pid: user.pid,
      handle: user.handle,
      ratings: { blitz: user.ratings.blitz.slice(), rapid: user.ratings.rapid.slice() },
      status: activeGame.has(user.uid) ? "playing" : "available",
    };
  }

  function ratingClassFor(user, control) {
    const cls = protocol.ratingClassOf(control);
    return cls ? user.ratings[cls][0] : 1000;
  }

  function queueBody(user) {
    if (!user.queue) return { control: null, waitingMs: 0, window: null };
    const t = now();
    const entry = queueEntry(user);
    return { control: user.queue.control, waitingMs: Math.max(0, t - user.queue.joinedAt), window: matchmaker.windowFor(entry, t) };
  }

  function queueEntry(user) {
    return {
      uid: user.uid,
      pid: user.pid,
      rating: ratingClassFor(user, user.queue.control),
      joinedAt: user.queue.joinedAt,
      blocked: user.blocked,
      lastOpponentUid: user.lastOpponentUid,
      lastWhiteAt: user.lastWhiteAt,
    };
  }

  function roomBody(user) {
    const room = user.roomCode ? rooms.get(user.roomCode) : null;
    if (!room) return { code: null };
    return { code: room.code, control: room.control, color: room.color, remainingMs: Math.max(0, room.expiresAt - now()) };
  }

  function sessionState(user) {
    return {
      you: playerView(user),
      activeGameId: activeGame.get(user.uid) || null,
      queue: user.queue ? queueBody(user) : null,
      room: user.roomCode ? roomBody(user) : null,
    };
  }

  function gameViewFor(game, uid) {
    const t = now();
    const you = G.colorOf(game, uid);
    const playerOf = (color) => {
      const snap = game[color];
      return {
        pid: snap.pid,
        handle: snap.handle,
        ratings: { blitz: snap.ratings.blitz.slice(), rapid: snap.ratings.rapid.slice() },
        status: game.status === "active" || activeGame.has(snap.uid) ? "playing" : "available",
      };
    };
    return G.view(game, t, you, playerOf);
  }

  function withLock(id, fn) {
    const previous = locks.get(id) || Promise.resolve();
    const next = previous.then(fn, fn);
    const tail = next.catch(() => {});
    locks.set(id, tail);
    tail.then(() => {
      if (locks.get(id) === tail) locks.delete(id);
    });
    return next;
  }

  function persistActive(game) {
    return store.saveGame(G.toRecord(game, now()));
  }

  function rollback(game, record) {
    const fresh = G.fromRecord(record, limits, now(), false);
    if (!fresh) return;
    fresh.online = game.online;
    fresh.awaySince = game.awaySince;
    Object.assign(game, fresh);
  }

  function presenceEmit(game, color) {
    io.to("g:" + game.id).emit("game:presence", {
      id: game.id,
      color,
      online: game.online[color],
      awayMs: G.awayMs(game, color, now()),
    });
  }

  function syncPresence(game, uid) {
    const color = G.colorOf(game, uid);
    const user = getUser(uid);
    const online = !!user && user.sockets.size > 0;
    if (G.setOnline(game, color, online, now())) presenceEmit(game, color);
  }

  function lobbyVisible(user) {
    for (const socket of user.sockets) {
      if (socket.data.lobby && socket.data.lobby.visible) return true;
    }
    return false;
  }

  function lobbyListFor(viewer) {
    const list = [];
    for (const user of users.values()) {
      if (user.uid === viewer.uid || !lobbyVisible(user) || blockedEither(viewer, user)) continue;
      list.push(playerView(user));
    }
    list.sort((a, b) => (a.status === b.status ? a.handle.localeCompare(b.handle) : a.status === "available" ? -1 : 1));
    return list;
  }

  function lobbyBody(viewer) {
    const list = lobbyListFor(viewer);
    return { players: list.slice(0, LIMITS.lobbyMax), count: list.length };
  }

  function pushLobby() {
    const t = now();
    if (t - lastLobbyPush < timing.lobbyPushMs) return;
    lastLobbyPush = t;
    lobbyDirty = false;
    for (const user of users.values()) {
      for (const socket of user.sockets) {
        if (socket.data.lobby) socket.emit("lobby:state", lobbyBody(user));
      }
    }
  }

  function closeChallenge(challenge, why) {
    if (!challenges.delete(challenge.id)) return;
    const body = { id: challenge.id, why };
    emitUser(challenge.fromUid, "challenge:closed", body);
    emitUser(challenge.toUid, "challenge:closed", body);
  }

  function pairHasChallenge(a, b) {
    for (const challenge of challenges.values()) {
      if ((challenge.fromUid === a && challenge.toUid === b) || (challenge.fromUid === b && challenge.toUid === a)) return true;
    }
    return false;
  }

  function dropRoom(user, notify) {
    if (!user.roomCode) return;
    rooms.delete(user.roomCode);
    user.roomCode = null;
    if (notify) emitUser(user.uid, "room:state", { code: null });
  }

  function dropQueue(user, notify) {
    if (!user.queue) return;
    user.queue = null;
    if (notify) emitUser(user.uid, "queue:state", { control: null, waitingMs: 0, window: null });
  }

  function arenaMember(arenaId, uid) {
    const members = arenaMembers.get(arenaId);
    return members ? members.get(uid) || null : null;
  }

  function ensureMember(arenaId, uid) {
    let members = arenaMembers.get(arenaId);
    if (!members) {
      members = new Map();
      arenaMembers.set(arenaId, members);
    }
    let member = members.get(uid);
    if (!member) {
      member = { paused: false, waitingSince: now(), played: 0, lastOpponentUid: null };
      members.set(uid, member);
    }
    return member;
  }

  async function startGame(options) {
    const white = getUser(options.whiteUid);
    const black = getUser(options.blackUid);
    if (!white || !black || white.uid === black.uid) return null;
    if (activeGame.has(white.uid) || activeGame.has(black.uid)) return null;
    if (blockedEither(white, black)) return null;
    if (options.mode !== "arena" && (atGameLimit(white, now()) || atGameLimit(black, now()))) return null;
    if (options.mode === "quick") {
      const queuedFor = (user) => !!user.queue && user.queue.control === options.control;
      if (!queuedFor(white) || !queuedFor(black)) return null;
    }
    if (options.mode === "arena") {
      const first = arenaMember(options.arenaId, white.uid);
      const second = arenaMember(options.arenaId, black.uid);
      if (!first || !second || first.paused || second.paused) return null;
    }

    const t = now();
    const snapshot = (user) => ({ uid: user.uid, pid: user.pid, handle: user.handle, ratings: { blitz: user.ratings.blitz.slice(), rapid: user.ratings.rapid.slice() } });
    const game = G.create(
      { id: crypto.randomUUID(), mode: options.mode, control: options.control, arenaId: options.arenaId || null, white: snapshot(white), black: snapshot(black) },
      limits,
      t,
    );
    games.set(game.id, game);
    activeGame.set(white.uid, game.id);
    activeGame.set(black.uid, game.id);

    try {
      await persistActive(game);
    } catch (error) {
      games.delete(game.id);
      activeGame.delete(white.uid);
      activeGame.delete(black.uid);
      log("redis", "start write failed " + String(error && error.message));
      return null;
    }

    if (options.mode !== "arena") {
      limiter.record("ng:" + white.uid, t);
      limiter.record("ng:" + black.uid, t);
    }

    for (const user of [white, black]) {
      dropQueue(user, true);
      dropRoom(user, true);
      for (const challenge of Array.from(challenges.values())) {
        if (challenge.fromUid === user.uid || challenge.toUid === user.uid) closeChallenge(challenge, "unavailable");
      }
    }
    white.lastWhiteAt = t;
    white.lastOpponentUid = black.uid;
    black.lastOpponentUid = white.uid;

    for (const user of [white, black]) {
      io.in("u:" + user.uid).socketsJoin("g:" + game.id);
      syncPresence(game, user.uid);
      emitUser(user.uid, "game:start", { id: game.id });
    }
    if (game.arenaId) {
      ensureMember(game.arenaId, white.uid).lastOpponentUid = black.uid;
      ensureMember(game.arenaId, black.uid).lastOpponentUid = white.uid;
    }
    lobbyDirty = true;
    return game;
  }

  async function persistFinish(game) {
    const payload = game.result === "aborted" && game.moves.length === 0 ? null : G.resultPayload(game);
    await store.finishGame(game.id, posted.has(game.id) ? null : payload);
  }

  function completeGame(game, outcome) {
    const t = now();
    for (const color of protocol.COLORS) {
      const uid = game[color].uid;
      if (activeGame.get(uid) === game.id) activeGame.delete(uid);
    }
    keepUntil.set(game.id, t + timing.finishedKeepMs);
    io.to("g:" + game.id).emit("game:over", { id: game.id, result: game.result, reason: game.reason });
    if (game.arenaId) {
      for (const color of protocol.COLORS) {
        const member = ensureMember(game.arenaId, game[color].uid);
        member.played += 1;
        member.waitingSince = t;
        if (outcome && outcome.noStart === color) member.paused = true;
      }
      pushArena(game.arenaId);
    }
    startJob(game);
    lobbyDirty = true;
  }

  async function finalize(game, outcome) {
    try {
      await persistFinish(game);
    } catch (error) {
      log("redis", "finish write failed " + String(error && error.message));
      retryFinish(game);
    }
    completeGame(game, outcome);
  }

  function retryFinish(game) {
    const timer = setTimeout(async () => {
      if (stopping) return;
      try {
        await persistFinish(game);
      } catch (_) {
        retryFinish(game);
      }
    }, 1000);
    timer.unref();
  }

  function startJob(game) {
    if (game.result === "aborted" && game.moves.length === 0) return;
    const job = { payload: G.resultPayload(game), attempt: 0, timer: null };
    jobs.set(game.id, job);
    runJob(game.id);
  }

  async function runJob(id) {
    const job = jobs.get(id);
    if (!job || stopping) return;
    let answer = { status: 0, body: null };
    try {
      answer = await laravel.postResult(job.payload);
    } catch (error) {
      log("laravel", "result post failed " + String(error && error.message));
    }
    if (stopping) return;

    if (answer.status >= 200 && answer.status < 300) {
      posted.add(id);
      jobs.delete(id);
      try {
        await store.ackResult(id);
      } catch (error) {
        log("redis", "result ack failed " + String(error && error.message));
      }
      applyStored(job.payload, objectOf(answer.body));
      return;
    }
    if (answer.status === 422) {
      jobs.delete(id);
      log("error", "result rejected game=" + id + " status=422");
      posted.add(id);
      const refusal = { id, note: "rejected", white: null, black: null };
      finishedRating.set(id, refusal);
      io.to("g:" + id).emit("game:rating", refusal);
      try {
        await store.rejectResult(id, job.payload, answer.body);
      } catch (error) {
        log("redis", "result reject failed " + String(error && error.message));
      }
      return;
    }
    const schedule = timing.resultRetryMs;
    const delay = schedule[Math.min(job.attempt, schedule.length - 1)];
    job.attempt += 1;
    job.timer = setTimeout(() => runJob(id), delay);
    job.timer.unref();
  }

  function applyStored(payload, body) {
    const ratings = objectOf(body.ratings);
    const message = { id: payload.id, note: body.note == null ? null : body.note, white: ratings.white || null, black: ratings.black || null };
    finishedRating.set(payload.id, message);
    const secs = Math.floor(now() / 1000);
    for (const color of protocol.COLORS) {
      const side = message[color];
      const uid = payload[color + "_user_id"];
      const user = getUser(uid);
      if (side && user && payload.rating_class && Number.isFinite(side.after)) {
        user.ratings[payload.rating_class] = [Math.round(side.after), Number(side.games) || 0];
        user.ratingsAppliedSec = secs;
      }
    }
    io.to("g:" + payload.id).emit("game:rating", message);

    if (payload.arena_id) refreshStandings(payload.arena_id).then(() => pushArena(payload.arena_id));
  }

  function lookupGame(user, id) {
    if (typeof id !== "string" || !protocol.UUID_PATTERN.test(id)) return null;
    const game = games.get(id);
    if (!game || G.colorOf(game, user.uid) === null) return null;
    return game;
  }

  function colorChoice(choice, picker) {
    if (choice === "random") return picker() < 0.5 ? "white" : "black";
    return choice;
  }

  async function withGame(user, id, fn) {
    const game = lookupGame(user, id);
    if (!game) return fail(ERRORS.notFound);
    return withLock(game.id, () => fn(game));
  }

  async function terminal(game, result, record) {
    if (result.ended) {
      await finalize(game, result.ended);
      return fail(result.code);
    }
    if (!result.ok) return fail(result.code);
    if (result.over) {
      try {
        await persistFinish(game);
      } catch (error) {
        log("redis", "finish write failed " + String(error && error.message));
        rollback(game, record);
        return fail(ERRORS.unavailable);
      }
      completeGame(game, result.over);
    }
    return ok({});
  }

  function handleMove(user, payload, t) {
    return withGame(user, payload.id, async (game) => {
      const record = G.toRecord(game, t);
      const result = G.applyMove(game, user.uid, Number(payload.ply), payload.uci, now());
      if (!result.ok) {
        if (result.ended) await finalize(game, result.ended);
        return fail(result.code);
      }
      if (result.duplicate) return ok({ ply: result.ply });
      try {
        if (result.over) await persistFinish(game);
        else await persistActive(game);
      } catch (error) {
        log("redis", "move write failed " + String(error && error.message));
        rollback(game, record);
        return fail(ERRORS.unavailable);
      }
      io.to("g:" + game.id).emit("game:move", {
        id: game.id,
        ply: result.ply,
        uci: result.move.uci,
        san: result.move.san,
        clock: G.clockView(game, now()),
        firstMoveMs: G.firstMoveMs(game, now()),
      });
      if (result.drawExpiredBy) io.to("g:" + game.id).emit("game:draw", { id: game.id, by: result.drawExpiredBy, action: "expire" });
      if (result.over) completeGame(game, result.over);
      return ok({ ply: result.ply });
    });
  }

  function handleResign(user, payload) {
    return withGame(user, payload.id, async (game) => {
      const record = G.toRecord(game, now());
      return terminal(game, G.resign(game, user.uid, now()), record);
    });
  }

  function handleAbort(user, payload) {
    return withGame(user, payload.id, async (game) => {
      const record = G.toRecord(game, now());
      return terminal(game, G.abort(game, user.uid, now()), record);
    });
  }

  function handleDraw(user, payload) {
    return withGame(user, payload.id, async (game) => {
      const record = G.toRecord(game, now());
      const result = G.draw(game, user.uid, payload.action, now());
      if (result.ok && result.event) io.to("g:" + game.id).emit("game:draw", { id: game.id, by: result.event.by, action: result.event.action });
      return terminal(game, result, record);
    });
  }

  function handlePhrase(user, payload) {
    return withGame(user, payload.id, async (game) => {
      const opponent = getUser(game[protocol.opposite(G.colorOf(game, user.uid))].uid);
      if (opponent && blockedEither(user, opponent)) return fail(ERRORS.unavailable);
      const result = G.phrase(game, user.uid, payload.code, now());
      if (!result.ok) return fail(result.code);
      io.to("g:" + game.id).emit("game:phrase", { id: game.id, by: result.by, code: payload.code });
      return ok({});
    });
  }

  function handleRematch(user, payload) {
    return withGame(user, payload.id, async (game) => {
      if (game.status !== "over" || game.mode === "arena") return fail(ERRORS.notAllowed);
      const me = G.colorOf(game, user.uid);
      const other = getUser(game[protocol.opposite(me)].uid);
      if (!other || blockedEither(user, other)) return fail(ERRORS.unavailable);
      const pending = rematches.get(game.id);
      const action = payload.action;
      if ((action === "offer" || action === "accept") && atGameLimit(user, now())) return fail(ERRORS.rateLimited);

      if (action === "offer") {
        if (pending || activeGame.has(user.uid)) return fail(ERRORS.notAllowed);
        rematches.set(game.id, { by: me, expiresAt: now() + timing.rematchMs });
        io.to("g:" + game.id).emit("game:rematch", { id: game.id, by: me, action: "offer" });
        return ok({});
      }
      if (!pending || pending.by === me) return fail(ERRORS.notAllowed);
      if (action === "decline") {
        rematches.delete(game.id);
        io.to("g:" + game.id).emit("game:rematch", { id: game.id, by: me, action: "decline" });
        return ok({});
      }
      if (action !== "accept") return fail(ERRORS.badRequest);
      rematches.delete(game.id);
      const started = await startGame({
        mode: "challenge",
        control: game.control,
        whiteUid: game.black.uid,
        blackUid: game.white.uid,
      });
      return started ? ok({}) : fail(ERRORS.unavailable);
    });
  }

  function expireRematches(t) {
    for (const [id, pending] of rematches) {
      if (pending.expiresAt <= t) {
        rematches.delete(id);
        io.to("g:" + id).emit("game:rematch", { id, by: pending.by, action: "expire" });
      }
    }
  }

  function sweepGames() {
    for (const game of Array.from(games.values())) {
      if (game.status !== "active") continue;
      withLock(game.id, async () => {
        if (game.status !== "active") return;
        const wasFrozen = !!game.frozen;
        const outcome = G.sweep(game, now());
        if (outcome) await finalize(game, outcome);
        else if (wasFrozen && !game.frozen) {
          for (const color of protocol.COLORS) emitUser(game[color].uid, "game:state", gameViewFor(game, game[color].uid));
        }
      }).catch((error) => log("sweep", String(error && error.message)));
    }
  }

  function cleanup(t) {
    for (const [id, until] of keepUntil) {
      if (until <= t && !jobs.has(id)) {
        keepUntil.delete(id);
        games.delete(id);
        finishedRating.delete(id);
        posted.delete(id);
        rematches.delete(id);
        io.in("g:" + id).socketsLeave("g:" + id);
      }
    }
    for (const challenge of Array.from(challenges.values())) {
      if (challenge.expiresAt <= t) closeChallenge(challenge, "expired");
    }
    for (const [key, until] of declineCooldown) {
      if (until <= t) declineCooldown.delete(key);
    }
    for (const user of Array.from(users.values())) {
      const away = user.sockets.size === 0;
      if (user.queue && away && t - user.emptySince >= timing.queueAwayMs) dropQueue(user, false);
      const room = user.roomCode ? rooms.get(user.roomCode) : null;
      if (user.roomCode && (!room || room.expiresAt <= t || (away && t - user.emptySince >= timing.roomAwayMs))) dropRoom(user, true);
      if (away && !user.queue && !user.roomCode && !activeGame.has(user.uid) && t - user.emptySince > timing.queueAwayMs + 1000) {
        if (!hasChallenge(user.uid)) {
          users.delete(user.uid);
          if (pidIndex.get(user.pid) === user.uid) pidIndex.delete(user.pid);
          lobbyDirty = true;
        }
      }
    }
    limiter.sweep(t);
  }

  function hasChallenge(uid) {
    for (const challenge of challenges.values()) {
      if (challenge.fromUid === uid || challenge.toUid === uid) return true;
    }
    return false;
  }

  function expireSessions(t) {
    for (const socket of io.sockets.sockets.values()) {
      if (socket.data.exp * 1000 <= t) {
        socket.emit("session:expired", {});
        socket.disconnect(true);
      }
    }
  }

  async function tickQueue(t) {
    const byControl = new Map();
    for (const user of users.values()) {
      if (!user.queue || activeGame.has(user.uid) || atGameLimit(user, t)) continue;
      if (user.sockets.size === 0 && t - user.emptySince >= timing.queueAwayMs) continue;
      const list = byControl.get(user.queue.control) || [];
      list.push(queueEntry(user));
      byControl.set(user.queue.control, list);
    }
    for (const [control, entries] of byControl) {
      for (const pair of matchmaker.pairQueue(entries, t, random)) {
        await startGame({ mode: "quick", control, whiteUid: pair.white.uid, blackUid: pair.black.uid });
      }
    }
    for (const user of users.values()) {
      if (!user.queue) continue;
      if (t - (user.queue.pushedAt || 0) >= timing.queueTickMs * 3) {
        user.queue.pushedAt = t;
        emitUser(user.uid, "queue:state", queueBody(user));
      }
    }
  }

  function arenaStatusOf(arena) {
    return arenaLib.status(arena, now());
  }

  function standingIndex(arenaId) {
    const map = new Map();
    const current = standings.get(arenaId);
    if (current) for (const row of current.rows) map.set(row.user_id, row);
    return map;
  }

  function arenaBody(arena, user) {
    const t = now();
    const member = arenaMember(arena.id, user.uid);
    const current = standings.get(arena.id);
    const all = current ? current.rows : [];
    let rows = all.slice(0, 100);
    if (all.length > 100) {
      const own = all.slice(100).find((row) => row.user_id === user.uid);
      if (own) rows.push(own);
    }
    rows = rows.map((row) => {
      const { user_id: _omitted, ...rest } = row;
      return rest;
    });
    const joined = !!member;
    return {
      id: arena.id,
      title: arena.title,
      control: arena.control,
      status: arenaLib.status(arena, t),
      startsInMs: Math.max(0, arena.startsAt - t),
      endsInMs: Math.max(0, arena.endsAt - t),
      joined,
      paused: joined && member.paused,
      searching: joined && !member.paused && !activeGame.has(user.uid),
      rows,
    };
  }

  function pushArena(arenaId) {
    const arena = arenas.get(arenaId);
    const watchers = arenaWatchers.get(arenaId);
    if (!arena || !watchers) return;
    for (const socket of watchers) {
      const user = getUser(socket.data.claims.uid);
      if (user && socket.connected) socket.emit("arena:state", arenaBody(arena, user));
    }
  }

  function refreshStandings(arenaId) {
    const running = standingsFlight.get(arenaId);
    if (running) {
      standingsAgain.add(arenaId);
      return running;
    }
    const flight = laravel
      .standings(arenaId)
      .then((rows) => {
        standings.set(arenaId, { rows, at: now() });
      })
      .catch((error) => log("laravel", "standings failed " + String(error && error.message)))
      .finally(() => {
        standingsFlight.delete(arenaId);
        if (standingsAgain.delete(arenaId)) return refreshStandings(arenaId);
        return undefined;
      });
    standingsFlight.set(arenaId, flight);
    return flight;
  }

  async function pollArenas() {
    let list;
    try {
      list = await laravel.arenas();
    } catch (error) {
      log("laravel", "arena poll failed " + String(error && error.message));
      return;
    }
    const seen = new Set();
    for (const item of list) {
      const id = String(item && item.id);
      const startsAt = Number(item.starts_at);
      const endsAt = Number(item.ends_at);
      if (!protocol.UUID_PATTERN.test(id) || !Number.isFinite(startsAt) || !Number.isFinite(endsAt) || !protocol.ARENA_CONTROLS.includes(item.time_control)) continue;
      seen.add(id);
      const existing = arenas.get(id);
      if (existing) {
        existing.title = String(item.title || "").slice(0, 120);
        existing.startsAt = startsAt;
        existing.endsAt = endsAt;
        existing.cancelled = false;
        continue;
      }
      arenas.set(id, { id, title: String(item.title || "").slice(0, 120), control: item.time_control, startsAt, endsAt, cancelled: false });
      try {
        for (const uid of await store.arenaMembers(id)) ensureMember(id, uid);
      } catch (error) {
        log("redis", "arena members read failed " + String(error && error.message));
      }
    }
    const t = now();
    for (const arena of arenas.values()) {
      if (!seen.has(arena.id) && !arena.cancelled && t < arena.endsAt) {
        arena.cancelled = true;
        pushArena(arena.id);
      }
      if (t > arena.endsAt + 600000) {
        arenas.delete(arena.id);
        arenaMembers.delete(arena.id);
        standings.delete(arena.id);
      }
    }
  }

  async function tickArenas(t) {
    for (const arena of arenas.values()) {
      if (!arenaLib.canPair(arena, t)) continue;
      const index = standingIndex(arena.id);
      const members = arenaMembers.get(arena.id);
      if (!members) continue;
      const list = [];
      for (const [uid, member] of members) {
        const user = getUser(uid);
        if (!user || member.paused || activeGame.has(uid)) continue;
        const watching = Array.from(user.sockets).some((socket) => socket.data.arenaWatch.has(arena.id));
        if (!watching) continue;
        const row = index.get(uid);
        list.push({
          uid,
          pid: user.pid,
          rating: ratingClassFor(user, arena.control),
          blocked: user.blocked,
          played: Math.max(member.played, row ? row.games : 0),
          rank: row ? row.rank : null,
          waitingSince: member.waitingSince,
          lastOpponentUid: member.lastOpponentUid,
          lastWhiteAt: user.lastWhiteAt,
          free: true,
        });
      }
      for (const pair of arenaLib.pairArena(arena, list, t, random)) {
        await startGame({ mode: "arena", control: arena.control, arenaId: arena.id, whiteUid: pair.white.uid, blackUid: pair.black.uid });
      }
    }
  }

  async function tick() {
    const t = now();
    try {
      expireSessions(t);
      cleanup(t);
      expireRematches(t);
      sweepGames();
      await tickQueue(t);
      if (t - lastArenaPair >= timing.arenaPairEveryMs) {
        lastArenaPair = t;
        await tickArenas(t);
      }
      if (t - lastStandingsRefresh >= 10000) {
        lastStandingsRefresh = t;
        for (const [id, watchers] of arenaWatchers) {
          if (watchers.size > 0 && arenaStatusOf(arenas.get(id) || { cancelled: true, startsAt: 0, endsAt: 0 }) === "running") refreshStandings(id).then(() => pushArena(id));
        }
      }
      if (t - lastArenaPush >= 5000) {
        lastArenaPush = t;
        for (const id of arenaWatchers.keys()) pushArena(id);
      }
      if (lobbyDirty) pushLobby();
    } catch (error) {
      log("tick", String(error && error.message));
    }
  }

  function on(socket, event, handler, kind) {
    socket.on(event, async (payload, ack) => {
      const reply = typeof ack === "function" ? ack : () => {};
      if (stopping) return reply(fail(ERRORS.unavailable));
      const user = getUser(socket.data.claims.uid);
      if (!user) return reply(fail(ERRORS.unauthorized));
      const t = now();
      if (socket.data.exp * 1000 <= t) {
        reply(fail(ERRORS.unauthorized));
        socket.emit("session:expired", {});
        socket.disconnect(true);
        return;
      }
      const bucket = kind === "move" ? ["m:" + user.uid, LIMITS.movesPerSecond] : ["e:" + user.uid, LIMITS.eventsPerSecond];
      if (limiter.hit(bucket[0], bucket[1], 1000, t)) return reply(fail(ERRORS.rateLimited));
      try {
        reply(await handler(user, objectOf(payload), t, socket));
      } catch (error) {
        log("handler", event + " " + String(error && error.message));
        reply(fail(ERRORS.unavailable));
      }
    });
  }

  function searchLobby(user, query) {
    const needle = query.toLowerCase();
    return lobbyListFor(user)
      .filter((player) => player.handle.toLowerCase().includes(needle))
      .slice(0, LIMITS.searchMax);
  }

  function uniqueCode() {
    for (let attempt = 0; attempt < 20; attempt += 1) {
      const code = String(crypto.randomInt(0, 1000000)).padStart(6, "0");
      if (!rooms.has(code)) return code;
    }
    return null;
  }

  function registerHandlers(socket) {
    on(socket, "session:refresh", (user, payload) => {
      const parsed = parseSignedSocketToken(String(payload.token || "").trim(), {
        secret: cfg.tokenSecret,
        audience: "chess",
        purpose: "socket-auth",
        maxTtlSeconds: 300,
      });
      const next = parsed ? readClaims(parsed) : null;
      if (!next || !sameSocketIdentity(socket.data.claims, next)) return fail(ERRORS.unauthorized);
      if (next.iat < socket.data.claims.iat) return ok({});
      socket.data.exp = Math.max(socket.data.exp, next.exp);
      socket.data.claims = next;
      applyClaims(user, next);
      return ok({});
    });

    on(socket, "lobby:enter", (user, payload) => {
      socket.data.lobby = { visible: payload.visible === true };
      lobbyDirty = true;
      return ok(lobbyBody(user));
    });
    on(socket, "lobby:leave", () => {
      socket.data.lobby = null;
      lobbyDirty = true;
      return ok({});
    });
    on(socket, "lobby:visibility", (user, payload) => {
      if (!socket.data.lobby) return fail(ERRORS.notAllowed);
      socket.data.lobby.visible = payload.visible === true;
      lobbyDirty = true;
      return ok({});
    });
    on(socket, "lobby:search", (user, payload, t) => {
      const query = typeof payload.q === "string" ? payload.q.trim() : "";
      if (query.length < LIMITS.searchMin || query.length > LIMITS.searchMaxLength) return fail(ERRORS.badRequest);
      if (limiter.hit("s:" + user.uid, LIMITS.searchesPerMinute, 60000, t)) return fail(ERRORS.rateLimited);
      return ok({ players: searchLobby(user, query) });
    });

    on(socket, "queue:join", (user, payload, t) => {
      if (!protocol.QUEUE_CONTROLS.includes(payload.control)) return fail(ERRORS.badRequest);
      if (activeGame.has(user.uid)) return fail(ERRORS.alreadyPlaying);
      if (atGameLimit(user, t)) return fail(ERRORS.rateLimited);
      if (!user.queue || user.queue.control !== payload.control) user.queue = { control: payload.control, joinedAt: t, pushedAt: t };
      return ok(queueBody(user));
    });
    on(socket, "queue:leave", (user) => {
      dropQueue(user, true);
      return ok({});
    });

    on(socket, "challenge:send", (user, payload, t) => {
      if (typeof payload.pid !== "string" || !protocol.controlOf(payload.control) || !protocol.COLOR_CHOICES.includes(payload.color)) return fail(ERRORS.badRequest);
      if (limiter.hit("c:" + user.uid, LIMITS.challengesPerMinute, 60000, t)) return fail(ERRORS.rateLimited);
      if (activeGame.has(user.uid)) return fail(ERRORS.alreadyPlaying);
      const target = getUser(pidIndex.get(payload.pid));
      if (
        !target ||
        target.uid === user.uid ||
        !lobbyVisible(target) ||
        activeGame.has(target.uid) ||
        blockedEither(user, target) ||
        pairHasChallenge(user.uid, target.uid) ||
        (declineCooldown.get(user.uid + ":" + target.uid) || 0) > t
      ) {
        return fail(ERRORS.unavailable);
      }
      const challenge = { id: crypto.randomUUID(), fromUid: user.uid, toUid: target.uid, control: payload.control, color: payload.color, expiresAt: t + timing.challengeMs };
      challenges.set(challenge.id, challenge);
      const theirs = payload.color === "random" ? "random" : protocol.opposite(payload.color);
      emitUser(target.uid, "challenge:incoming", { id: challenge.id, from: playerView(user), control: challenge.control, color: theirs, remainingMs: timing.challengeMs });
      return ok({ id: challenge.id, remainingMs: timing.challengeMs });
    });

    on(socket, "challenge:respond", async (user, payload, t) => {
      const challenge = typeof payload.id === "string" ? challenges.get(payload.id) : null;
      if (!challenge || challenge.toUid !== user.uid) return fail(ERRORS.notFound);
      const sender = getUser(challenge.fromUid);
      if (payload.accept !== true) {
        declineCooldown.set(challenge.fromUid + ":" + user.uid, t + timing.declineCooldownMs);
        closeChallenge(challenge, "declined");
        return ok({});
      }
      if (atGameLimit(user, t)) return fail(ERRORS.rateLimited);
      if (!sender || blockedEither(user, sender) || activeGame.has(user.uid) || activeGame.has(sender.uid)) {
        closeChallenge(challenge, "unavailable");
        return fail(ERRORS.unavailable);
      }
      challenges.delete(challenge.id);
      const senderColor = colorChoice(challenge.color, random);
      const body = { id: challenge.id, why: "accepted" };
      emitUser(challenge.fromUid, "challenge:closed", body);
      emitUser(challenge.toUid, "challenge:closed", body);
      const started = await startGame({
        mode: "challenge",
        control: challenge.control,
        whiteUid: senderColor === "white" ? sender.uid : user.uid,
        blackUid: senderColor === "white" ? user.uid : sender.uid,
      });
      return started ? ok({}) : fail(ERRORS.unavailable);
    });
    on(socket, "challenge:cancel", (user, payload) => {
      const challenge = typeof payload.id === "string" ? challenges.get(payload.id) : null;
      if (!challenge || challenge.fromUid !== user.uid) return fail(ERRORS.notFound);
      closeChallenge(challenge, "cancelled");
      return ok({});
    });

    on(socket, "room:create", (user, payload, t) => {
      if (!protocol.controlOf(payload.control) || !protocol.COLOR_CHOICES.includes(payload.color)) return fail(ERRORS.badRequest);
      if (limiter.hit("rc:" + user.uid, LIMITS.roomCreatePerMinute, 60000, t)) return fail(ERRORS.rateLimited);
      if (activeGame.has(user.uid)) return fail(ERRORS.alreadyPlaying);
      dropRoom(user, false);
      const code = uniqueCode();
      if (!code) return fail(ERRORS.unavailable);
      rooms.set(code, { code, ownerUid: user.uid, control: payload.control, color: payload.color, expiresAt: t + timing.roomTtlMs });
      user.roomCode = code;
      const body = roomBody(user);
      emitUser(user.uid, "room:state", body);
      return ok(body);
    });
    on(socket, "room:join", async (user, payload, t) => {
      if (typeof payload.code !== "string" || !protocol.CODE_PATTERN.test(payload.code)) return fail(ERRORS.badRequest);
      const address = clientIpFromHandshake(socket.handshake, cfg.trustedProxyHops) || "unknown";
      if (
        limiter.hit("rj:" + user.uid, LIMITS.roomJoinPerMinute, 60000, t) ||
        limiter.hit("rja:" + address, LIMITS.roomJoinPerAddressPerMinute, 60000, t)
      ) {
        return fail(ERRORS.rateLimited);
      }
      const room = rooms.get(payload.code);
      if (!room || room.expiresAt <= t) return fail(ERRORS.notFound);
      if (room.ownerUid === user.uid) return fail(ERRORS.notAllowed);
      if (atGameLimit(user, t)) return fail(ERRORS.rateLimited);
      const owner = getUser(room.ownerUid);
      if (activeGame.has(user.uid)) return fail(ERRORS.alreadyPlaying);
      if (!owner || activeGame.has(owner.uid) || blockedEither(user, owner)) return fail(ERRORS.unavailable);
      const ownerColor = colorChoice(room.color, random);
      const started = await startGame({
        mode: "friend",
        control: room.control,
        whiteUid: ownerColor === "white" ? owner.uid : user.uid,
        blackUid: ownerColor === "white" ? user.uid : owner.uid,
      });
      if (!started) return fail(ERRORS.unavailable);
      dropRoom(owner, true);
      return ok({});
    });
    on(socket, "room:cancel", (user) => {
      dropRoom(user, true);
      return ok({});
    });

    on(socket, "game:sync", (user, payload) => {
      const game = lookupGame(user, payload.id);
      if (!game) return fail(ERRORS.notFound);
      socket.join("g:" + game.id);
      const rating = finishedRating.get(game.id);
      if (rating) socket.emit("game:rating", rating);
      return ok(gameViewFor(game, user.uid));
    });
    on(socket, "game:move", (user, payload, t) => handleMove(user, payload, t), "move");
    on(socket, "game:resign", (user, payload) => handleResign(user, payload));
    on(socket, "game:abort", (user, payload) => handleAbort(user, payload));
    on(socket, "game:draw", (user, payload) => handleDraw(user, payload));
    on(socket, "game:phrase", (user, payload) => handlePhrase(user, payload));
    on(socket, "game:rematch", (user, payload) => handleRematch(user, payload));

    on(socket, "arena:watch", async (user, payload) => {
      const arena = typeof payload.id === "string" ? arenas.get(payload.id) : null;
      if (!arena) return fail(ERRORS.notFound);
      socket.data.arenaWatch.add(arena.id);
      let watchers = arenaWatchers.get(arena.id);
      if (!watchers) {
        watchers = new Set();
        arenaWatchers.set(arena.id, watchers);
      }
      watchers.add(socket);
      const known = standings.get(arena.id);
      if (!known || now() - known.at > 5000) await refreshStandings(arena.id);
      return ok(arenaBody(arena, user));
    });
    on(socket, "arena:unwatch", (user, payload) => {
      if (typeof payload.id !== "string") return fail(ERRORS.badRequest);
      socket.data.arenaWatch.delete(payload.id);
      const watchers = arenaWatchers.get(payload.id);
      if (watchers) watchers.delete(socket);
      return ok({});
    });
    on(socket, "arena:join", async (user, payload, t) => {
      const arena = typeof payload.id === "string" ? arenas.get(payload.id) : null;
      if (!arena) return fail(ERRORS.notFound);
      if (!arenaLib.canJoin(arena, t)) return fail(ERRORS.notAllowed);
      const member = ensureMember(arena.id, user.uid);
      member.paused = false;
      member.waitingSince = t;
      try {
        await store.addArenaMember(arena.id, user.uid);
      } catch (error) {
        log("redis", "arena member write failed " + String(error && error.message));
      }
      pushArena(arena.id);
      return ok({});
    });
    on(socket, "arena:pause", (user, payload) => {
      const arena = typeof payload.id === "string" ? arenas.get(payload.id) : null;
      const member = arena ? arenaMember(arena.id, user.uid) : null;
      if (!member) return fail(ERRORS.notFound);
      member.paused = true;
      pushArena(arena.id);
      return ok({});
    });
  }

  io.on("connection", (socket) => {
    const claims = socket.data.claims;
    let user = getUser(claims.uid);
    if (!user) user = newUser(claims);
    socket.data.uid = claims.uid;
    socket.data.exp = claims.exp;
    socket.data.lobby = null;
    socket.data.arenaWatch = new Set();
    applyClaims(user, claims);
    user.sockets.add(socket);
    user.emptySince = null;
    socket.join("u:" + user.uid);

    const gameId = activeGame.get(user.uid);
    if (gameId) {
      socket.join("g:" + gameId);
      const game = games.get(gameId);
      if (game) syncPresence(game, user.uid);
    }

    registerHandlers(socket);
    socket.emit("session:state", sessionState(user));

    socket.on("disconnect", () => {
      user.sockets.delete(socket);
      for (const [id, watchers] of arenaWatchers) {
        watchers.delete(socket);
        if (watchers.size === 0) arenaWatchers.delete(id);
      }
      lobbyDirty = true;
      if (user.sockets.size === 0) {
        user.emptySince = now();
        const id = activeGame.get(user.uid);
        const game = id ? games.get(id) : null;
        if (game && game.status === "active") syncPresence(game, user.uid);
      }
    });
  });

  async function restoreGames() {
    const records = await store.loadGames();
    const t = now();
    for (const record of records) {
      const game = G.fromRecord(record, limits, t, true);
      if (!game || game.status !== "active") continue;
      games.set(game.id, game);
      activeGame.set(game.white.uid, game.id);
      activeGame.set(game.black.uid, game.id);
      if (game.arenaId) {
        ensureMember(game.arenaId, game.white.uid);
        ensureMember(game.arenaId, game.black.uid);
      }
    }
    for (const payload of await store.loadResults()) {
      jobs.set(payload.id, { payload, attempt: 0, timer: null });
    }
    for (const id of jobs.keys()) {
      const timer = setTimeout(() => runJob(id), 500);
      timer.unref();
    }
  }

  async function start() {
    await store.ping();
    await restoreGames();
    await new Promise((resolve, reject) => {
      httpServer.once("error", reject);
      httpServer.listen(cfg.port, cfg.host, resolve);
    });
    timers.push(setInterval(tick, 500));
    timers.push(setInterval(pollArenas, timing.arenaPollMs));
    pollArenas();
    return httpServer.address();
  }

  async function shutdown() {
    if (stopping) return;
    stopping = true;
    for (const timer of timers) clearInterval(timer);
    for (const job of jobs.values()) if (job.timer) clearTimeout(job.timer);
    await Promise.allSettled(Array.from(locks.values()));
    const t = now();
    for (const game of games.values()) {
      if (game.status !== "active") continue;
      try {
        await store.saveGame(G.toRecord(game, t));
      } catch (error) {
        log("redis", "shutdown write failed " + String(error && error.message));
      }
    }
    try {
      io.close();
    } catch (_) {}
    try {
      httpServer.close();
    } catch (_) {}
  }

  return { start, shutdown, io, httpServer, health, state: { users, games, jobs, arenas, rooms, challenges } };
}

async function main() {
  const loaded = loadEnvFiles();
  const cfg = buildConfig(process.env);
  if (!cfg.tokenSecret || !cfg.internalSecret) {
    console.error("[chess:start] CHESS_TOKEN_SECRET and CHESS_INTERNAL_SECRET are required");
    process.exit(1);
  }
  const options = {
    host: cfg.redisHost,
    port: cfg.redisPort,
    db: cfg.redisDb,
    connectTimeout: cfg.redisTimeoutMs,
    lazyConnect: true,
    maxRetriesPerRequest: 1,
  };
  if (cfg.redisPassword) options.password = cfg.redisPassword;
  const redis = new Redis(options);
  redis.on("error", () => {});

  const server = createChessServer(cfg, { redis });
  try {
    await redis.connect();
    const address = await server.start();
    console.log("[chess:listening] " + address.address + ":" + address.port + " path=" + cfg.socketPath + " SINGLE-INSTANCE only");
  } catch (error) {
    console.error("[chess:env] loaded: " + (loaded.length > 0 ? loaded.join(", ") : "none"));
    console.error("[chess:start] " + String(error && error.message ? error.message : error));
    process.exit(1);
  }

  const stop = async () => {
    await server.shutdown();
    try {
      await redis.quit();
    } catch (_) {}
    process.exit(0);
  };
  process.on("SIGINT", stop);
  process.on("SIGTERM", stop);
  process.on("uncaughtException", (error) => {
    console.error("[chess:uncaughtException] " + String(error && error.message ? error.message : error));
    process.exit(1);
  });
  process.on("unhandledRejection", (reason) => {
    console.error("[chess:unhandledRejection] " + String(reason && reason.message ? reason.message : reason));
  });
}

if (require.main === module) {
  main();
}

module.exports = { createChessServer, buildConfig, readClaims };
