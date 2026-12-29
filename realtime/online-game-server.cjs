"use strict";

const path = require("path");
const fs = require("fs");
const os = require("os");
const crypto = require("crypto");
const http = require("http");
const dotenv = require("dotenv");
const mysql = require("mysql2/promise");
const Redis = require("ioredis");
const { Server } = require("socket.io");
const { createAdapter } = require("@socket.io/redis-adapter");
const { cachedBadWords, cleanName, containsBadWord: containsBadWordIn } = require("./lib/bad-words.cjs");
const {
  parseSignedSocketToken,
  sameSocketIdentity,
  sessionIsActive,
  sessionSupportAdmin,
  authorizeSupportTicket,
} = require("./lib/socket-token.cjs");
const net = require("net");
const { clientIpFromHandshake } = require("./lib/client-ip.cjs");
const {
  TOO_MANY_CONNECTIONS,
  admitSocket,
  resolveSocketsPerIdentity,
} = require("./lib/socket-cap.cjs");
const { textOf } = require("./lib/client-text.cjs");
const { createSocketHandler } = require("./lib/socket-handler.cjs");
const {
  maskLiveSpectatorEntry,
  maskLiveSpectatorQuestions,
} = require("./lib/spectator-mask.cjs");
const {
  STEPS_TO_WIN,
  ROPE_LIMIT,
  COUNTDOWN_MS,
  TIEBREAK_INTRO_MS,
  TIEBREAK_MS,
  LATE_ANSWER_MS,
  IDLE_END_MS,
  TIME_LIMITS_SEC,
  DEFAULT_TIME_LIMIT_SEC,
  REPEAT_DISTANCE,
  MISTAKES_SHOWN,
  PROTOCOL,
  NAME_MIN_LENGTH,
  NAME_MAX_LENGTH,
  ALIVE_MS,
  GOODBYE_MS,
  REMATCH_OFFER_MS,
} = require("./lib/online-match/rules.cjs");
const { refusal } = require("./lib/online-match/codes.cjs");
const { buildQuestionPayload } = require("./lib/online-match/payload.cjs");
const { holdFor } = require("./lib/online-match/wait.cjs");
const { leadOf, ropeOf, ropeEnding, isDecided, winnerFor } = require("./lib/online-match/endings.cjs");
const clock = require("./lib/online-match/clock.cjs");
const tiebreak = require("./lib/online-match/tiebreak.cjs");
const { buildBank, rangeFor } = require("./lib/online-match/math.cjs");
const {
  buildBotConfig,
  computeBotDelayMs,
  chooseBotAnswer,
  readingTimeMs,
} = require("./lib/bot.cjs");
const { splitQuestionQueues, arrangeQueue } = require("./lib/question-queue.cjs");
const {
  roomOpponentType,
  markPreStartClose,
  CLOSE_WAIT_TIMEOUT,
  CLOSE_HOST_LEFT,
} = require("./lib/room-funnel.cjs");
const lobby = require("./lib/lobby-directory.cjs");
const { liveRoomCount } = require("./lib/live-rooms.cjs");
const { storeGameResult } = require("./lib/game-result-store.cjs");
const roomReport = require("./lib/room-report-store.cjs");
const { createRoomReportHandler } = require("./lib/room-report-handler.cjs");
const { appendDeadLetter } = require("./lib/result-dead-letter.cjs");
const { openLiveGame } = require("./lib/live-game.cjs");
const { newMark } = require("./lib/live-marks.cjs");

const envPath =
  process.env.GAME_ONLINE_ENV || path.resolve(process.cwd(), ".env");
dotenv.config({ path: envPath, quiet: true });

function toInt(value, fallback, min, max) {
  var num = parseInt(textOf(value), 10);
  if (!Number.isFinite(num)) num = fallback;
  if (typeof min === "number" && num < min) num = min;
  if (typeof max === "number" && num > max) num = max;
  return num;
}

function toFloat(value, fallback, min, max) {
  var num = parseFloat(String(value == null ? "" : value));
  if (!Number.isFinite(num)) num = fallback;
  if (typeof min === "number" && num < min) num = min;
  if (typeof max === "number" && num > max) num = max;
  return num;
}

function toBool(value, fallback) {
  var text = String(value == null ? "" : value)
    .trim()
    .toLowerCase();
  if (text === "") return !!fallback;
  return text === "1" || text === "true" || text === "on" || text === "yes";
}

function toTrimmed(value, fallback) {
  var text = String(value == null ? "" : value).trim();
  return text === "" ? String(fallback || "") : text;
}

function toOptionalSecret(value) {
  var text = String(value == null ? "" : value).trim();
  if (!text) return "";
  if (text.toLowerCase() === "null") return "";
  return text;
}

function parseCorsOrigins(raw) {
  var text = String(raw == null ? "" : raw);
  if (!text.trim()) return [];
  return text
    .split(",")
    .map(function (item) {
      return item.trim();
    })
    .filter(Boolean);
}

function buildDefaultCorsOrigins(values) {
  var inputs = Array.isArray(values) ? values : [values];
  var seen = new Set();
  var origins = [];

  function pushOrigin(origin) {
    if (!origin || seen.has(origin)) return;
    seen.add(origin);
    origins.push(origin);
  }

  inputs.forEach(function (value) {
    var text = String(value == null ? "" : value).trim();
    if (!text) return;

    try {
      var parsed = new URL(text);
      pushOrigin(parsed.origin);

      var host = String(parsed.hostname || "").toLowerCase();
      if (host !== "127.0.0.1" && host !== "localhost") {
        return;
      }

      var protocol = parsed.protocol === "https:" ? "https://" : "http://";
      var port = parsed.port ? ":" + parsed.port : "";
      pushOrigin(protocol + "127.0.0.1" + port);
      pushOrigin(protocol + "localhost" + port);
    } catch (_) {
      // Ignore malformed fallback origins and keep explicit env overrides authoritative.
    }
  });

  return origins;
}

function visibleText(input) {
  return cleanName(textOf(input))
    .replace(/[<>]/g, "")
    .replace(/\s+/g, " ")
    .trim();
}

function sanitizeTeamName(input, fallback) {
  var text = visibleText(input);

  if (!text) text = String(fallback || "Foydalanuvchi");
  if (text.length > 32) text = text.slice(0, 32);
  return text;
}

function readPlayerName(input) {
  var name = Array.from(visibleText(input)).slice(0, NAME_MAX_LENGTH).join("").trim();
  var readable = name.match(/[\p{L}\p{N}]/gu);
  if (!readable || readable.length < NAME_MIN_LENGTH) return { name: "", refusal: "name_too_short" };
  if (!isNameAllowed(name)) return { name: "", refusal: "name_not_allowed" };

  return { name: name, refusal: "" };
}

function sanitizeRoomCode(input) {
  return textOf(input)
    .replace(/[^0-9]/g, "")
    .slice(0, 6);
}

function safeSubjectName(input) {
  var text = String(input == null ? "" : input)
    .replace(/[<>]/g, "")
    .replace(/[\r\n\t]+/g, " ")
    .replace(/\s+/g, " ")
    .trim();
  if (!text) return "Mavzu";
  if (text.length > 80) return text.slice(0, 80);
  return text;
}

const ROOM_MODES = ["subject", "math"];
const ROOM_VISIBILITIES = ["private", "public"];
const OPPONENT_TYPES = ["human", "bot"];
const MATH_OPERATIONS = ["+", "-", "*", "/", "compare"];
const MATH_DIFFICULTIES = ["1", "2", "3"];
const MATH_WIDENED = Object.freeze(
  MATH_OPERATIONS.flatMap(function (operation) {
    return MATH_DIFFICULTIES.filter(function (difficulty) {
      return rangeFor(operation, difficulty).widened;
    }).map(function (difficulty) {
      return { operation: operation, difficulty: difficulty };
    });
  }),
);
const MATH_DIFFICULTY_LABELS = {
  "1": "1 xonali",
  "2": "2 xonali",
  "3": "3 xonali",
};

function normalizeRoomMode(value) {
  var mode = textOf(value)
    .toLowerCase()
    .trim();
  return ROOM_MODES.indexOf(mode) >= 0 ? mode : "subject";
}

// An unknown or absent visibility is private: the least-privileged sibling, so a
// malformed payload can never publish a room.
function normalizeRoomVisibility(value) {
  var visibility = textOf(value)
    .toLowerCase()
    .trim();
  return ROOM_VISIBILITIES.indexOf(visibility) >= 0 ? visibility : "private";
}

function normalizeContentLanguage(value) {
  var text = textOf(value)
    .toLowerCase()
    .trim();
  return /^[a-z]{2}$/.test(text) ? text : "";
}

function normalizeOpponentType(value) {
  var type = textOf(value)
    .toLowerCase()
    .trim();
  return OPPONENT_TYPES.indexOf(type) >= 0 ? type : "human";
}

function normalizeMathOperations(list) {
  var input = [];
  if (Array.isArray(list)) {
    input = list;
  } else if (typeof list === "string") {
    input = list.split("");
  }

  var out = [];
  var seen = new Set();
  input.forEach(function (item) {
    var op = textOf(item).trim();
    if (MATH_OPERATIONS.indexOf(op) === -1) return;
    if (seen.has(op)) return;
    seen.add(op);
    out.push(op);
  });
  return out;
}

function normalizeMathDifficulty(value) {
  var safe = textOf(value)
    .toLowerCase()
    .trim();
  return MATH_DIFFICULTIES.indexOf(safe) >= 0 ? safe : "1";
}

function containsBadWord(name) {
  return containsBadWordIn(name, cachedBadWords());
}

function isNameAllowed(name) {
  if (!name) return false;
  return !containsBadWord(name);
}

function nowSec() {
  return Math.floor(Date.now() / 1000);
}

function randomCode(length) {
  var alphabet = "0123456789";
  var out = "";
  var i;
  for (i = 0; i < length; i += 1) {
    out += alphabet.charAt(crypto.randomInt(alphabet.length));
  }
  return out;
}

function randomInt(min, max) {
  var low = toInt(min, 0);
  var high = toInt(max, low);
  if (high < low) {
    var tmp = high;
    high = low;
    low = tmp;
  }
  return crypto.randomInt(low, high + 1);
}

function shuffleInPlace(array) {
  var i;
  for (i = array.length - 1; i > 0; i -= 1) {
    var j = crypto.randomInt(i + 1);
    var t = array[i];
    array[i] = array[j];
    array[j] = t;
  }
  return array;
}

const cfg = {
  host: toTrimmed(process.env.GAME_ONLINE_HOST, "127.0.0.1"),
  port: toInt(process.env.GAME_ONLINE_PORT || process.env.PORT, 3100, 1, 65535),
  socketPath: (function () {
    var p = toTrimmed(process.env.GAME_ONLINE_SOCKET_PATH, "/socket.io");
    if (p.charAt(0) !== "/") p = "/" + p;
    return p.replace(/\/+$/, "") || "/socket.io";
  })(),
  corsOrigins: parseCorsOrigins(process.env.GAME_ONLINE_CORS_ORIGINS),
  tokenSecret: toTrimmed(process.env.GAME_ONLINE_TOKEN_SECRET, ""),
  roomWaitTimeoutSeconds: toInt(
    process.env.GAME_ONLINE_ROOM_WAIT_TIMEOUT_SECONDS,
    900,
    60,
    86400,
  ),
  publicRoomsEnabled: toBool(
    process.env.GAME_ONLINE_PUBLIC_ROOMS_ENABLED,
    false,
  ),
  publicLobbyMax: toInt(process.env.GAME_ONLINE_PUBLIC_LOBBY_MAX, 200, 1, 5000),
  publicLobbyPage: toInt(process.env.GAME_ONLINE_PUBLIC_LOBBY_PAGE, 20, 1, 50),
  // A public room expires sooner than a private one: an abandoned public room is
  // visible clutter in the directory, an abandoned private one is not.
  publicWaitTimeoutSeconds: toInt(
    process.env.GAME_ONLINE_PUBLIC_WAIT_TIMEOUT_SECONDS,
    600,
    60,
    86400,
  ),
  inviteTtlSec: toInt(
    process.env.GAME_ONLINE_INVITE_TTL_SECONDS,
    900,
    60,
    86400,
  ),
  watchTtlSec: toInt(
    process.env.GAME_ONLINE_WATCH_TTL_SECONDS,
    21600,
    300,
    86400,
  ),
  appUrl: toTrimmed(
    process.env.GAME_ONLINE_APP_URL || process.env.APP_URL,
    "",
  ).replace(/\/+$/, ""),
  internalApiSecret: toTrimmed(process.env.GAME_ONLINE_INTERNAL_SECRET, ""),
  internalApiTimeoutMs: toInt(
    process.env.GAME_ONLINE_INTERNAL_API_TIMEOUT_MS,
    8000,
    1000,
    30000,
  ),
  matchGraceSeconds: toInt(
    process.env.GAME_ONLINE_MATCH_GRACE_SECONDS,
    45,
    10,
    300,
  ),
  pingIntervalMs: toInt(process.env.GAME_ONLINE_PING_INTERVAL_MS, 10000, 5000, 60000),
  pingTimeoutMs: toInt(process.env.GAME_ONLINE_PING_TIMEOUT_MS, 8000, 4000, 60000),
  resultTtlSeconds: toInt(
    process.env.GAME_ONLINE_RESULT_TTL_SECONDS,
    300,
    30,
    3600,
  ),
  dbPoolSize: toInt(process.env.GAME_ONLINE_DB_POOL, 20, 2, 100),
  dbHost: toTrimmed(process.env.DB_HOST, "127.0.0.1"),
  dbPort: toInt(process.env.DB_PORT, 3306, 1, 65535),
  dbName: toTrimmed(
    process.env.DB_DATABASE || process.env.DB_NAME,
    "edugames",
  ),
  dbUser: toTrimmed(
    process.env.DB_USERNAME || process.env.DB_USER,
    "edugames",
  ),
  dbPass: String(
    process.env.DB_PASSWORD != null
      ? process.env.DB_PASSWORD
      : process.env.DB_PASS == null
        ? ""
        : process.env.DB_PASS,
  ),
  redisHost: toTrimmed(process.env.REDIS_HOST, "127.0.0.1"),
  redisPort: toInt(process.env.REDIS_PORT, 6379, 1, 65535),
  redisPassword: toOptionalSecret(process.env.REDIS_PASSWORD),
  redisDb: toInt(process.env.REDIS_DB, 0, 0, 15),
  redisTimeout: toFloat(process.env.REDIS_TIMEOUT, 1.5, 0.2, 10),
  trustedProxyHops: toInt(process.env.GAME_ONLINE_TRUSTED_PROXY_HOPS, 1, 0, 10),
  maxSocketsPerIdentity: resolveSocketsPerIdentity(
    process.env.GAME_ONLINE_MAX_SOCKETS_PER_IDENTITY,
    200,
  ),
};

if (cfg.corsOrigins.length === 0) {
  cfg.corsOrigins = buildDefaultCorsOrigins([
    process.env.GAME_ONLINE_APP_URL,
    process.env.APP_URL,
    process.env.PUBLIC_APP_URL,
  ]);
}

if (!cfg.tokenSecret) {
  throw new Error("GAME_ONLINE_TOKEN_SECRET kiritilishi shart.");
}

if (cfg.tokenSecret === "edugames-online-default-secret") {
  throw new Error(
    "GAME_ONLINE_TOKEN_SECRET xavfsiz qiymatga almashtirilishi kerak.",
  );
}

if (!cfg.appUrl) {
  throw new Error("GAME_ONLINE_APP_URL yoki APP_URL kiritilishi shart.");
}

if (!cfg.internalApiSecret) {
  throw new Error("GAME_ONLINE_INTERNAL_SECRET kiritilishi shart.");
}

if (typeof fetch !== "function") {
  throw new Error("Node.js 18+ yoki global fetch talab qilinadi.");
}

const dbPool = mysql.createPool({
  host: cfg.dbHost,
  port: cfg.dbPort,
  user: cfg.dbUser,
  password: cfg.dbPass,
  database: cfg.dbName,
  charset: "utf8mb4",
  waitForConnections: true,
  connectionLimit: cfg.dbPoolSize,
  queueLimit: 0,
});

function sqlDateTime(ms) {
  if (!Number.isFinite(ms) || ms <= 0) return null;
  var d = new Date(ms);
  function two(num) {
    return String(num).padStart(2, "0");
  }
  return (
    d.getFullYear() +
    "-" +
    two(d.getMonth() + 1) +
    "-" +
    two(d.getDate()) +
    " " +
    two(d.getHours()) +
    ":" +
    two(d.getMinutes()) +
    ":" +
    two(d.getSeconds())
  );
}

function logServerError(scope, err) {
  var safeScope = String(scope || "unknown");
  var message = "Unknown error";
  if (err && typeof err.message === "string" && err.message.trim()) {
    message = err.message.trim();
  } else if (typeof err === "string" && err.trim()) {
    message = err.trim();
  }
  try {
    process.stderr.write("[online-ws:" + safeScope + "] " + message + "\n");
  } catch (_) {}
}

const APP_REFUSAL_CODES = ["set_not_found", "set_not_public", "set_too_small", "user_not_found"];

async function fetchJsonFromApp(pathname, query) {
  var url = new URL(cfg.appUrl + pathname);
  var params = query || {};
  Object.keys(params).forEach(function (key) {
    var value = params[key];
    if (value == null || value === "") return;
    url.searchParams.set(key, String(value));
  });

  var controller = new AbortController();
  var timeoutId = setTimeout(function () {
    controller.abort();
  }, cfg.internalApiTimeoutMs);
  var response;

  try {
    response = await fetch(url.toString(), {
      method: "GET",
      headers: {
        Accept: "application/json",
        "X-Game-Online-Secret": cfg.internalApiSecret,
      },
      signal: controller.signal,
    });
  } catch (err) {
    if (err && err.name === "AbortError") {
      throw new Error("Laravel endpoint timeout.");
    }
    throw err;
  } finally {
    clearTimeout(timeoutId);
  }

  var payload = null;
  try {
    payload = await response.json();
  } catch (_) {
    payload = null;
  }

  if (!response.ok) {
    var errorText =
      payload && typeof payload.error === "string" && payload.error.trim()
        ? payload.error.trim()
        : "Laravel endpoint error";
    var appError = new Error(errorText);
    appError.appCode = payload && typeof payload.error_code === "string" ? payload.error_code : "";
    throw appError;
  }

  if (!payload || typeof payload !== "object") {
    throw new Error("Laravel endpoint invalid JSON.");
  }

  return payload;
}

// The probe names the columns this process writes, not just the table: a table
// that exists without them boots clean and then loses every match record to an
// upsert that fails on each retry.
const REQUIRED_ONLINE_STATS_TABLES = Object.freeze([
  {
    table: "online_game_results",
    columns: [
      "room_code", "subject_id", "subject_name", "host_user_id", "guest_user_id",
      "host_identity", "guest_identity", "host_name", "guest_name", "host_score", "guest_score",
      "winner", "finish_reason", "rope_position", "rope_limit", "time_limit_sec", "remaining_sec",
      "started_at", "ended_at", "duration_ms",
    ],
  },
  {
    table: "online_game_rooms",
    columns: [
      "room_code", "mode", "visibility", "subject_id", "subject_name", "host_user_id", "guest_user_id",
      "host_identity", "guest_identity", "host_name", "guest_name", "status", "winner", "finish_reason",
      "time_limit_sec", "created_at", "joined_at", "started_at", "ended_at", "last_activity_at", "matches_played",
      "opponent_type",
    ],
  },
  {
    table: "online_game_room_reports",
    columns: [
      "reporter_user_id",
      "reported_user_id",
      "room_code",
      "reason_code",
      "created_at",
    ],
  },
  { table: "sessions", columns: ["id"] },
]);

let onlineStatsSchemaChecked = false;

async function assertOnlineStatsTablesReady() {
  if (onlineStatsSchemaChecked) return;

  var i;
  for (i = 0; i < REQUIRED_ONLINE_STATS_TABLES.length; i += 1) {
    var required = REQUIRED_ONLINE_STATS_TABLES[i];
    var tableName = required.table;
    var columnList = required.columns.join(", ");
    try {
      await dbPool.query(
        "SELECT " + columnList + " FROM " + tableName + " LIMIT 0",
      );
    } catch (err) {
      throw new Error(
        'Required table "' +
          tableName +
          '" is missing or does not carry the columns this server writes (' +
          columnList +
          "). Run Laravel migrations before starting realtime server.",
      );
    }
  }

  onlineStatsSchemaChecked = true;
}

function flattenRows(rows) {
  var values = [];
  rows.forEach(function (row) {
    row.forEach(function (value) {
      values.push(value);
    });
  });
  return values;
}

async function bulkInsertRows(connection, tableName, columns, rows, chunkSize) {
  if (!connection || !rows || !rows.length) return;

  var size = toInt(chunkSize, 100, 1, 500);
  var rowPlaceholder = "(" + columns.map(function () {
    return "?";
  }).join(", ") + ")";

  var offset;
  for (offset = 0; offset < rows.length; offset += size) {
    var chunk = rows.slice(offset, offset + size);
    var placeholders = chunk.map(function () {
      return rowPlaceholder;
    }).join(", ");

    await connection.execute(
      "INSERT INTO " +
        tableName +
        " (" +
        columns.join(", ") +
        ") VALUES " +
        placeholders,
      flattenRows(chunk),
    );
  }
}

function buildFinishedMatchSnapshot(room) {
  if (!room || room.status !== "finished") return null;

  var host = room.players && room.players.host ? room.players.host : null;
  var guest = room.players && room.players.guest ? room.players.guest : null;
  if (!host || !guest) return null;

  var snapshot = {
    roomCode: String(room.code || "").slice(0, 16),
    subjectId: toInt(room.subject && room.subject.id, 0, 0),
    subjectName: safeSubjectName(room.subject && room.subject.name),
    hostUserId: toInt(host.userId, 0, 0),
    guestUserId: toInt(guest.userId, 0, 0),
    hostIdentity: String(host.identityId || "").slice(0, 191),
    guestIdentity: String(guest.identityId || "").slice(0, 191),
    hostName: sanitizeTeamName(host.name, "Foydalanuvchi"),
    guestName: sanitizeTeamName(guest.name, "Foydalanuvchi"),
    hostScore: toInt(host.score, 0),
    guestScore: toInt(guest.score, 0),
    winner: String(room.winner || "draw").slice(0, 16),
    finishReason: String(room.finishReason || "unknown").slice(0, 32),
    ropePosition: toFloat(room.rope && room.rope.position, 0),
    ropeLimit: toFloat(room.rope && room.rope.limit, 0),
    timeLimitSec: toInt(room.timeLimitSec, 0, 0),
    remainingSec: toInt(room.remainingSec, 0, 0),
    startedAt: sqlDateTime(room.startedAt),
    endedAt: sqlDateTime(room.endedAt || Date.now()) || sqlDateTime(Date.now()),
    durationMs: 0,
    matchesPlayed: toInt(room.completedMatchCount, 0, 0),
  };

  if (
    Number.isFinite(room.startedAt) &&
    Number.isFinite(room.endedAt) &&
    room.startedAt > 0 &&
    room.endedAt > 0
  ) {
    snapshot.durationMs = Math.max(
      0,
      Math.min(2147483647, room.endedAt - room.startedAt),
    );
  }

  return snapshot;
}

function buildRoomSnapshot(room, overrides) {
  if (!room || !room.players) return null;

  var host = room.players.host || null;
  var guest = room.players.guest || null;
  if (!host || !guest) return null;

  var applied = overrides && typeof overrides === "object" ? overrides : {};
  var status =
    typeof applied.status === "string" && applied.status.trim()
      ? applied.status.trim()
      : String(room.status || "waiting");
  var lastActivityAt = Number.isFinite(applied.lastActivityAt)
    ? applied.lastActivityAt
    : Number.isFinite(room.lastActivityAt)
      ? room.lastActivityAt
      : Date.now();
  var endedAt = applied.markClosed
    ? sqlDateTime(room.endedAt || lastActivityAt)
    : sqlDateTime(room.endedAt);

  return {
    roomCode: String(room.code || "").slice(0, 16),
    mode: String(room.mode || "private").slice(0, 24),
    visibility: String(room.visibility || "private").slice(0, 24),
    subjectId: toInt(room.subject && room.subject.id, 0, 0),
    subjectName: safeSubjectName(room.subject && room.subject.name),
    hostUserId: toInt(host.userId, 0, 0),
    guestUserId: toInt(guest.userId, 0, 0),
    hostIdentity: String(host.identityId || "").slice(0, 191),
    guestIdentity: String(guest.identityId || "").slice(0, 191),
    hostName: sanitizeTeamName(host.name, "Foydalanuvchi"),
    guestName: sanitizeTeamName(guest.name, "Foydalanuvchi"),
    status: status.slice(0, 32),
    opponentType: roomOpponentType(room),
    winner: String(room.winner || "").slice(0, 16) || null,
    finishReason: String(room.finishReason || "").slice(0, 32) || null,
    timeLimitSec: toInt(room.timeLimitSec, 0, 0),
    createdAt: sqlDateTime(room.createdAt || Date.now()) || sqlDateTime(Date.now()),
    joinedAt: sqlDateTime(room.guestJoinedAt),
    startedAt: sqlDateTime(room.startedAt),
    endedAt: endedAt,
    lastActivityAt: sqlDateTime(lastActivityAt) || sqlDateTime(Date.now()),
    matchesPlayed: toInt(
      Object.prototype.hasOwnProperty.call(applied, "matchesPlayed")
        ? applied.matchesPlayed
        : room.completedMatchCount,
      0,
      0,
    ),
  };
}

async function upsertRoomSnapshot(connection, snapshot) {
  await connection.execute(
    "INSERT INTO online_game_rooms (" +
      "room_code, mode, visibility, subject_id, subject_name, host_user_id, guest_user_id, " +
      "host_identity, guest_identity, host_name, guest_name, status, winner, finish_reason, " +
      "time_limit_sec, created_at, joined_at, started_at, ended_at, last_activity_at, matches_played, " +
      "opponent_type" +
      ") VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) " +
      "ON DUPLICATE KEY UPDATE " +
      "mode = VALUES(mode), " +
      "visibility = VALUES(visibility), " +
      "subject_id = VALUES(subject_id), " +
      "subject_name = VALUES(subject_name), " +
      "host_user_id = VALUES(host_user_id), " +
      "guest_user_id = VALUES(guest_user_id), " +
      "host_identity = VALUES(host_identity), " +
      "guest_identity = VALUES(guest_identity), " +
      "host_name = VALUES(host_name), " +
      "guest_name = VALUES(guest_name), " +
      "status = VALUES(status), " +
      "winner = VALUES(winner), " +
      "finish_reason = VALUES(finish_reason), " +
      "time_limit_sec = VALUES(time_limit_sec), " +
      "joined_at = COALESCE(VALUES(joined_at), joined_at), " +
      "started_at = COALESCE(VALUES(started_at), started_at), " +
      "ended_at = VALUES(ended_at), " +
      "last_activity_at = VALUES(last_activity_at), " +
      "matches_played = VALUES(matches_played), " +
      "opponent_type = VALUES(opponent_type)",
    [
      snapshot.roomCode,
      snapshot.mode,
      snapshot.visibility,
      snapshot.subjectId,
      snapshot.subjectName,
      snapshot.hostUserId > 0 ? snapshot.hostUserId : null,
      snapshot.guestUserId > 0 ? snapshot.guestUserId : null,
      snapshot.hostIdentity,
      snapshot.guestIdentity,
      snapshot.hostName,
      snapshot.guestName,
      snapshot.status,
      snapshot.winner,
      snapshot.finishReason,
      snapshot.timeLimitSec,
      snapshot.createdAt,
      snapshot.joinedAt,
      snapshot.startedAt,
      snapshot.endedAt,
      snapshot.lastActivityAt,
      snapshot.matchesPlayed,
      snapshot.opponentType,
    ],
  );
}

const writeChains = new Map();

function queueWrite(code, job) {
  var run = (writeChains.get(code) || Promise.resolve()).then(job);
  var tail = run
    .catch(function () {})
    .then(function () {
      if (writeChains.get(code) === tail) writeChains.delete(code);
    });
  writeChains.set(code, tail);
  return run;
}

async function withDbConnection(limitMs, ready, work) {
  var connection = null;
  var late = false;
  var isLate = function () {
    return late;
  };
  var attempt = (async function () {
    if (ready) await ready();
    if (late) return undefined;
    var opened = await dbPool.getConnection();
    if (late) {
      opened.release();
      return undefined;
    }
    connection = opened;
    return work(connection, isLate);
  })();

  try {
    return await withinLimit(attempt, limitMs);
  } catch (err) {
    if (err.timedOut) {
      late = true;
      if (connection) connection.destroy();
      connection = null;
    }
    throw err;
  } finally {
    if (connection) connection.release();
  }
}

async function codeStands(connection, code) {
  var result = await connection.execute("SELECT 1 FROM online_game_rooms WHERE room_code = ? LIMIT 1", [code]);
  var rows = result && result[0];
  return !!(rows && rows.length);
}

async function checkRoomCode(room, connection, isLate) {
  if (!room.codeUnchecked) return;
  var found = await codeStands(connection, room.code);
  if (isLate()) return;
  room.codeForeign = found;
  room.codeUnchecked = false;
}

async function persistRoomSnapshot(room, overrides) {
  var snapshot = room ? buildRoomSnapshot(room, overrides) : null;
  if (!snapshot) return;

  return queueWrite(room.code, function () {
    return withDbConnection(DB_ATTEMPT_MS, assertOnlineStatsTablesReady, async function (connection, isLate) {
      await checkRoomCode(room, connection, isLate);
      if (isLate() || room.codeForeign) return;
      await upsertRoomSnapshot(connection, snapshot);
    });
  });
}

function buildGameResultPayload(room) {
  var snapshot = buildFinishedMatchSnapshot(room);
  if (!snapshot) return null;

  var roomSnapshot = buildRoomSnapshot(room, {
    status: "finished",
    lastActivityAt: room.endedAt || Date.now(),
    matchesPlayed: snapshot.matchesPlayed,
  });

  return {
    result: {
      room_code: snapshot.roomCode,
      subject_id: snapshot.subjectId,
      subject_name: snapshot.subjectName,
      host_user_id: snapshot.hostUserId > 0 ? snapshot.hostUserId : null,
      guest_user_id: snapshot.guestUserId > 0 ? snapshot.guestUserId : null,
      host_identity: snapshot.hostIdentity,
      guest_identity: snapshot.guestIdentity,
      host_name: snapshot.hostName,
      guest_name: snapshot.guestName,
      host_score: snapshot.hostScore,
      guest_score: snapshot.guestScore,
      winner: snapshot.winner,
      finish_reason: snapshot.finishReason,
      rope_position: snapshot.ropePosition,
      rope_limit: snapshot.ropeLimit,
      time_limit_sec: snapshot.timeLimitSec,
      remaining_sec: snapshot.remainingSec,
      started_at: snapshot.startedAt,
      ended_at: snapshot.endedAt,
      duration_ms: snapshot.durationMs,
    },
    room: roomSnapshot
      ? {
          room_code: roomSnapshot.roomCode,
          mode: roomSnapshot.mode,
          visibility: roomSnapshot.visibility,
          subject_id: roomSnapshot.subjectId,
          subject_name: roomSnapshot.subjectName,
          host_user_id: roomSnapshot.hostUserId > 0 ? roomSnapshot.hostUserId : null,
          guest_user_id: roomSnapshot.guestUserId > 0 ? roomSnapshot.guestUserId : null,
          host_identity: roomSnapshot.hostIdentity,
          guest_identity: roomSnapshot.guestIdentity,
          host_name: roomSnapshot.hostName,
          guest_name: roomSnapshot.guestName,
          status: roomSnapshot.status,
          winner: roomSnapshot.winner,
          finish_reason: roomSnapshot.finishReason,
          time_limit_sec: roomSnapshot.timeLimitSec,
          created_at: roomSnapshot.createdAt,
          joined_at: roomSnapshot.joinedAt,
          started_at: roomSnapshot.startedAt,
          ended_at: roomSnapshot.endedAt,
          last_activity_at: roomSnapshot.lastActivityAt,
          matches_played: roomSnapshot.matchesPlayed,
          opponent_type: roomSnapshot.opponentType,
        }
      : null,
    matchesPlayed: snapshot.matchesPlayed,
  };
}

const UNSAVED_RESULTS_PATH = path.resolve(__dirname, "..", "storage", "logs", "online-game-unsaved.jsonl");
const SAVE_RETRY_MS = [5000, 30000];
const unsavedMatches = new Set();

function newMatch() {
  return {
    id: crypto.randomBytes(9).toString("base64url"),
    room: null,
    payload: null,
    saved: false,
    saving: false,
    tries: 0,
    deadLettered: false,
    retryTimer: null,
    settle: null,
    done: null,
  };
}

function hasUnsavedMatch(code) {
  return Array.from(unsavedMatches).some(function (match) {
    return match.room.code === code;
  });
}

function saveMatch(room) {
  var match = room.match;
  match.room = room;
  match.payload = buildGameResultPayload(room);
  if (!match.payload) return;

  match.saving = true;
  unsavedMatches.add(match);
  match.done = queueWrite(room.code, function () {
    return new Promise(function (resolve) {
      match.settle = resolve;
      attemptSave(match);
    });
  });
}

function settleMatch(match) {
  unsavedMatches.delete(match);
  if (match.retryTimer) clearTimeout(match.retryTimer);
  match.retryTimer = null;
  match.saving = false;
  if (match.settle) match.settle();
}

async function attemptSave(match) {
  if (!unsavedMatches.has(match)) {
    settleMatch(match);
    return;
  }

  match.retryTimer = null;
  match.saving = true;
  match.tries += 1;

  try {
    await withDbConnection(DB_ATTEMPT_MS, assertOnlineStatsTablesReady, async function (connection, isLate) {
      await checkRoomCode(match.room, connection, isLate);
      if (isLate() || match.room.codeForeign) return;
      await storeGameResult(connection, match.payload);
    });
    if (match.room.codeForeign) {
      giveUpSaving(match, "code_taken");
      return;
    }
    match.saved = true;
    settleMatch(match);
  } catch (err) {
    logServerError("persist-finished", err);
    if (!unsavedMatches.has(match)) return;
    var delayMs = SAVE_RETRY_MS[match.tries - 1];
    if (delayMs === undefined) {
      console.error(
        "[online-game:persist] room=" + match.room.code + " result ABANDONED unsaved after " + match.tries + " tries",
      );
      giveUpSaving(match, "abandoned");
      return;
    }
    match.saving = false;
    match.retryTimer = setTimeout(function () {
      attemptSave(match);
    }, delayMs);
  }
}

function giveUpSaving(match, reason) {
  deadLetterMatch(match, reason);
  settleMatch(match);
}

function deadLetterMatch(match, reason) {
  if (match.saved || match.deadLettered) return;
  var room = match.room;
  var payload =
    room.codeForeign || room.codeUnchecked ? Object.assign({}, match.payload, { room: null }) : match.payload;
  try {
    appendDeadLetter(UNSAVED_RESULTS_PATH, reason, payload);
    match.deadLettered = true;
    console.error(
      "[online-game:unsaved] room=" +
        room.code +
        " result written to " +
        UNSAVED_RESULTS_PATH +
        " (" +
        reason +
        "); replay with node realtime/scripts/replay-unsaved-results.cjs",
    );
  } catch (err) {
    console.error(
      "[online-game:unsaved] room=" +
        room.code +
        " result LOST (" +
        reason +
        "): " +
        String(err && err.message ? err.message : err),
    );
  }
}

function giveUpAllSaving(reason) {
  Array.from(unsavedMatches).forEach(function (match) {
    giveUpSaving(match, reason);
  });
}

function normalizeForwardedHeader(value) {
  var raw = String(value == null ? "" : value).trim();
  if (!raw) return "";
  return raw.split(",")[0].trim();
}

function normalizeOriginValue(value) {
  return String(value == null ? "" : value)
    .trim()
    .toLowerCase()
    .replace(/\/+$/, "");
}

function inferRequestOrigins(req) {
  if (!req || !req.headers) return [];
  var hostHeader = toTrimmed(
    normalizeForwardedHeader(req.headers["x-forwarded-host"]) ||
      req.headers.host,
    "",
  );
  if (!hostHeader) return [];

  var proto = normalizeForwardedHeader(
    req.headers["x-forwarded-proto"],
  ).toLowerCase();
  if (proto !== "http" && proto !== "https") {
    proto = req.connection && req.connection.encrypted ? "https" : "http";
  }

  var variants = [hostHeader];
  if (hostHeader.endsWith(":80")) {
    variants.push(hostHeader.slice(0, -3));
  } else if (hostHeader.endsWith(":443")) {
    variants.push(hostHeader.slice(0, -4));
  }

  var out = new Set();
  variants.forEach(function (host) {
    out.add(normalizeOriginValue(proto + "://" + host));
    out.add(
      normalizeOriginValue(
        (proto === "https" ? "http" : "https") + "://" + host,
      ),
    );
  });
  return Array.from(out);
}

const normalizedCorsOriginSet = new Set(
  cfg.corsOrigins
    .map(function (item) {
      return normalizeOriginValue(item);
    })
    .filter(Boolean),
);

function isOriginAllowed(origin, req) {
  var rawOrigin = normalizeOriginValue(origin);
  if (cfg.corsOrigins.length > 0) {
    if (!rawOrigin) {
      var inferredFromReq = inferRequestOrigins(req);
      if (!inferredFromReq.length) return false;
      return inferredFromReq.some(function (item) {
        return normalizedCorsOriginSet.has(item);
      });
    }
    return normalizedCorsOriginSet.has(rawOrigin);
  }

  if (!rawOrigin) return true;
  var inferred = inferRequestOrigins(req);
  if (!inferred.length) return true;
  return inferred.indexOf(rawOrigin) !== -1;
}

function setCrawlerNoIndexHeaders(res) {
  if (!res || typeof res.setHeader !== "function") return;
  res.setHeader("X-Robots-Tag", "noindex, nofollow, noarchive");
}

const corsOptions = {
  credentials: true,
  methods: ["GET", "POST"],
  origin: false,
};

if (cfg.corsOrigins.length > 0) {
  corsOptions.origin = function (origin, callback) {
    if (!origin) {
      callback(null, true);
      return;
    }
    callback(null, normalizedCorsOriginSet.has(normalizeOriginValue(origin)));
  };
}

function roomsThatHoldARelease() {
  var held = new Map(
    Array.from(rooms).filter(function (entry) {
      var room = entry[1];
      return !(isPreStartRoomStatus(room.status) && !room.players.host.connected);
    }),
  );
  unsavedMatches.forEach(function (match) {
    if (!held.has(match.room.code)) held.set(match.room.code, { code: match.room.code, status: "finished" });
  });
  return held;
}

const httpServer = http.createServer(function (req, res) {
  setCrawlerNoIndexHeaders(res);
  if (req.url === "/healthz") {
    res.statusCode = 200;
    res.setHeader("Content-Type", "application/json; charset=utf-8");
    res.end(
      JSON.stringify({
        ok: true,
        service: "game-online",
        rooms: liveRoomCount(roomsThatHoldARelease(), function (room) {
          return !hasUnsavedMatch(room.code);
        }),
      }),
    );
    return;
  }
  if (live.handle(req, res)) return;
  res.statusCode = 404;
  res.setHeader("Content-Type", "text/plain; charset=utf-8");
  res.end("Not found");
});

const io = new Server(httpServer, {
  path: cfg.socketPath,
  serveClient: false,
  cors: corsOptions,
  allowRequest: function (req, callback) {
    var origin = req && req.headers ? req.headers.origin : "";
    callback(null, isOriginAllowed(origin, req));
  },
  transports: ["polling", "websocket"],
  allowEIO3: false,
  pingInterval: cfg.pingIntervalMs,
  pingTimeout: cfg.pingTimeoutMs,
  maxHttpBufferSize: 64 * 1024,
});

io.engine.on("headers", function (headers) {
  headers["X-Robots-Tag"] = "noindex, nofollow, noarchive";
});

var redisPub = null;
var redisSub = null;

// Connects Redis and installs the socket.io Redis adapter. IMPORTANT: the
// adapter only fans socket.io emits out across processes — it does NOT share
// the in-process room state (`rooms` below). This server must therefore run as
// a SINGLE instance; running several behind a load balancer without pin/room
// affinity routing causes "room not found" on cross-instance joins.
async function enableRedisAdapter() {
  var redisOptions = {
    host: cfg.redisHost,
    port: cfg.redisPort,
    db: cfg.redisDb,
    connectTimeout: Math.round(cfg.redisTimeout * 1000),
    lazyConnect: true,
    maxRetriesPerRequest: 1,
  };

  if (cfg.redisPassword) {
    redisOptions.password = cfg.redisPassword;
  }

  redisPub = new Redis(redisOptions);
  redisSub = redisPub.duplicate();

  redisPub.on("error", function () {});
  redisSub.on("error", function () {});

  await redisPub.connect();
  await redisSub.connect();
  io.adapter(createAdapter(redisPub, redisSub));
}

const rooms = new Map();
// A cache over `rooms`, in the same process memory, holding only the public
// rooms still waiting for an opponent. Never an authority: every read
// reconciles against `rooms` (lib/lobby-directory.cjs).
const lobbyDirectory = lobby.createDirectory({ maxEntries: cfg.publicLobbyMax });
const LOBBY_CHANNEL = "lobby";
const socketPresence = new Map();
const identityPresence = new Map();
const pendingCreates = new Map();
const inviteLinks = new Map();
const roomInviteTokens = new Map();
const watchLinks = new Map();
const roomWatchTokens = new Map();
const socketEventRateState = new Map();
const ipEventRateState = new Map();
const notificationSubscriptions = new Map();
const notificationUserSockets = new Map();
const supportSubscriptions = new Map();

const live = openLiveGame({
  enabled: toBool(process.env.LIVE_BROADCAST_ENABLED, false),
  secret: process.env.LIVE_BROADCAST_SECRET,
  io: io,
  rooms: rooms,
  makeState: makeState,
  loadFit: function () {
    return require("./lib/live-fit.cjs").fitsBroadcast;
  },
  now: function () {
    return Date.now();
  },
  log: function (line) {
    console.log("[online-game:live] " + line);
  },
});

const supportStatusMap = {
  new: { label: "Yangi", className: "status-new" },
  in_review: { label: "Ko'rib chiqilmoqda", className: "status-review" },
  waiting_user: { label: "Javob kutilmoqda", className: "status-waiting" },
  answered: { label: "Javob berildi", className: "status-answered" },
  rejected: { label: "Rad etildi", className: "status-rejected" },
  closed: { label: "Yopildi", className: "status-closed" },
};

function emitRoomEvent(roomCode, eventName, payload) {
  io.to(roomCode).emit(eventName, payload);
}

function emitSocketEvent(socketId, eventName, payload) {
  if (!socketId) return;
  io.to(socketId).emit(eventName, payload);
}

function emitToSpectators(room, eventName, payload) {
  if (room.spectators instanceof Set) {
    room.spectators.forEach(function (socketId) {
      emitSocketEvent(socketId, eventName, payload);
    });
  }
  live.event(room, eventName, payload);
}

const PAUSE_BUDGET_GRACES = 3;

function isRoomPublic(room) {
  return !!room && String(room.visibility || "") === lobby.VISIBILITY_PUBLIC;
}

function isVoiceAllowed(room) {
  return (
    !isRoomPublic(room) &&
    toInt(room.players.host.userId, 0, 0) > 0 &&
    toInt(room.players.guest.userId, 0, 0) > 0
  );
}

function roomWaitTimeoutSecondsFor(room) {
  return isRoomPublic(room)
    ? cfg.publicWaitTimeoutSeconds
    : cfg.roomWaitTimeoutSeconds;
}

function resolveLobbyRoom(code) {
  return rooms.get(code) || null;
}

// Publishes a public room that is still joinable. Returns the directory's
// refusal reason when the cap is reached, so room:create can fall back to a
// private room instead of evicting a room someone is sitting in.
function publishLobbyEntry(room) {
  if (!cfg.publicRoomsEnabled) return { ok: false, reason: "disabled" };
  if (!lobby.isRoomListable(room, Date.now())) return { ok: false, reason: "not-listable" };

  var entry = lobby.buildEntry(room);
  if (!entry) return { ok: false, reason: "invalid" };

  var stored = lobby.upsert(lobbyDirectory, entry);
  if (!stored.ok) return stored;

  io.to(LOBBY_CHANNEL).emit("lobby:room:upsert", entry);
  return stored;
}

// Every row of the delist table lands here: the entry goes before the ack or
// the state broadcast that would otherwise let a second client see a room it
// can no longer join.
function delistRoom(room) {
  if (!cfg.publicRoomsEnabled) return false;

  var code = "";
  if (typeof room === "string") {
    code = sanitizeRoomCode(room);
  } else if (room && room.code) {
    code = sanitizeRoomCode(room.code);
  }
  if (!code) return false;

  if (!lobby.remove(lobbyDirectory, code)) return false;

  io.to(LOBBY_CHANNEL).emit("lobby:room:remove", { code: code });
  return true;
}

// The seat a room can get back: a guest who left or dropped makes a public room
// joinable again, so the entry returns instead of the room going dark.
function syncLobbyEntry(room) {
  if (!cfg.publicRoomsEnabled) return;
  if (!room) return;

  if (lobby.isRoomListable(room, Date.now())) {
    publishLobbyEntry(room);
    return;
  }

  delistRoom(room);
}

function normalizeLobbyFilters(payload) {
  var source = payload && typeof payload === "object" ? payload : {};
  var filters =
    source.filters && typeof source.filters === "object" ? source.filters : {};
  var mode = textOf(filters.mode)
    .toLowerCase()
    .trim();
  var timeLimit = filters.timeLimitSec;

  return {
    mode: ROOM_MODES.indexOf(mode) >= 0 ? mode : "",
    timeLimitSec:
      timeLimit == null || timeLimit === ""
        ? null
        : toInt(timeLimit, -1, -1, 600),
    language: normalizeContentLanguage(filters.language),
    cursor: textOf(source.cursor)
      .trim()
      .slice(0, 64),
  };
}

// The directory is sign-in only (O-91): `session.authenticated` is `uid > 0` on
// an HMAC-verified payload, so a guest is refused before socket.join() and never
// receives a lobby:room:* broadcast. The flag answers first, so a PHP-on /
// Node-off split acks a refusal instead of leaving the page on "loading".
function lobbyAccessError(socket) {
  var socketSession = socket && socket.data ? socket.data.session : null;
  var reason = lobby.lobbyAccessRefusal({
    enabled: cfg.publicRoomsEnabled === true,
    authenticated: !!(socketSession && socketSession.authenticated),
    inRoom: !!socketPresence.get(socket.id),
  });

  if (reason === lobby.ACCESS_DISABLED) {
    return "public_disabled";
  }
  if (reason === lobby.ACCESS_UNAUTHENTICATED) {
    return "sign_in_required";
  }
  if (reason === lobby.ACCESS_IN_ROOM) {
    return "already_in_room";
  }
  return "";
}

function readLobbyPage(filters) {
  var safe = filters && typeof filters === "object" ? filters : {};
  var page = lobby.list(lobbyDirectory, {
    resolveRoom: resolveLobbyRoom,
    now: Date.now(),
    mode: safe.mode,
    timeLimitSec: safe.timeLimitSec,
    language: safe.language,
    limit: cfg.publicLobbyPage,
    cursor: safe.cursor,
  });

  page.dropped.forEach(function (code) {
    io.to(LOBBY_CHANNEL).emit("lobby:room:remove", { code: code });
  });

  return page;
}

function normalizeSupportPublicId(value) {
  var text = textOf(value)
    .trim()
    .toLowerCase();
  if (!/^[a-f0-9-]{36}$/i.test(text)) return "";
  return text;
}

function normalizeSupportDateTime(value) {
  var text = textOf(value).trim();
  if (/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(text)) {
    return text;
  }
  return "1970-01-01 00:00:00";
}

function supportStatusPayload(newStatus) {
  var statusKey = String(newStatus == null ? "" : newStatus).trim();
  var meta = supportStatusMap[statusKey] || supportStatusMap.closed;
  return {
    new_status: statusKey,
    label: meta.label,
    class: meta.className,
  };
}

function addNotificationSocket(uid, socketId) {
  if (!uid || !socketId) return;
  var bucket = notificationUserSockets.get(uid);
  if (!bucket) {
    bucket = new Set();
    notificationUserSockets.set(uid, bucket);
  }
  bucket.add(socketId);
}

function removeNotificationSubscription(socketId) {
  var sub = notificationSubscriptions.get(socketId);
  if (!sub) return;
  notificationSubscriptions.delete(socketId);

  var bucket = notificationUserSockets.get(sub.uid);
  if (!bucket) return;
  bucket.delete(socketId);
  if (bucket.size <= 0) {
    notificationUserSockets.delete(sub.uid);
  }
}

function removeSupportSubscription(socketId) {
  if (!socketId) return;
  supportSubscriptions.delete(socketId);
}

function supportPresenceFilePath(userId, ticketId) {
  var key = String(userId) + "|" + String(ticketId);
  var hash = crypto.createHash("sha256").update(key).digest("hex");
  return path.join(os.tmpdir(), "sp_" + hash + ".json");
}

async function supportPresenceTouch(userId, ticketId) {
  var safeUserId = toInt(userId, 0, 0);
  var safeTicketId = toInt(ticketId, 0, 0);
  if (safeUserId <= 0 || safeTicketId <= 0) return;

  var payload = JSON.stringify({ ts: nowSec() });
  if (!payload) return;

  try {
    await fs.promises.writeFile(
      supportPresenceFilePath(safeUserId, safeTicketId),
      payload,
      "utf8",
    );
  } catch (_) {
    // ignore presence write errors
  }
}

async function fetchNotificationStateForUser(userId) {
  var uid = toInt(userId, 0, 0);
  if (uid <= 0) return { maxId: 0, unread: 0 };

  var rows =
    (
      await dbPool.execute(
        "SELECT COALESCE(MAX(id), 0) AS max_id, SUM(is_read = 0) AS unread " +
          "FROM notification_recipients WHERE user_id = ?",
        [uid],
      )
    )[0] || [];

  var row = rows[0] || {};
  return {
    maxId: toInt(row.max_id, 0, 0),
    unread: toInt(row.unread, 0, 0),
  };
}

async function verifySupportTicketAccess(publicId, session) {
  var safePublicId = normalizeSupportPublicId(publicId);
  if (!safePublicId) {
    return { ok: false, code: "invalid_ticket" };
  }

  var uid = toInt(session && session.uid, 0, 0);
  if (uid <= 0) {
    return { ok: false, code: "unauthorized" };
  }

  var rows =
    (
      await dbPool.execute(
        "SELECT id, user_id FROM support_tickets WHERE public_id = ? LIMIT 1",
        [safePublicId],
      )
    )[0] || [];

  if (!rows.length) {
    return { ok: false, code: "invalid_ticket" };
  }

  var row = rows[0] || {};
  var ticketUserId = toInt(row.user_id, 0, 0);
  var decision = authorizeSupportTicket(ticketUserId, session);
  if (!decision.ok) {
    return { ok: false, code: decision.code || "forbidden" };
  }

  return {
    ok: true,
    ticketId: toInt(row.id, 0, 0),
    publicId: safePublicId,
    uid: uid,
    isAdmin: decision.isAdmin,
    role: String(session && session.role ? session.role : ""),
  };
}

const socketEventRateLimits = {
  "session:refresh": { max: 12, windowMs: 60000 },
  "notifications:subscribe": { max: 12, windowMs: 10000 },
  "notifications:ack": { max: 100, windowMs: 10000 },
  "notifications:unsubscribe": { max: 30, windowMs: 10000 },
  "support:subscribe": { max: 12, windowMs: 10000 },
  "support:unsubscribe": { max: 30, windowMs: 10000 },
  "host:subjects:list": { max: 20, windowMs: 10000 },
  "room:resolve": { max: 30, windowMs: 10000 },
  "room:return": { max: 10, windowMs: 10000 },
  "lobby:subscribe": { max: 10, windowMs: 10000 },
  "lobby:unsubscribe": { max: 20, windowMs: 10000 },
  "lobby:page": { max: 20, windowMs: 10000 },
  "room:invite:create": { max: 20, windowMs: 10000 },
  "invite:resolve": { max: 30, windowMs: 10000 },
  "room:watch:create": { max: 20, windowMs: 10000 },
  "watch:resolve": { max: 40, windowMs: 10000 },
  "room:watch:join": { max: 25, windowMs: 10000 },
  "room:joinByInvite": { max: 15, windowMs: 10000 },
  "room:sync": { max: 25, windowMs: 10000 },
  "room:create": { max: 5, windowMs: 10000 },
  "room:join": { max: 10, windowMs: 10000 },
  "room:ready": { max: 20, windowMs: 10000 },
  "room:start": { max: 6, windowMs: 10000 },
  "room:rematch:offer": { max: 6, windowMs: 10000 },
  "room:rematch:accept": { max: 6, windowMs: 10000 },
  "room:rematch:decline": { max: 6, windowMs: 10000 },
  "voice:toggle": { max: 20, windowMs: 10000 },
  "voice:signal": { max: 90, windowMs: 10000 },
  "game:answer": { max: 40, windowMs: 10000 },
  "room:leave": { max: 10, windowMs: 10000 },
  "room:close": { max: 10, windowMs: 10000 },
  "room:report": { max: 3, windowMs: 60000 },
  "room:kick": { max: 10, windowMs: 10000 },
  client_outdated: { max: 20, windowMs: 60000 },
};

// Generous per-IP ceilings for enumeration-sensitive lookups. Unlike the
// per-socket table above, these survive across many sockets from the same
// origin, so an attacker cannot reset the counter by reconnecting with a fresh
// socket per probe. Only these lookup events are IP-capped and the limits are
// high enough that legitimate play from a shared NAT is never affected. Fails
// open when the client IP cannot be determined.
var ipEventRateLimits = {
  "room:code": { max: 200, windowMs: 60000 },
  "lobby:subscribe": { max: 120, windowMs: 60000 },
  "lobby:page": { max: 200, windowMs: 60000 },
  "invite:resolve": { max: 200, windowMs: 60000 },
  "watch:resolve": { max: 200, windowMs: 60000 },
  "room:joinByInvite": { max: 120, windowMs: 60000 },
  "room:watch:join": { max: 150, windowMs: 60000 },
  "room:report": { max: 20, windowMs: 60000 },
};

const ipEventBuckets = { "room:resolve": "room:code", "room:join": "room:code", "room:return": "room:code" };

function addressKey(ip) {
  var text = String(ip || "").split("%")[0];
  if (!net.isIPv6(text)) return text;

  var mapped = text.match(/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i);
  if (mapped) return mapped[1];

  var halves = text.toLowerCase().split("::");
  var head = halves[0] ? halves[0].split(":") : [];
  var tail = halves[1] ? halves[1].split(":") : [];
  var dotted = text.indexOf(".") !== -1 ? 1 : 0;
  var gap = halves.length > 1 ? Array(Math.max(0, 8 - head.length - tail.length - dotted)).fill("0") : [];
  var network = head.concat(gap, tail).slice(0, 4).map(function (group) {
    return parseInt(group, 16).toString(16);
  });
  if (network.every(function (group) { return group === "0"; })) return text;

  return network.join(":") + "::/64";
}

function clientIpOf(socket) {
  try {
    return addressKey(
      clientIpFromHandshake(
        (socket && socket.handshake) || {},
        cfg.trustedProxyHops,
      ),
    );
  } catch (err) {
    return "";
  }
}

function isOverWindow(key, limit) {
  var now = Date.now();
  var state = ipEventRateState.get(key);

  if (!state || !Number.isFinite(state.resetAt) || state.resetAt <= now) {
    ipEventRateState.set(key, { count: 1, resetAt: now + limit.windowMs });
    return false;
  }

  state.count += 1;
  return state.count > limit.max;
}

function isIpEventRateLimited(ip, eventName) {
  var bucket = ipEventBuckets[eventName] || eventName;
  var cfgRate = ipEventRateLimits[bucket];
  if (!cfgRate || !ip || !eventName) return false;

  return isOverWindow(ip + "|" + bucket, cfgRate);
}

const CREATIONS_PER_ACCOUNT = { max: 20, windowMs: 600000 };
const CREATIONS_PER_ADDRESS = { max: 300, windowMs: 600000 };

function isRoomCreationLimited(socket, userId, identityId) {
  var account = toInt(userId, 0, 0) > 0 ? "user:" + toInt(userId, 0, 0) : "id:" + identityId;
  if (isOverWindow("create|" + account, CREATIONS_PER_ACCOUNT)) return true;

  var ip = clientIpOf(socket);
  return !!ip && isOverWindow("create|" + ip, CREATIONS_PER_ADDRESS);
}

function cleanupIpEventRateState() {
  var now = Date.now();
  ipEventRateState.forEach(function (state, key) {
    if (!state || !Number.isFinite(state.resetAt) || state.resetAt <= now) {
      ipEventRateState.delete(key);
    }
  });
}

function isSocketEventRateLimited(socketId, eventName) {
  var cfgRate = socketEventRateLimits[eventName];
  if (!cfgRate || !socketId || !eventName) return false;

  var now = Date.now();
  var key = socketId + ":" + eventName;
  var state = socketEventRateState.get(key);

  if (!state || !Number.isFinite(state.resetAt) || state.resetAt <= now) {
    socketEventRateState.set(key, {
      count: 1,
      resetAt: now + cfgRate.windowMs,
    });
    return false;
  }

  state.count += 1;
  if (state.count > cfgRate.max) {
    return true;
  }
  return false;
}

function clearSocketEventRate(socketId) {
  if (!socketId) return;
  socketEventRateState.forEach(function (_value, key) {
    if (key.indexOf(socketId + ":") === 0) {
      socketEventRateState.delete(key);
    }
  });
}

function rejectRateLimit(ack) {
  if (typeof ack === "function") ack(refusal("rate_limited"));
}

function hitRateLimit(socket, eventName, ack) {
  if (!socket || !socket.id) return false;
  if (isSocketEventRateLimited(socket.id, eventName)) {
    rejectRateLimit(ack);
    return true;
  }
  if (isIpEventRateLimited(clientIpOf(socket), eventName)) {
    rejectRateLimit(ack);
    return true;
  }
  return false;
}

function seatRateKey(code, side) {
  return "seat:" + code + ":" + side;
}

function hitAnswerLimit(socket, reply) {
  var presence = socketPresence.get(socket.id);
  if (!presence || presence.side === "spectator") return hitRateLimit(socket, "game:answer", reply);
  if (!isSocketEventRateLimited(seatRateKey(presence.roomCode, presence.side), "game:answer")) return false;

  rejectRateLimit(reply);
  return true;
}

function sanitizeInviteToken(input) {
  return textOf(input)
    .replace(/[^A-Za-z0-9_-]/g, "")
    .slice(0, 80);
}

function registerRoomInviteToken(roomCode, token) {
  if (!roomCode || !token) return;
  var bucket = roomInviteTokens.get(roomCode);
  if (!bucket) {
    bucket = new Set();
    roomInviteTokens.set(roomCode, bucket);
  }
  bucket.add(token);
}

function removeRoomInviteToken(roomCode, token) {
  if (!roomCode || !token) return;
  var bucket = roomInviteTokens.get(roomCode);
  if (!bucket) return;
  bucket.delete(token);
  if (bucket.size <= 0) {
    roomInviteTokens.delete(roomCode);
  }
}

function removeInviteToken(token) {
  var safeToken = sanitizeInviteToken(token);
  if (!safeToken) return;
  var record = inviteLinks.get(safeToken);
  if (record && record.roomCode) {
    removeRoomInviteToken(record.roomCode, safeToken);
  }
  inviteLinks.delete(safeToken);
}

function clearRoomInviteTokens(roomCode) {
  var bucket = roomInviteTokens.get(roomCode);
  if (!bucket) return;
  Array.from(bucket).forEach(function (token) {
    inviteLinks.delete(token);
  });
  roomInviteTokens.delete(roomCode);
}

function sanitizeWatchToken(input) {
  return textOf(input)
    .replace(/[^A-Za-z0-9_-]/g, "")
    .slice(0, 96);
}

function registerRoomWatchToken(roomCode, token) {
  if (!roomCode || !token) return;
  var bucket = roomWatchTokens.get(roomCode);
  if (!bucket) {
    bucket = new Set();
    roomWatchTokens.set(roomCode, bucket);
  }
  bucket.add(token);
}

function removeRoomWatchToken(roomCode, token) {
  if (!roomCode || !token) return;
  var bucket = roomWatchTokens.get(roomCode);
  if (!bucket) return;
  bucket.delete(token);
  if (bucket.size <= 0) {
    roomWatchTokens.delete(roomCode);
  }
}

function removeWatchToken(token) {
  var safeToken = sanitizeWatchToken(token);
  if (!safeToken) return;
  var record = watchLinks.get(safeToken);
  if (record && record.roomCode) {
    removeRoomWatchToken(record.roomCode, safeToken);
  }
  watchLinks.delete(safeToken);
}

function clearRoomWatchTokens(roomCode) {
  var bucket = roomWatchTokens.get(roomCode);
  if (!bucket) return;
  Array.from(bucket).forEach(function (token) {
    watchLinks.delete(token);
  });
  roomWatchTokens.delete(roomCode);
}

function getRoomInviteRecord(roomCode) {
  var bucket = roomInviteTokens.get(roomCode);
  if (!bucket || bucket.size <= 0) return null;
  var found = null;
  Array.from(bucket).some(function (token) {
    var record = getActiveInviteRecord(token);
    if (record) {
      found = record;
      return true;
    }
    return false;
  });
  return found;
}

function getRoomWatchRecord(roomCode) {
  var bucket = roomWatchTokens.get(roomCode);
  if (!bucket || bucket.size <= 0) return null;
  var found = null;
  Array.from(bucket).some(function (token) {
    var record = getActiveWatchRecord(token);
    if (record) {
      found = record;
      return true;
    }
    return false;
  });
  return found;
}

function cleanupInviteTokens() {
  var now = Date.now();
  inviteLinks.forEach(function (record, token) {
    if (!record || !record.roomCode) {
      inviteLinks.delete(token);
      return;
    }
    var room = rooms.get(record.roomCode);
    if (!room) {
      removeInviteToken(token);
      return;
    }
    if (room.status === "finished") {
      removeInviteToken(token);
      return;
    }
    if (
      record.used ||
      !Number.isFinite(record.expiresAt) ||
      record.expiresAt <= now
    ) {
      removeInviteToken(token);
    }
  });
}

function cleanupWatchTokens() {
  var now = Date.now();
  watchLinks.forEach(function (record, token) {
    if (!record || !record.roomCode) {
      watchLinks.delete(token);
      return;
    }
    var room = rooms.get(record.roomCode);
    if (!room) {
      removeWatchToken(token);
      return;
    }
    if (!Number.isFinite(record.expiresAt) || record.expiresAt <= now) {
      removeWatchToken(token);
    }
  });
}

function createInviteTokenForRoom(roomCode) {
  cleanupInviteTokens();
  var existing = getRoomInviteRecord(roomCode);
  if (existing) {
    return existing;
  }

  var token = "";
  var attempt = 0;
  while (!token && attempt < 20) {
    attempt += 1;
    var candidate = crypto
      .randomBytes(18)
      .toString("base64url")
      .replace(/[^A-Za-z0-9_-]/g, "");
    if (!candidate) continue;
    candidate = candidate.slice(0, 36);
    if (!inviteLinks.has(candidate)) {
      token = candidate;
    }
  }

  if (!token) {
    token = crypto.randomBytes(12).toString("hex");
  }

  var now = Date.now();
  var room = rooms.get(roomCode);
  var expiresAt = Number(room && room.waitDeadlineAt ? room.waitDeadlineAt : 0);
  if (!Number.isFinite(expiresAt) || expiresAt <= now) {
    expiresAt =
      now + Math.max(cfg.inviteTtlSec, cfg.roomWaitTimeoutSeconds, 300) * 1000;
  }
  var record = {
    token: token,
    roomCode: roomCode,
    createdAt: now,
    expiresAt: expiresAt,
    used: false,
    usedAt: 0,
    usedBy: "",
    oneTime: true,
  };

  inviteLinks.set(token, record);
  registerRoomInviteToken(roomCode, token);
  return record;
}

function createWatchTokenForRoom(roomCode) {
  cleanupWatchTokens();
  var existing = getRoomWatchRecord(roomCode);
  if (existing) {
    return existing;
  }

  var token = "";
  var attempt = 0;
  while (!token && attempt < 20) {
    attempt += 1;
    var candidate = crypto
      .randomBytes(24)
      .toString("base64url")
      .replace(/[^A-Za-z0-9_-]/g, "");
    if (!candidate) continue;
    candidate = candidate.slice(0, 48);
    if (!watchLinks.has(candidate)) {
      token = candidate;
    }
  }

  if (!token) {
    token = crypto.randomBytes(18).toString("hex");
  }

  var now = Date.now();
  var room = rooms.get(roomCode);
  var roomExpiresAt = 0;
  if (room) {
    if (room.status === "finished") {
      roomExpiresAt = Number(room.endedAt) + cfg.resultTtlSeconds * 1000;
    } else {
      roomExpiresAt = now + cfg.watchTtlSec * 1000;
    }
  }
  if (!Number.isFinite(roomExpiresAt) || roomExpiresAt <= now) {
    roomExpiresAt = now + cfg.watchTtlSec * 1000;
  }
  var record = {
    token: token,
    roomCode: roomCode,
    createdAt: now,
    expiresAt: roomExpiresAt,
  };

  watchLinks.set(token, record);
  registerRoomWatchToken(roomCode, token);
  return record;
}

function getActiveInviteRecord(token) {
  var safeToken = sanitizeInviteToken(token);
  if (!safeToken) return null;
  var record = inviteLinks.get(safeToken);
  if (!record) return null;
  var now = Date.now();
  if (
    record.used ||
    !Number.isFinite(record.expiresAt) ||
    record.expiresAt <= now
  ) {
    removeInviteToken(safeToken);
    return null;
  }
  var room = rooms.get(record.roomCode);
  if (!room) {
    removeInviteToken(safeToken);
    return null;
  }
  if (room.status === "finished") {
    removeInviteToken(safeToken);
    return null;
  }
  return record;
}

function getActiveWatchRecord(token) {
  var safeToken = sanitizeWatchToken(token);
  if (!safeToken) return null;
  var record = watchLinks.get(safeToken);
  if (!record) return null;
  var now = Date.now();
  if (!Number.isFinite(record.expiresAt) || record.expiresAt <= now) {
    removeWatchToken(safeToken);
    return null;
  }
  var room = rooms.get(record.roomCode);
  if (!room) {
    removeWatchToken(safeToken);
    return null;
  }
  return record;
}

function markInviteTokenUsed(token, identityId) {
  var safeToken = sanitizeInviteToken(token);
  if (!safeToken) return;
  var record = inviteLinks.get(safeToken);
  if (!record) return;
  record.used = true;
  record.usedAt = Date.now();
  record.usedBy = String(identityId || "").slice(0, 191);
  inviteLinks.set(safeToken, record);
}

function base64UrlDecode(input) {
  var text = String(input || "")
    .replace(/-/g, "+")
    .replace(/_/g, "/");
  while (text.length % 4 !== 0) text += "=";
  return Buffer.from(text, "base64").toString("utf8");
}

function safeHexEqual(a, b) {
  try {
    var bufA = Buffer.from(String(a || ""), "hex");
    var bufB = Buffer.from(String(b || ""), "hex");
    if (bufA.length !== bufB.length) return false;
    return crypto.timingSafeEqual(bufA, bufB);
  } catch (_) {
    return false;
  }
}

function verifySocketToken(token) {
  var payload;
  try {
    payload = parseSignedSocketToken(token, {
      secret: cfg.tokenSecret,
      audience: "online-game",
      purpose: "socket-auth",
      maxTtlSeconds: 300,
    });
  } catch (_) {
    return { ok: false, code: "invalid_token" };
  }
  if (!payload) return { ok: false, code: "invalid_token" };

  var exp = toInt(payload.exp, 0, 0);

  var uid = toInt(payload.uid, 0, 0);
  var uname = String(payload.uname == null ? "" : payload.uname)
    .trim()
    .slice(0, 64);
  var role =
    String(payload.role == null ? "guest" : payload.role)
      .trim()
      .slice(0, 32) || "guest";
  var sid = String(payload.sid == null ? "" : payload.sid)
    .trim()
    .slice(0, 128);
  var gid = String(payload.gid == null ? "" : payload.gid)
    .trim()
    .slice(0, 64);

  return {
    ok: true,
    session: {
      uid: uid,
      username: uname,
      role: role,
      supportAdmin: sessionSupportAdmin(payload),
      sid: sid,
      gid: gid,
      exp: exp,
      authenticated: uid > 0,
    },
  };
}

function buildIdentity(session) {
  if (session.uid > 0) {
    var sidPart = session.sid || "no-session";
    return "u:" + session.uid + ":s:" + sidPart;
  }

  if (session.gid) {
    return "g:" + session.gid;
  }

  return "a:" + crypto.randomBytes(10).toString("hex");
}

function isPreStartRoomStatus(status) {
  var safe = String(status == null ? "" : status);
  return safe === "waiting" || safe === "ready";
}

function getRoomWaitRemainingSec(room, atMs) {
  if (!room || !isPreStartRoomStatus(room.status)) return 0;
  var nowMs = Number.isFinite(atMs) && atMs > 0 ? atMs : Date.now();
  var deadlineAt = Number(room.waitDeadlineAt || 0);
  if (!Number.isFinite(deadlineAt) || deadlineAt <= 0) return 0;
  var diffMs = deadlineAt - nowMs;
  if (diffMs <= 0) return 0;
  return Math.ceil(diffMs / 1000);
}

function isWaitOver(room, atMs) {
  var deadlineAt = Number(room.waitDeadlineAt || 0);
  return isPreStartRoomStatus(room.status) && deadlineAt > 0 && atMs >= deadlineAt;
}

function liveRoomByCode(code) {
  var room = rooms.get(code);
  if (!room) return null;
  if (!isWaitOver(room, Date.now())) return room;

  closeRoomByWaitTimeout(room);
  return null;
}

function renewWait(room) {
  if (room.waitRenewed) return;
  room.waitRenewed = true;
  room.waitDeadlineAt = Date.now() + roomWaitTimeoutSecondsFor(room) * 1000;
  Array.from(roomInviteTokens.get(room.code) || []).forEach(function (token) {
    var record = inviteLinks.get(token);
    if (record && !record.used) record.expiresAt = room.waitDeadlineAt;
  });
}

function closeRoomByWaitTimeout(room) {
  if (!room) return;
  var liveRoom = rooms.get(room.code);
  if (!liveRoom) return;
  if (!isPreStartRoomStatus(liveRoom.status)) return;

  markPreStartClose(liveRoom, CLOSE_WAIT_TIMEOUT);
  delistRoom(liveRoom);
  emitRoomEvent(liveRoom.code, "room:closed", {
    code: CLOSE_WAIT_TIMEOUT,
    redirectToMain: true,
    waitTimeoutSec: roomWaitTimeoutSecondsFor(liveRoom),
  });
  destroyRoom(liveRoom.code);
}

function ensureRoomSpectatorsSet(room) {
  if (!room) return new Set();
  if (!(room.spectators instanceof Set)) {
    room.spectators = new Set();
  }
  return room.spectators;
}

function addRoomSpectator(room, socketId) {
  if (!room || !socketId) return;
  var bucket = ensureRoomSpectatorsSet(room);
  bucket.add(socketId);
}

function removeRoomSpectator(room, socketId) {
  if (!room || !socketId || !(room.spectators instanceof Set)) return;
  room.spectators.delete(socketId);
}

function getRoomSpectatorCount(room) {
  if (!room || !(room.spectators instanceof Set)) return 0;
  return room.spectators.size;
}

function voicePresenceOf(room) {
  return {
    host: !!(room.players.host && room.players.host.voiceEnabled),
    guest: !!(room.players.guest && room.players.guest.voiceEnabled),
  };
}

function emitVoicePresence(room) {
  if (!room || !room.players) return;
  emitRoomEvent(room.code, "voice:presence", voicePresenceOf(room));
}

function setPlayerVoiceEnabled(room, side, enabled) {
  if (!room || !room.players || !room.players[side]) return;
  room.players[side].voiceEnabled = !!enabled;
}

function createEmptySpectatorQuestions() {
  return {
    activeSide: "",
    host: null,
    guest: null,
  };
}

function normalizeSpectatorQuestionEntry(room, raw, fallbackSide) {
  if (!raw || typeof raw !== "object") return null;
  var side = String(raw.side || fallbackSide || "");
  if (side !== "host" && side !== "guest") return null;

  var question = String(raw.question || "")
    .replace(/[\r\n\t]+/g, " ")
    .replace(/\s+/g, " ")
    .trim();
  if (!question) return null;

  var options = Array.isArray(raw.options)
    ? raw.options
        .slice(0, 4)
        .map(function (item) {
          return String(item == null ? "" : item).trim();
        })
        .filter(Boolean)
    : [];
  if (!options.length) return null;

  var selectedIndex = toInt(raw.selectedIndex, -1, -1, 10);
  var correctIndex = toInt(raw.correctIndex, -1, -1, 10);
  var seq = toInt(raw.seq, 0, 0);
  var playerName = sanitizeTeamName(
    raw.playerName ||
      (room.players && room.players[side] ? room.players[side].name : ""),
    "Foydalanuvchi",
  );

  return {
    side: side,
    seq: seq,
    question: question,
    options: options,
    answered: !!raw.answered,
    selectedIndex: selectedIndex,
    correctIndex: correctIndex,
    isCorrect: !!raw.isCorrect,
    playerName: playerName,
    imageUrl: String(raw.imageUrl || "").trim(),
    imageUnavailable: !!raw.imageUnavailable,
  };
}

function ensureSpectatorQuestions(room) {
  if (!room) return createEmptySpectatorQuestions();

  var raw = room.spectatorQuestion;
  if (!raw || typeof raw !== "object") {
    room.spectatorQuestion = createEmptySpectatorQuestions();
    return room.spectatorQuestion;
  }

  // Backward-compatibility: convert old single-entry payload to side buckets.
  if (Object.prototype.hasOwnProperty.call(raw, "question")) {
    var converted = createEmptySpectatorQuestions();
    var normalizedSingle = normalizeSpectatorQuestionEntry(
      room,
      raw,
      raw.side || "",
    );
    if (normalizedSingle) {
      converted[normalizedSingle.side] = normalizedSingle;
      converted.activeSide = normalizedSingle.side;
    }
    room.spectatorQuestion = converted;
    return room.spectatorQuestion;
  }

  if (typeof raw.activeSide !== "string") raw.activeSide = "";
  if (!Object.prototype.hasOwnProperty.call(raw, "host")) raw.host = null;
  if (!Object.prototype.hasOwnProperty.call(raw, "guest")) raw.guest = null;
  room.spectatorQuestion = raw;
  return room.spectatorQuestion;
}

function setSpectatorQuestionEntry(room, side, payload) {
  var safeSide = String(side || "");
  if (!room || (safeSide !== "host" && safeSide !== "guest")) return;
  var bucket = ensureSpectatorQuestions(room);
  var normalized = normalizeSpectatorQuestionEntry(room, payload, safeSide);
  bucket[safeSide] = normalized;

  if (normalized) {
    bucket.activeSide = safeSide;
    return;
  }

  if (bucket.activeSide === safeSide) {
    if (bucket.host) bucket.activeSide = "host";
    else if (bucket.guest) bucket.activeSide = "guest";
    else bucket.activeSide = "";
  }
}

function clearSpectatorQuestionEntry(room, side) {
  var safeSide = String(side || "");
  if (!room || (safeSide !== "host" && safeSide !== "guest")) return;
  setSpectatorQuestionEntry(room, safeSide, null);
}

function buildSpectatorQuestionsState(room) {
  var bucket = ensureSpectatorQuestions(room);
  var host = normalizeSpectatorQuestionEntry(room, bucket.host, "host");
  var guest = normalizeSpectatorQuestionEntry(room, bucket.guest, "guest");

  var activeSide = String(bucket.activeSide || "");
  if (activeSide !== "host" && activeSide !== "guest") {
    activeSide = host ? "host" : guest ? "guest" : "";
  } else if (activeSide === "host" && !host) {
    activeSide = guest ? "guest" : "";
  } else if (activeSide === "guest" && !guest) {
    activeSide = host ? "host" : "";
  }

  return {
    activeSide: activeSide,
    host: host,
    guest: guest,
  };
}

function buildSpectatorQuestionState(room) {
  var state = buildSpectatorQuestionsState(room);
  if (state.activeSide === "host" && state.host) return state.host;
  if (state.activeSide === "guest" && state.guest) return state.guest;
  return null;
}

// Answer keys may leave the server only when the match can no longer be
// influenced by them. "paused" is not safe: a paused room can resume.
function isAnswerRevealAllowed(room) {
  return !!room && room.status === "finished";
}

// Three views of the same entry:
//   players            -> nothing
//   spectators, live   -> maskLiveSpectatorEntry (correctness, but no indices)
//   spectators, ended  -> raw entry (full reveal in the final summary)
function isQuestionHidden(room) {
  return (
    room.status === "paused" ||
    (room.status === "active" &&
      (room.phase === "countdown" || (room.phase === "tiebreak" && !room.tiebreakOpen)))
  );
}

function buildSpectatorQuestionView(room) {
  if (isQuestionHidden(room)) return null;
  var entry = buildSpectatorQuestionState(room);
  if (isAnswerRevealAllowed(room)) return entry;
  return maskLiveSpectatorEntry(entry);
}

function buildSpectatorQuestionsView(room) {
  if (isQuestionHidden(room)) return { activeSide: "", host: null, guest: null };
  var entries = buildSpectatorQuestionsState(room);
  if (isAnswerRevealAllowed(room)) return entries;
  return maskLiveSpectatorQuestions(entries);
}

function remainingOf(room) {
  if (room.status === "finished") return room.remainingSec;
  var now = Date.now();
  if (room.status === "active" && room.phase === "play") {
    return clock.remainingSec(room.endsAt, now);
  }
  if (room.status === "active" && room.phase === "tiebreak") {
    return clock.secondsOf(Math.min(clock.leftAt(room.endsAt, now), TIEBREAK_MS));
  }
  return clock.secondsOf(room.leftMs);
}

function pausedUntilOf(room, atMs) {
  if (room.status !== "paused") return null;
  var deadlines = ["host", "guest"]
    .filter(function (side) {
      var player = room.players[side];
      return !player.connected && !player.absenceSpent && isNeeded(room, side);
    })
    .map(function (side) {
      var player = room.players[side];
      var graceEnds = player.disconnectedAt + graceLeftMs(room, player);
      return Math.min(graceEnds, atMs + pauseBudgetMs() - pauseUsedMs(player, atMs));
    });
  return deadlines.length ? Math.min.apply(null, deadlines) : null;
}

function playerState(player) {
  return {
    name: player.identityId ? player.name : "",
    score: player.score,
    connected: !!player.connected,
    ready: !!player.ready,
    exhausted: !!player.exhausted,
    voiceEnabled: !!player.voiceEnabled,
    nextAt: player.nextAt,
    wrong: player.wrong,
    answered: player.answered,
    total: player.questionQueue.length,
    away: !!player.identityId && !player.connected,
    left: !!player.left,
  };
}

function shownSubjectName(room) {
  if (room.mode === "math") return "";
  return (room.subject && room.subject.name) || "";
}

function rematchUntilOf(room) {
  return room.endedAt + cfg.resultTtlSeconds * 1000;
}

function attemptUsedBy(room, side) {
  var player = room.players[side];
  return !!room.deciding && !!player && player.tiebreakUsed === true;
}

function absenceMsOf(room, side) {
  if (!side || (room.status !== "active" && room.status !== "paused")) return null;
  if (!isNeeded(room, side) || isOut(room, side === "host" ? "guest" : "host")) return null;
  var player = room.players[side];
  var budgetLeftMs = Math.max(0, pauseBudgetMs() - pauseUsedMs(player, Date.now()));
  return Math.min(graceLeftMs(room, player), budgetLeftMs);
}

function makeState(room, revealSpectatorAnswers, ownSide) {
  var host = room.players.host;
  var guest = room.players.guest;
  var spectatorView = revealSpectatorAnswers === true;

  return {
    code: room.code,
    mode: room.mode || "subject",
    status: room.status,
    phase: room.phase,
    matchId: room.match ? room.match.id : null,
    serverNow: Date.now(),
    startsAt: room.startsAt,
    endsAt: room.endsAt,
    pausedUntil: pausedUntilOf(room, Date.now()),
    lead: leadOf(host.score, guest.score),
    stepsToWin: STEPS_TO_WIN,
    rematch: room.rematch ? { offeredBy: room.rematch.offeredBy, expiresAt: room.rematch.expiresAt } : null,
    rematchUntil: room.status === "finished" && !spectatorView ? rematchUntilOf(room) : null,
    attemptUsed: spectatorView ? null : attemptUsedBy(room, ownSide),
    absenceMs: spectatorView ? null : absenceMsOf(room, ownSide),
    winner: room.winner,
    finishReason: room.finishReason,
    timeLimitSec: room.timeLimitSec,
    remainingSec: remainingOf(room),
    visibility: isRoomPublic(room) ? "public" : "private",
    voiceAllowed: isVoiceAllowed(room),
    waitTimeoutSec: roomWaitTimeoutSecondsFor(room),
    waitDeadlineAt: Number(room.waitDeadlineAt || 0),
    waitRemainingSec: getRoomWaitRemainingSec(room),
    ropePosition: room.rope.position,
    ropeLimit: room.rope.limit,
    spectatorCount: getRoomSpectatorCount(room),
    spectatorQuestion: spectatorView ? buildSpectatorQuestionView(room) : null,
    spectatorQuestions: spectatorView ? buildSpectatorQuestionsView(room) : null,
    canStart:
      room.status !== "active" &&
      room.status !== "paused" &&
      room.status !== "finished" &&
      !!guest.identityId &&
      guest.connected &&
      !!guest.ready,
    subject: {
      id: room.subject.id,
      name: shownSubjectName(room),
      language: room.mode === "math" ? "" : room.subject.language || "",
    },
    math:
      room.mode === "math" && room.mathConfig
        ? {
            operations: room.mathConfig.operations.slice(),
            difficulty: room.mathConfig.difficulty,
          }
        : null,
    // Opponent-facing bot metadata only: name + difficulty label. Internal
    // tuning fields (delay/accuracy/jitter) are never exposed to clients or
    // spectators.
    opponentType: roomOpponentType(room),
    bot: room.bot
      ? {
          name: guest.name,
          difficulty: room.bot.difficulty,
          difficultyLabel: room.bot.difficultyLabel,
        }
      : null,
    players: {
      host: playerState(host),
      guest: Object.assign(playerState(guest), { isBot: !!guest.isBot }),
    },
  };
}

function emitRoomState(room) {
  // Players get the player state, with the opponent's answer detail fully
  // masked. Spectator sockets get their own state instead: correctness while
  // the match runs, option indices only once it has finished. So neither an
  // opponent nor a self-spectator on a watch link can read the key to a
  // shared-bank question that is still ahead.
  var watching = room.spectators instanceof Set ? Array.from(room.spectators) : [];
  var seated = ["host", "guest"].filter(function (side) {
    return !!room.players[side].socketId;
  });
  var apart = watching.concat(seated.map(function (side) {
    return room.players[side].socketId;
  }));
  io.to(room.code).except(apart).emit("room:state", makeState(room, false));
  seated.forEach(function (side) {
    emitToSide(room, side, "room:state", makeState(room, false, side));
  });

  if (watching.length > 0) {
    var spectatorState = makeState(room, true);
    watching.forEach(function (socketId) {
      emitSocketEvent(socketId, "room:state", spectatorState);
    });
  }

  live.roomState(room);
}

function tickOf(room) {
  return { remainingSec: remainingOf(room), matchId: room.match ? room.match.id : null };
}

function emitTick(room) {
  emitRoomEvent(room.code, "game:tick", tickOf(room));
  live.event(room, "game:tick", { remainingSec: remainingOf(room) });
}

function emitToSide(room, side, eventName, payload) {
  var player = room.players[side];
  if (!player || !player.socketId) return;
  emitSocketEvent(player.socketId, eventName, payload);
}

function emitRoomSnapshotToSide(room, side) {
  if (!room) return;
  emitRoomState(room);
  emitVoicePresence(room);

  if (room.status === "active" || room.status === "paused") {
    if (side === "host" || side === "guest") {
      sendCurrentQuestion(room, side);
    }
    emitTick(room);
  }
}

function emitSnapshotToSocket(socketId, room, side) {
  emitSocketEvent(socketId, "room:state", makeState(room, side === "spectator", side));
  emitSocketEvent(socketId, "voice:presence", voicePresenceOf(room));

  if (room.status === "active" || room.status === "paused") {
    if (side === "host" || side === "guest") {
      sendCurrentQuestion(room, side);
    }
    emitSocketEvent(socketId, "game:tick", tickOf(room));
  }
}

const MATCH_TIMERS = ["start", "end", "idle", "bot", "next:host", "next:guest"];

function clearRoomTimer(room, name) {
  if (!room.timers[name]) return;
  clearTimeout(room.timers[name]);
  delete room.timers[name];
}

function setRoomTimer(room, name, delayMs, run) {
  clearRoomTimer(room, name);
  room.timers[name] = setTimeout(function () {
    delete room.timers[name];
    if (rooms.get(room.code) !== room) return;
    run();
  }, Math.max(0, delayMs));
}

function setMatchTimer(room, name, delayMs, run) {
  var matchId = room.match.id;
  var phase = room.phase;
  setRoomTimer(room, name, delayMs, function () {
    if (room.match.id !== matchId || room.phase !== phase) return;
    run();
  });
}

function clearMatchTimers(room) {
  MATCH_TIMERS.forEach(function (name) {
    clearRoomTimer(room, name);
  });
}

function clearRoomTimers(room) {
  Object.keys(room.timers).forEach(function (name) {
    clearRoomTimer(room, name);
  });
}

function clearDisconnectTimer(room, side) {
  clearRoomTimer(room, "absence:" + side);
}

function setDisconnectTimer(room, side, callback) {
  setRoomTimer(room, "absence:" + side, graceLeftMs(room, room.players[side]), callback);
}

const CODE_LOOKUP_MS = 1500;
const DB_ATTEMPT_MS = 10000;
const CODE_LOOKUP_TRIES = 5;
const reservedCodes = new Set();

function isCodeInUse(code) {
  return rooms.has(code) || reservedCodes.has(code) || hasUnsavedMatch(code);
}

function generateUniqueRoomCode() {
  var attempts = 0;
  while (attempts < 2000) {
    attempts += 1;
    var code = randomCode(6);
    if (!isCodeInUse(code)) return code;
  }
  var tick = 0;
  while (tick < 1000) {
    var fallbackCode = String((Date.now() + tick) % 1000000).padStart(6, "0");
    if (!isCodeInUse(fallbackCode)) return fallbackCode;
    tick += 1;
  }
  return String(Math.floor(Math.random() * 1000000)).padStart(6, "0");
}

function withinLimit(promise, limitMs) {
  return new Promise(function (resolve, reject) {
    var timer = setTimeout(function () {
      reject(Object.assign(new Error("no answer within " + limitMs + " ms"), { timedOut: true }));
    }, limitMs);
    promise.then(
      function (value) {
        clearTimeout(timer);
        resolve(value);
      },
      function (err) {
        clearTimeout(timer);
        reject(err);
      },
    );
  });
}

const CODE_ALERT_EVERY_MS = 60000;
let codeAlertAt = 0;

function alertNoRoomCode() {
  if (codeAlertAt && Date.now() - codeAlertAt < CODE_ALERT_EVERY_MS) return;
  codeAlertAt = Date.now();
  console.error("[online-game:alert] no free room code after " + CODE_LOOKUP_TRIES + " tries, rooms are being refused");
}

async function reserveRoomCode() {
  for (var tried = 0; tried < CODE_LOOKUP_TRIES; tried += 1) {
    var code = generateUniqueRoomCode();
    reservedCodes.add(code);
    try {
      var taken = await withDbConnection(CODE_LOOKUP_MS, null, function (connection) {
        return codeStands(connection, code);
      });
      if (!taken) return { code: code, unchecked: false };
    } catch (err) {
      logServerError("room-code-lookup", err);
      return { code: code, unchecked: true };
    }
    reservedCodes.delete(code);
  }
  alertNoRoomCode();
  return null;
}
function normalizeQuestionRows(rows) {
  var out = [];
  var i;

  for (i = 0; i < rows.length; i += 1) {
    var row = rows[i] || {};
    var question = String(
      row.question_text != null ? row.question_text : row.text,
    )
      .replace(/[\r\n\t]+/g, " ")
      .replace(/\s+/g, " ")
      .trim();

    var list = [];
    if (Array.isArray(row.options)) {
      list = row.options
        .map(function (item) {
          return String(item == null ? "" : item).trim();
        })
        .filter(Boolean);
    } else {
      list = [
        String(row.option1 == null ? "" : row.option1).trim(),
        String(row.option2 == null ? "" : row.option2).trim(),
        String(row.option3 == null ? "" : row.option3).trim(),
        String(row.option4 == null ? "" : row.option4).trim(),
      ].filter(Boolean);
    }

    var correctValue = String(
      row.correct != null
        ? row.correct
        : row.correct_option != null
          ? row.correct_option
          : row.option1 == null
            ? ""
            : row.option1,
    ).trim();

    if (!question || !correctValue) continue;

    var unique = [];
    var seen = new Set();
    var j;
    for (j = 0; j < list.length; j += 1) {
      var item = list[j];
      if (seen.has(item)) continue;
      seen.add(item);
      unique.push(item);
    }

    if (unique.length < 2 || unique.indexOf(correctValue) === -1) continue;

    out.push({
      id: toInt(row.id, 0, 0),
      text: question,
      correct: correctValue,
      options: unique,
      imageUrl: String(row.imageUrl || row.image_url || "").trim(),
      imageUnavailable: Boolean(row.imageUnavailable || row.image_unavailable),
    });
  }

  return out;
}

function getMathQuestionCountByTime(timeLimitSec) {
  if (toInt(timeLimitSec, 0, 0, 600) === 0) return 1500;
  var safe = toInt(timeLimitSec, 60, 30, 600);
  var scaled = safe * 2;
  if (scaled < 120) scaled = 120;
  if (scaled > 700) scaled = 700;
  return scaled;
}

function buildMathQuestionBank(count, operations, difficulty) {
  var safeOps = normalizeMathOperations(operations);
  if (!safeOps.length) safeOps = ["+"];

  return buildBank(
    toInt(count, 120, 1, 2000),
    safeOps,
    normalizeMathDifficulty(difficulty),
    { randomInt: randomInt },
  ).questions;
}

function buildMathSubjectName(operations, difficulty) {
  var safeOps = normalizeMathOperations(operations);
  if (!safeOps.length) safeOps = ["+"];
  var safeDifficulty = normalizeMathDifficulty(difficulty);
  var difficultyText = MATH_DIFFICULTY_LABELS[safeDifficulty] || "Oson";
  var opNames = safeOps.map(function (item) {
    return item === "compare" ? "<=>" : item;
  });
  return safeSubjectName(
    "Matematik savol-javob (" +
      opNames.join(" ") +
      ", " +
      difficultyText +
      ")",
  );
}

function scheduleRoomCleanup(room) {
  setRoomTimer(room, "cleanup", cfg.resultTtlSeconds * 1000, function () {
    cleanUpFinishedRoom(room);
  });
}

function cleanUpFinishedRoom(room) {
  if (rooms.get(room.code) !== room || room.status !== "finished") return;
  room.cleanupDue = true;
  if (room.rematch) return;

  var match = room.match;
  if (unsavedMatches.has(match)) {
    if (match.saving) {
      match.done.then(function () {
        if (room.match === match) cleanUpFinishedRoom(room);
      });
      return;
    }
    giveUpSaving(match, "abandoned");
  }

  destroyRoom(room.code);
}

function closeRematch(room, why, by) {
  if (!room.rematch) return;
  clearRoomTimer(room, "rematch");
  room.rematch = null;
  ["host", "guest"].forEach(function (side) {
    emitToSide(room, side, "room:rematch:closed", { why: why, by: by });
  });
  emitRoomState(room);
  if (room.cleanupDue) cleanUpFinishedRoom(room);
}

function expireRematchAfter(room, delayMs) {
  var offer = room.rematch;
  setRoomTimer(room, "rematch", delayMs, function () {
    closeRematch(room, "expired", offer.offeredBy);
  });
}

function rematchAwayCode(askingSide) {
  return askingSide === "guest" ? "opponent_offline" : "guest_left";
}

function offerRematch(room, side, reply) {
  if (Date.now() >= rematchUntilOf(room)) {
    reply(refusal("rematch_expired"));
    return;
  }
  var other = room.players[side === "host" ? "guest" : "host"];
  if (!other.identityId || !other.connected) {
    reply(refusal(rematchAwayCode(side)));
    return;
  }
  var elsewhere = rematchSeatRefusal(room, side);
  if (elsewhere) {
    reply(refusal(elsewhere));
    return;
  }

  room.rematch = { offeredBy: side, expiresAt: Date.now() + REMATCH_OFFER_MS };
  room.rematchDeclined = false;
  expireRematchAfter(room, REMATCH_OFFER_MS);
  if (other.isBot) {
    startRematch(room, side, reply);
    return;
  }
  emitRoomState(room);
  reply({ ok: true, state: makeState(room, false, side) });
}

function startRematch(room, askingSide, reply) {
  var offer = room.rematch;
  var sockets = seatSockets(room);
  clearRoomTimer(room, "rematch");
  room.asking = true;
  askAlive(room, ["host", "guest"], function (silent, asked) {
    room.asking = false;
    if (rooms.get(room.code) !== room || room.status !== "finished") {
      reply(refusal("rematch_expired"));
      return;
    }
    if (silent.length) {
      dropSilent(asked, silent);
      if (room.rematch === offer) expireRematchAfter(room, offer.expiresAt - Date.now());
      reply(refusal("opponent_offline"));
      return;
    }
    if (room.rematch !== offer) {
      reply(refusal("rematch_expired"));
      return;
    }
    if (sockets !== seatSockets(room) || !room.players.host.connected || !room.players.guest.connected) {
      expireRematchAfter(room, offer.expiresAt - Date.now());
      reply(refusal(rematchAwayCode(room.players.host.connected ? "host" : "guest")));
      return;
    }

    var elsewhere = rematchSeatRefusal(room, askingSide);
    if (elsewhere) {
      expireRematchAfter(room, offer.expiresAt - Date.now());
      reply(refusal(elsewhere));
      return;
    }

    room.players.guest.ready = true;
    delistRoom(room);
    beginMatch(room, "rematch");
    persistRoomSnapshot(room).catch(function (err) {
      logServerError("persist-room-rematch", err);
    });
    reply({ ok: true, state: makeState(room, false, askingSide) });
  });
}

function ownEnding(room, side) {
  return Object.assign({ mistakes: room.players[side].mistakes, rematchUntil: rematchUntilOf(room) }, room.ending);
}

function replayEnding(room, side) {
  if (room.status !== "finished" || !room.ending || !room.players[side]) return;
  emitToSide(room, side, "game:ended", Object.assign(ownEnding(room, side), { replay: true }));
}

function freshMatchSeat() {
  return {
    score: 0,
    queueIndex: 0,
    exhausted: false,
    currentQuestion: null,
    held: null,
    seq: 0,
    lastActionId: "",
    answered: 0,
    wrong: 0,
    nextAt: null,
    waitLeftMs: 0,
    mistakes: [],
    tiebreakUsed: false,
    tiebreakDrops: 0,
    droppedAt: 0,
    openingAwayMs: 0,
    asked: [],
    left: false,
    causedPause: false,
  };
}

function isNeeded(room, side) {
  var player = room.players[side];
  return room.deciding ? !player.tiebreakUsed : !player.exhausted;
}

function isAbsentFinished(player) {
  return player.exhausted && !player.connected;
}

function isOut(room, side) {
  return room.players[side].left && !isNeeded(room, side);
}

function unansweredOf(player) {
  return player.questionQueue.length - player.answered;
}

function tiebreakWanted(room, reason) {
  var host = room.players.host;
  var guest = room.players.guest;
  return tiebreak.needsTiebreak({
    reason: reason,
    hostScore: host.score,
    guestScore: guest.score,
    hostAnswered: host.answered,
    guestAnswered: guest.answered,
    hostGone: isAbsentFinished(host),
    guestGone: isAbsentFinished(guest),
  });
}

function finalizeGame(room, reason, stayed) {
  if (!room || room.status === "finished") return;

  delistRoom(room);
  clearMatchTimers(room);
  clearDisconnectTimer(room, "host");
  clearDisconnectTimer(room, "guest");
  var leftMs = room.phase === "play" ? clock.leftAt(room.endsAt, Date.now()) : room.leftMs;
  room.remainingSec = reason === "time" ? 0 : clock.secondsOf(leftMs);
  room.status = "finished";
  room.phase = null;
  room.startsAt = null;
  room.endsAt = null;
  room.pausedAt = 0;
  room.finishReason = reason || "unknown";
  room.endedByClock = room.endedByClock || reason === "time";
  room.endedAt = Date.now();
  room.lastActivityAt = room.endedAt;
  room.players.host.nextAt = null;
  room.players.guest.nextAt = null;

  room.winner = winnerFor({
    reason: reason,
    stayed: stayed,
    hostScore: room.players.host.score,
    guestScore: room.players.guest.score,
  });

  clearRoomInviteTokens(room.code);
  if (room.finishReason !== "unfinished") room.completedMatchCount += 1;

  emitRoomState(room);
  emitGameEnded(room, {
    winner: room.winner,
    reason: room.finishReason,
    ropePosition: room.rope.position,
    ropeLimit: room.rope.limit,
    scores: {
      host: room.players.host.score,
      guest: room.players.guest.score,
    },
    finishedAt: room.endedAt,
    forfeitSide:
      reason === "forfeit" || reason === "disconnect"
        ? stayed === "host"
          ? "guest"
          : "host"
        : "",
  });

  if (room.finishReason === "unfinished") {
    room.match.saved = true;
    persistRoomSnapshot(room).catch(function (err) {
      logServerError("persist-room-unfinished", err);
    });
  } else {
    saveMatch(room);
  }

  scheduleRoomCleanup(room);
}

function emitGameEnded(room, ending) {
  var seated = ["host", "guest"].filter(function (side) {
    return !!room.players[side].socketId;
  });
  var forRoom = Object.assign({ matchId: room.match.id }, ending);
  room.ending = forRoom;
  io.to(room.code)
    .except(
      seated.map(function (side) {
        return room.players[side].socketId;
      }),
    )
    .emit("game:ended", forRoom);
  seated.forEach(function (side) {
    emitToSide(room, side, "game:ended", ownEnding(room, side));
  });
  live.event(room, "game:ended", ending);
}

function finishOnClock(room, reason) {
  if (room.phase !== "tiebreak" && tiebreakWanted(room, reason)) {
    room.leftMs = 0;
    startTiebreak(room);
    return;
  }
  room.endedByClock = true;
  finalizeGame(room, room.phase === "tiebreak" ? "tiebreak" : reason);
}

function finishOnQuestions(room) {
  if (tiebreakWanted(room, "questions")) {
    if (room.phase === "play") room.leftMs = clock.leftAt(room.endsAt, Date.now());
    startTiebreak(room);
    return;
  }
  finalizeGame(room, "questions");
}

function finishByRules(room) {
  var host = room.players.host;
  var guest = room.players.guest;

  if (ropeEnding(leadOf(host.score, guest.score))) {
    finalizeGame(room, "rope");
    return true;
  }
  if (host.exhausted && guest.exhausted) {
    finishOnQuestions(room);
    return true;
  }
  if (
    isDecided({
      hostScore: host.score,
      guestScore: guest.score,
      hostLeft: unansweredOf(host),
      guestLeft: unansweredOf(guest),
    })
  ) {
    finalizeGame(room, "decided");
    return true;
  }
  return false;
}

function updateWaitingStatus(room) {
  if (
    !room ||
    room.status === "finished" ||
    room.status === "active" ||
    room.status === "paused"
  ) {
    return;
  }

  var guest = room.players.guest;
  if (guest.identityId && guest.connected && guest.ready) {
    room.status = "ready";
    return;
  }

  room.status = "waiting";
}

function resetMatchState(room) {
  clearRoomTimers(room);
  clearRoomWatchTokens(room.code);

  room.match = newMatch();
  room.rematch = null;
  room.rematchDeclined = false;
  room.ending = null;
  room.cleanupDue = false;
  room.winner = "";
  room.finishReason = "";
  room.endedAt = 0;
  room.startedAt = 0;
  room.waitDeadlineAt = 0;
  room.phase = null;
  room.startsAt = null;
  room.endsAt = null;
  room.leftMs = room.timeLimitSec > 0 ? room.timeLimitSec * 1000 : null;
  room.idleLeftMs = IDLE_END_MS;
  room.idleEndsAt = 0;
  room.deciding = false;
  room.tiebreakQuestion = null;
  room.tiebreakOpen = false;
  room.endedByClock = false;
  room.remainingSec = room.timeLimitSec;
  room.rope.position = 0;
  room.spectatorQuestion = createEmptySpectatorQuestions();

  ["host", "guest"].forEach(function (side) {
    var player = room.players[side];
    var queue = player.asked.length
      ? arrangeQueue(player.questionQueue, shuffleInPlace, player.asked.slice(-REPEAT_DISTANCE))
      : player.questionQueue;
    Object.assign(player, freshMatchSeat(), {
      questionQueue: queue,
      pauseUsedMs: 0,
      pauseSince: 0,
      absenceSpent: false,
    });
  });
  room.players.guest.botWrongStreak = 0;

  room.lastActivityAt = Date.now();
  room.pausedAt = 0;
}

function beginMatch(room, why) {
  resetMatchState(room);
  linkSeats(room);
  beginCountdown(room, why);
}

function beginCountdown(room, why) {
  clearMatchTimers(room);
  room.status = "active";
  room.phase = "countdown";
  room.startsAt = Date.now() + COUNTDOWN_MS;
  room.endsAt = null;
  if (!room.startedAt) room.startedAt = room.startsAt;

  emitRoomEvent(room.code, "match:countdown", { matchId: room.match.id, startsAt: room.startsAt, why: why });
  emitRoomState(room);
  setMatchTimer(room, "start", COUNTDOWN_MS, function () {
    openPlay(room);
  });
}

function openPlay(room) {
  var now = Date.now();
  room.phase = "play";
  room.endsAt = clock.endsAtFor(now, room.leftMs);

  if (room.endsAt === null) {
    armIdle(room, room.idleLeftMs);
  } else {
    setMatchTimer(room, "end", room.endsAt + LATE_ANSWER_MS - now, function () {
      finishOnClock(room, "time");
    });
  }

  var free = ["host", "guest"].filter(function (side) {
    var player = room.players[side];
    if (player.waitLeftMs <= 0) return true;
    player.nextAt = now + player.waitLeftMs;
    player.waitLeftMs = 0;
    scheduleNextQuestion(room, side);
    return false;
  });

  emitRoomState(room);
  free.forEach(function (side) {
    issueNextQuestion(room, side);
  });
  emitTick(room);
}

function armIdle(room, leftMs) {
  room.idleEndsAt = Date.now() + leftMs;
  setMatchTimer(room, "idle", leftMs, function () {
    finalizeGame(room, "idle");
  });
}

function scheduleNextQuestion(room, side) {
  setMatchTimer(room, "next:" + side, room.players[side].nextAt - Date.now(), function () {
    if (room.phase === "play" && room.endsAt !== null && Date.now() >= room.endsAt) return;
    issueNextQuestion(room, side);
  });
}

function sendCurrentQuestion(room, side) {
  var player = room.players[side];
  if (!player || !player.currentQuestion) return;
  if (player.currentQuestion.answered) return;

  emitToSide(room, side, "game:question", {
    side: side,
    matchId: room.match.id,
    total: player.questionQueue.length,
    seq: player.currentQuestion.seq,
    question: player.currentQuestion.question,
    options: player.currentQuestion.options,
    imageUrl: player.currentQuestion.imageUrl,
    imageUnavailable: player.currentQuestion.imageUnavailable,
  });
}

function deliverQuestion(room, side, payload) {
  var player = room.players[side];
  player.currentQuestion = Object.assign({}, payload, {
    options: payload.options.slice(),
    answered: false,
  });
  sendCurrentQuestion(room, side);

  var spectatorQuestion = {
    side: side,
    seq: payload.seq,
    question: payload.question,
    options: payload.options.slice(),
    imageUrl: payload.imageUrl,
    imageUnavailable: payload.imageUnavailable,
    answered: false,
    selectedIndex: -1,
    correctIndex: -1,
    isCorrect: false,
    playerName: player.name,
  };
  setSpectatorQuestionEntry(room, side, spectatorQuestion);
  // Spectator-only feed: players must not see the opponent's question text.
  emitToSpectators(room, "game:question:spectator", spectatorQuestion);

  if (side === "guest") {
    scheduleBotAnswer(room);
  }
}

function issueNextQuestion(room, side) {
  var player = room.players[side];
  player.nextAt = null;

  // Each side walks its own full-bank queue once: no question is repeated and no
  // question is recycled.
  if (player.queueIndex >= player.questionQueue.length) {
    player.currentQuestion = null;
    player.exhausted = true;
    emitToSide(room, side, "game:question", {
      side: side,
      matchId: room.match.id,
      total: player.questionQueue.length,
      exhausted: true,
    });
    return;
  }

  var held = player.held;
  player.held = null;
  var sourceQuestion = player.questionQueue[player.queueIndex];
  player.queueIndex += 1;
  player.seq += 1;
  if (held) {
    deliverQuestion(room, side, Object.assign({}, held, { seq: player.seq }));
    return;
  }
  player.asked.push(sourceQuestion);
  deliverQuestion(room, side, buildQuestionPayload(sourceQuestion, player.seq, shuffleInPlace));
}

function generateTiebreakQuestion(room) {
  if (room.mode !== "math" || !room.mathConfig) return undefined;
  return function () {
    return buildMathQuestionBank(1, room.mathConfig.operations, room.mathConfig.difficulty)[0];
  };
}

function startTiebreak(room) {
  clearMatchTimers(room);
  var now = Date.now();
  var host = room.players.host;
  var guest = room.players.guest;
  room.deciding = true;
  room.status = "active";
  room.phase = "tiebreak";
  room.startsAt = now + TIEBREAK_INTRO_MS;
  room.endsAt = room.startsAt + TIEBREAK_MS;
  room.tiebreakOpen = false;
  room.spectatorQuestion = createEmptySpectatorQuestions();

  var source = tiebreak.pickQuestion({
    bank: room.questionBank,
    hostAsked: host.asked,
    guestAsked: guest.asked,
    generate: generateTiebreakQuestion(room),
  });
  host.asked.push(source);
  guest.asked.push(source);
  room.tiebreakQuestion = buildQuestionPayload(source, 0, shuffleInPlace);

  ["host", "guest"].forEach(function (side) {
    var player = room.players[side];
    player.nextAt = null;
    player.waitLeftMs = 0;
    player.currentQuestion = null;
  });

  var absent = ["host", "guest"].filter(function (side) {
    return isNeeded(room, side) && !room.players[side].connected;
  });
  if (absent.length) {
    absent.forEach(function (side) {
      room.players[side].disconnectedAt = now;
      room.players[side].causedPause = true;
      startPauseClock(room, side);
    });
    enterPause(room);
    absent.forEach(function (side) {
      scheduleDisconnectAction(room, side);
    });
    return;
  }

  emitRoomEvent(room.code, "match:countdown", { matchId: room.match.id, startsAt: room.startsAt, why: "tiebreak" });
  emitRoomState(room);
  emitTick(room);
  setMatchTimer(room, "start", TIEBREAK_INTRO_MS, function () {
    openTiebreak(room);
  });
  setMatchTimer(room, "end", room.endsAt + LATE_ANSWER_MS - now, function () {
    finishOnClock(room, "tiebreak");
  });
}

function openTiebreak(room) {
  room.tiebreakOpen = true;
  emitRoomState(room);
  ["host", "guest"].forEach(function (side) {
    var player = room.players[side];
    if (player.tiebreakUsed) return;
    player.seq += 1;
    deliverQuestion(room, side, Object.assign({}, room.tiebreakQuestion, { seq: player.seq }));
  });
}

function isGuestBot(room) {
  return !!(
    room &&
    room.bot &&
    room.players &&
    room.players.guest &&
    room.players.guest.isBot
  );
}

// Schedules the virtual guest bot's answer for its current question after a
// realistic reaction delay. The bot answers only its own guest question and
// never peeks at the host question, so it holds no hidden information beyond a
// real guest player.
function scheduleBotAnswer(room) {
  if (!isGuestBot(room)) return;

  var guest = room.players.guest;
  var targetSeq = guest.currentQuestion.seq;
  var delay = computeBotDelayMs(room.bot) + readingTimeMs(guest.currentQuestion);

  setMatchTimer(room, "bot", delay, function () {
    var question = guest.currentQuestion;
    if (!question || question.answered || question.seq !== targetSeq) return;

    var decision = chooseBotAnswer(
      room.bot,
      question,
      guest.botWrongStreak,
      Math.random,
    );
    guest.botWrongStreak = toInt(decision.wrongStreak, 0, 0);

    applyAnswer(room, "guest", decision.optionIndex, "");
    advanceAfterAnswer(room, "guest");
  });
}

// Applies a validated answer to the room: marks the question answered, updates
// score + rope, and fans the result out to the answering side, the opponent,
// and spectators. Shared by the human game:answer handler and the virtual bot so
// scoring and broadcasting stay identical across both paths.
function applyAnswer(room, side, optionIndex, actionId) {
  var player = room.players[side];
  var opponentSide = side === "host" ? "guest" : "host";
  var opponent = room.players[opponentSide];
  var question = player.currentQuestion;
  var deciding = room.phase === "tiebreak";

  question.answered = true;
  if (actionId) {
    player.lastActionId = actionId;
  }

  var isCorrect = optionIndex === question.correctIndex;
  if (isCorrect) {
    player.score += 1;
  } else {
    var mistake = {
      question: question.question,
      imageUrl: question.imageUrl,
      chosen: question.options[optionIndex],
      right: question.options[question.correctIndex],
    };
    if (deciding) mistake.deciding = true;
    player.mistakes.push(mistake);
    player.mistakes = player.mistakes.slice(-MISTAKES_SHOWN);
  }

  var waitMs = 0;
  if (deciding) {
    player.tiebreakUsed = true;
  } else {
    player.answered += 1;
    if (!isCorrect) player.wrong += 1;
    waitMs = holdFor(isCorrect, player.wrong);
    player.nextAt = Date.now() + waitMs;
    player.exhausted = player.queueIndex >= player.questionQueue.length;
  }
  room.rope.position = ropeOf(leadOf(room.players.host.score, room.players.guest.score));

  emitToSide(room, side, "game:answer:self", {
    matchId: room.match.id,
    seq: question.seq,
    selectedIndex: optionIndex,
    correctIndex: deciding && !isCorrect ? -1 : question.correctIndex,
    isCorrect: isCorrect,
    side: side,
    nextAt: player.nextAt,
    waitMs: waitMs,
  });

  if (opponent && opponent.socketId) {
    emitToSide(room, opponentSide, "game:answer:opponent", {
      matchId: room.match.id,
      side: side,
      isCorrect: isCorrect,
    });
  }

  var spectatorAnswer = {
    side: side,
    seq: question.seq,
    question: question.question,
    options: question.options.slice(),
    imageUrl: question.imageUrl,
    imageUnavailable: question.imageUnavailable,
    selectedIndex: optionIndex,
    correctIndex: question.correctIndex,
    isCorrect: isCorrect,
    answered: true,
    playerName: player.name,
  };
  // The full entry (with the indices) is kept in room state so the post-match
  // summary can reveal it, but it is never broadcast live: the room channel
  // carries the player-masked state, and the spectator feed below is index-free
  // until the room is "finished". This mask is the PRIMARY answer-secrecy
  // defense. Both sides play the same shared bank in different orders, so a
  // question shown on the opponent's panel is one the watcher may still face; a
  // player who opens their own watch link from a logged-out session is
  // indistinguishable from a real viewer, so a live correctIndex — or a
  // selectedIndex on a correct answer — would hand them an answer key.
  setSpectatorQuestionEntry(room, side, spectatorAnswer);
  emitToSpectators(
    room,
    "game:answer:spectator",
    isAnswerRevealAllowed(room)
      ? spectatorAnswer
      : maskLiveSpectatorEntry(spectatorAnswer),
  );

  emitRoomState(room);
  return isCorrect;
}

function advanceAfterAnswer(room, side) {
  if (room.phase === "tiebreak") {
    var host = room.players.host;
    var guest = room.players.guest;
    var rightSide = room.players[side].score > room.players[side === "host" ? "guest" : "host"].score ? side : "";
    var result = tiebreak.tiebreakResult({
      rightSide: rightSide,
      host: { tiebreakUsed: host.tiebreakUsed, gone: isOut(room, "host") },
      guest: { tiebreakUsed: guest.tiebreakUsed, gone: isOut(room, "guest") },
    });
    if (result) finalizeGame(room, "tiebreak");
    return;
  }
  if (finishByRules(room)) return;
  if (room.endsAt === null) armIdle(room, IDLE_END_MS);
  scheduleNextQuestion(room, side);
}

function pauseBudgetMs() {
  return cfg.matchGraceSeconds * PAUSE_BUDGET_GRACES * 1000;
}

function pauseUsedMs(player, atMs) {
  return (
    toInt(player.pauseUsedMs, 0, 0) +
    (player.pauseSince ? atMs - player.pauseSince : 0)
  );
}

function stopPauseClock(player) {
  player.pauseUsedMs = pauseUsedMs(player, Date.now());
  player.pauseSince = 0;
}

function startPauseClock(room, side) {
  var player = room.players[side];
  var other = room.players[side === "host" ? "guest" : "host"];
  if (other.connected) stopPauseClock(other);
  if (!player.pauseSince) player.pauseSince = Date.now();
}

function sidesOutOfPauseTime(room, atMs) {
  var budgetMs = pauseBudgetMs();
  return ["host", "guest"].filter(function (side) {
    var player = room.players[side];
    return player.pauseSince && pauseUsedMs(player, atMs) >= budgetMs;
  });
}

function dropHeldQuestion(player) {
  if (!player.held) return;
  player.held = null;
  player.questionQueue.push(player.questionQueue.splice(player.queueIndex, 1)[0]);
}

function pauseMatch(room) {
  var now = Date.now();
  if (room.phase === "play") {
    room.leftMs = clock.leftAt(room.endsAt, now);
    if (room.endsAt === null) room.idleLeftMs = Math.max(0, room.idleEndsAt - now);
  }

  ["host", "guest"].forEach(function (side) {
    var player = room.players[side];
    if (player.nextAt) {
      player.waitLeftMs = Math.max(0, player.nextAt - now);
      player.nextAt = null;
    }
    var open = player.currentQuestion && !player.currentQuestion.answered;
    if (open && room.phase === "play") {
      player.queueIndex -= 1;
      player.held = player.currentQuestion;
      if (!player.connected) dropHeldQuestion(player);
    }
    player.currentQuestion = null;
  });

  clearMatchTimers(room);
  room.status = "paused";
  room.phase = null;
  room.startsAt = null;
  room.endsAt = null;
  room.pausedAt = now;
}

function enterPause(room) {
  pauseMatch(room);
  ["host", "guest"].forEach(function (side) {
    var player = room.players[side];
    if (player.connected || player.left || isNeeded(room, side)) return;
    player.disconnectedAt = Date.now();
    startAbsence(room, side);
  });
  emitRoomState(room);
}

function startAbsence(room, side) {
  room.players[side].absenceSpent = false;
  startPauseClock(room, side);
  scheduleDisconnectAction(room, side);
}

function seatSockets(room) {
  return room.players.host.socketId + " " + room.players.guest.socketId;
}

function holdsItsSocket(room, side) {
  var socketId = room.players[side].socketId;
  var presence = socketPresence.get(socketId);
  return !!(io.sockets.sockets.get(socketId) && presence && presence.roomCode === room.code && presence.side === side);
}

function askAlive(room, sides, done) {
  var asked = sides.filter(function (side) {
    return !room.players[side].isBot;
  });
  var silent = [];
  var sockets = { host: room.players.host.socketId, guest: room.players.guest.socketId };
  var waiting = asked.length;
  var finish = function () {
    try {
      done(silent, sockets);
    } catch (err) {
      logServerError("room:alive", err);
    }
  };
  if (!waiting) {
    finish();
    return;
  }

  asked.forEach(function (side) {
    var heard = function (error) {
      if (error) silent.push(side);
      waiting -= 1;
      if (!waiting) finish();
    };
    if (!holdsItsSocket(room, side)) {
      if (room.players[side].connected) loseSeatSocket(room, side, room.players[side].identityId);
      heard(new Error("gone"));
      return;
    }
    var socket = io.sockets.sockets.get(room.players[side].socketId);
    socket.timeout(ALIVE_MS).emit("room:alive", heard);
  });
}

function dropSilent(sockets, sides) {
  sides.forEach(function (side) {
    var socket = io.sockets.sockets.get(sockets[side]);
    if (socket) socket.disconnect(true);
  });
}

function goOnWhenAllBack(room) {
  if (room.status !== "paused" || room.asking) return;
  var missing = ["host", "guest"].some(function (side) {
    return isNeeded(room, side) && !room.players[side].connected;
  });
  if (missing) return;

  var present = ["host", "guest"].filter(function (side) {
    return room.players[side].connected;
  });
  room.asking = true;
  askAlive(room, present, function (silent, sockets) {
    room.asking = false;
    if (rooms.get(room.code) !== room || room.status !== "paused") return;

    var failed = present.filter(function (side) {
      return silent.indexOf(side) !== -1 || room.players[side].socketId !== sockets[side];
    });
    var holding = failed.filter(function (side) {
      return isNeeded(room, side);
    });
    if (holding.length) {
      present.forEach(function (side) {
        if (failed.indexOf(side) === -1) stopPauseClock(room.players[side]);
      });
      holding.forEach(function (side) {
        var player = room.players[side];
        if (!player.pauseSince) player.pauseSince = Date.now();
      });
    }

    dropSilent(sockets, silent);
    if (room.status !== "paused") return;
    if (!holding.length) {
      goOn(room);
      return;
    }
    if (settleSpentPause(room, Date.now())) return;
    goOnWhenAllBack(room);
  });
}

function isOpening(room) {
  return !room.deciding && !room.players.host.seq && !room.players.guest.seq;
}

function graceLeftMs(room, player) {
  return Math.max(0, cfg.matchGraceSeconds * 1000 - (isOpening(room) ? player.openingAwayMs : 0));
}

function goOn(room) {
  var opening = isOpening(room);
  var charge = room.deciding ? TIEBREAK_INTRO_MS : COUNTDOWN_MS;
  ["host", "guest"].forEach(function (side) {
    var player = room.players[side];
    stopPauseClock(player);
    if (opening) player.pauseUsedMs = 0;
    else if (player.causedPause) player.pauseUsedMs += charge;
    player.causedPause = false;
    if (!player.connected) {
      player.absenceSpent = false;
      clearDisconnectTimer(room, side);
    }
  });
  room.pausedAt = 0;
  syncLobbyEntry(room);
  if (room.deciding) {
    startTiebreak(room);
    return;
  }
  beginCountdown(room, opening ? "start" : "resume");
}

function settleSpentPause(room, atMs) {
  sidesOutOfPauseTime(room, atMs).forEach(function (side) {
    settleSpentAbsence(room, side);
  });
  return room.status === "finished";
}

function finishAgainstOut(room) {
  finalizeGame(room, room.deciding ? "tiebreak" : "questions");
}

function settleSpentAbsence(room, side) {
  if (room.status === "finished") return;
  var otherSide = side === "host" ? "guest" : "host";
  var other = room.players[otherSide];
  room.players[side].absenceSpent = true;
  if (!isNeeded(room, side)) {
    if (other.absenceSpent) finalizeGame(room, "unfinished");
  } else if (isOut(room, otherSide)) {
    finishAgainstOut(room);
  } else if (other.connected) {
    finalizeGame(room, "disconnect", otherSide);
  } else if (other.absenceSpent) {
    finalizeGame(room, "unfinished");
  }
}

function spendTiebreakDrop(room, side) {
  var player = room.players[side];
  player.tiebreakDrops += 1;
  if (player.tiebreakDrops < 2) return false;

  player.tiebreakUsed = true;
  player.currentQuestion = null;
  var result = tiebreak.tiebreakResult({
    rightSide: "",
    host: { tiebreakUsed: room.players.host.tiebreakUsed, gone: isOut(room, "host") },
    guest: { tiebreakUsed: room.players.guest.tiebreakUsed, gone: isOut(room, "guest") },
  });
  if (!result) return false;
  finalizeGame(room, "tiebreak");
  return true;
}

function loseSeatSocket(room, side, identityId) {
  var player = room.players[side];
  if (!room.players[side === "host" ? "guest" : "host"].connected) {
    settleSpentPause(room, Date.now());
  }

  player.connected = false;
  player.socketId = "";
  player.disconnectedAt = Date.now();
  player.voiceEnabled = false;
  emitVoicePresence(room);
  if (room.status === "finished") closeRematch(room, "left", side);

  if (room.status === "active" || room.status === "paused") {
    var closing =
      room.status === "active" &&
      room.endsAt !== null &&
      player.disconnectedAt >= room.endsAt - LATE_ANSWER_MS;
    player.droppedAt = player.disconnectedAt;
    dropHeldQuestion(player);
    if (!closing && room.deciding && isNeeded(room, side) && spendTiebreakDrop(room, side)) return;
    if (closing || (room.status === "active" && !isNeeded(room, side))) {
      emitRoomState(room);
      return;
    }
    if (isNeeded(room, side)) player.causedPause = true;
    startPauseClock(room, side);
    if (settleSpentPause(room, player.disconnectedAt)) return;
    if (room.status === "active") {
      enterPause(room);
    } else {
      emitRoomState(room);
    }
    scheduleDisconnectAction(room, side);
    return;
  }

  if (
    room.status === "paused" ||
    room.status === "waiting" ||
    room.status === "ready"
  ) {
    updateWaitingStatus(room);
    if (side === "host") {
      delistRoom(room);
    } else {
      syncLobbyEntry(room);
    }
    emitRoomState(room);
    if (side === "guest") scheduleDisconnectAction(room, side);
    return;
  }

  if (room.status === "finished") {
    clearIdentityPresenceLink(identityId, room.code, side);
    emitRoomState(room);
    emitVoicePresence(room);
  }
}

function releaseReplacedSocket(socketId, room) {
  socketPresence.delete(socketId);
  var socket = io.sockets.sockets.get(socketId);
  if (!socket) return;
  emitSocketEvent(socketId, "seat:replaced", { code: room.code });
  socket.data.roomCodeHint = "";
  socket.leave(room.code);
}

function noteReturn(room, player) {
  if (!player.droppedAt) return;
  var awayMs = Date.now() - player.droppedAt;
  player.droppedAt = 0;
  if (room.status !== "active" && room.status !== "paused") return;
  if (isOpening(room)) player.openingAwayMs += awayMs;
}

function attachSocketToRoomSide(socket, room, side, identityId) {
  var player = room.players[side];
  if (!player) return;

  var previousSocketId = player.socketId;
  player.socketId = socket.id;

  if (previousSocketId && previousSocketId !== socket.id) {
    releaseReplacedSocket(previousSocketId, room);
  }
  if (player.identityId && player.identityId !== identityId) {
    clearIdentityPresenceLink(player.identityId, room.code, side);
  }

  noteReturn(room, player);
  player.identityId = identityId;
  player.connected = true;
  player.left = false;
  player.disconnectedAt = 0;
  player.voiceEnabled = false;
  if (!isVoiceAllowed(room)) setPlayerVoiceEnabled(room, "host", false);

  socket.join(room.code);
  if (cfg.publicRoomsEnabled) {
    try {
      socket.leave(LOBBY_CHANNEL);
    } catch (_) {
      // ignore
    }
  }

  socketPresence.set(socket.id, {
    roomCode: room.code,
    side: side,
    identityId: identityId,
  });

  identityPresence.set(identityId, {
    roomCode: room.code,
    side: side,
    socketId: socket.id,
  });

  clearDisconnectTimer(room, side);
  emitToSide(room, side, "room:you", {
    side: side,
    code: room.code,
  });
  var otherSide = side === "host" ? "guest" : "host";
  if (room.players[otherSide].absenceSpent && isNeeded(room, otherSide)) {
    finalizeGame(room, "disconnect", side);
  }
  if (room.status === "paused") {
    player.absenceSpent = isNeeded(room, side) && player.absenceSpent;
    if (!room.players[otherSide].connected && isNeeded(room, otherSide)) stopPauseClock(player);
    goOnWhenAllBack(room);
  }
}

// Fail-closed: a session that belongs to one of the room's players (by userId
// or identityId) can never be attached as a spectator of that same room, so the
// answer-revealing spectator feed stays out of reach of the players. Returns
// false when the attachment was rejected; callers must not send spectator state
// in that case.
function attachSocketAsSpectator(socket, room) {
  if (!socket || !room) return false;
  if (
    resolveReconnectSideBySession(
      room,
      socket.data ? socket.data.session : null,
      socket.data ? socket.data.identityId : "",
    )
  ) {
    return false;
  }

  socket.join(room.code);
  socketPresence.set(socket.id, {
    roomCode: room.code,
    side: "spectator",
    identityId: "",
  });
  addRoomSpectator(room, socket.id);
  emitSocketEvent(socket.id, "room:you", {
    side: "spectator",
    code: room.code,
  });
  return true;
}

function detachSocketPresence(socketId) {
  var presence = socketPresence.get(socketId);
  if (!presence) return null;

  socketPresence.delete(socketId);

  var identity = identityPresence.get(presence.identityId);
  if (identity && identity.socketId === socketId) {
    identity.socketId = "";
    identityPresence.set(presence.identityId, identity);
  }

  return presence;
}

function clearIdentityPresenceLink(identityId, roomCode, side) {
  if (!identityId) return;
  var known = identityPresence.get(identityId);
  if (!known) return;
  if (roomCode && known.roomCode !== roomCode) return;
  if (side && known.side !== side) return;
  identityPresence.delete(identityId);
}

function clearGuestSeat(room) {
  clearIdentityPresenceLink(room.players.guest.identityId, room.code, "guest");
  clearDisconnectTimer(room, "guest");
  room.players.guest = {
    side: "guest",
    name: "Foydalanuvchi",
    userId: 0,
    identityId: "",
    socketId: "",
    connected: false,
    disconnectedAt: 0,
    ready: false,
    isBot: false,
    botWrongStreak: 0,
    voiceEnabled: false,
    questionQueue: room.players.guest.questionQueue,
    ...freshMatchSeat(),
  };
  setPlayerVoiceEnabled(room, "host", false);
  clearSpectatorQuestionEntry(room, "guest");
}

function destroyRoom(code) {
  var room = rooms.get(code);
  if (!room) return;

  delistRoom(room);
  room.lastActivityAt = Date.now();
  persistRoomSnapshot(room, {
    status: room.status === "finished" ? "finished" : "closed",
    lastActivityAt: room.lastActivityAt,
    markClosed: room.status !== "finished",
  }).catch(function (err) {
    logServerError("persist-room-closed", err);
  });

  clearRoomTimers(room);
  clearSocketEventRate(seatRateKey(room.code, "host"));
  clearSocketEventRate(seatRateKey(room.code, "guest"));

  ["host", "guest"].forEach(function (side) {
    var player = room.players[side];
    if (!player) return;

    if (player.identityId) {
      var known = identityPresence.get(player.identityId);
      if (known && known.roomCode === room.code && known.side === side) {
        identityPresence.delete(player.identityId);
      }
    }

    if (player.socketId) {
      socketPresence.delete(player.socketId);
      var sock = io.sockets.sockets.get(player.socketId);
      if (sock) {
        try {
          sock.leave(room.code);
        } catch (_) {
          // ignore
        }
      }
    }
  });

  if (room.spectators instanceof Set) {
    Array.from(room.spectators).forEach(function (socketId) {
      if (!socketId) return;
      socketPresence.delete(socketId);
      var sock = io.sockets.sockets.get(socketId);
      if (sock) {
        try {
          sock.leave(room.code);
        } catch (_) {
          // ignore
        }
      }
    });
    room.spectators.clear();
  }

  clearRoomInviteTokens(room.code);
  clearRoomWatchTokens(room.code);
  rooms.delete(code);
  live.roomGone(room);
}

async function getSubjectsForHost(userId) {
  var response = await fetchJsonFromApp("/api/game-online/catalog", {
    user_id: toInt(userId, 0, 0),
  });
  var rows = Array.isArray(response.subjects) ? response.subjects : [];
  return rows.map(function (row) {
    return {
      id: toInt(row.id, 0, 0),
      name: safeSubjectName(row.title || row.name),
      questionCount: toInt(
        row.questionCount != null ? row.questionCount : row.question_count,
        0,
        0,
      ),
      visibility: normalizeRoomVisibility(row.visibility),
    };
  });
}

async function getSubjectWithQuestions(userId, subjectId, publicRoom) {
  try {
    var response = await fetchJsonFromApp(
      "/api/game-online/content-sets/" + toInt(subjectId, 0, 0),
      {
        user_id: toInt(userId, 0, 0),
        public_room: publicRoom === true ? 1 : null,
      },
    );

    var questions = normalizeQuestionRows(response.questions || []);
    if (questions.length < 2) {
      return refusal("set_too_small");
    }

    var subject = response.subject && typeof response.subject === "object"
      ? response.subject
      : {};

    return {
      ok: true,
      subject: {
        id: toInt(subject.id, 0, 0),
        name: textOf(subject.name).trim() ? safeSubjectName(subject.name) : "",
        language: normalizeContentLanguage(subject.language),
      },
      questions: questions,
    };
  } catch (err) {
    if (err && APP_REFUSAL_CODES.indexOf(err.appCode) !== -1) {
      return refusal(err.appCode);
    }

    logServerError("subject-fetch", err);

    return refusal("set_load_failed");
  }
}

function ensureSocketInRoom(socket, expectedSide) {
  var presence = socketPresence.get(socket.id);
  if (!presence) return null;
  if (expectedSide && presence.side !== expectedSide) return null;

  var room = rooms.get(presence.roomCode);
  if (!room) return null;

  return {
    room: room,
    side: presence.side,
    presence: presence,
  };
}

function resolveReconnectSideBySession(room, session, identityId) {
  if (!room || !room.players) return "";
  var host = room.players.host;
  var guest = room.players.guest;
  var uid = toInt(session && session.uid, 0, 0);

  if (uid > 0) {
    if (host && toInt(host.userId, 0, 0) === uid) return "host";
    if (guest && toInt(guest.userId, 0, 0) === uid) return "guest";
  }

  if (host && host.identityId && host.identityId === identityId) return "host";
  if (guest && guest.identityId && guest.identityId === identityId)
    return "guest";
  return "";
}

function hasLeftMatch(room, side) {
  return (room.status === "active" || room.status === "paused") && room.players[side].left;
}

function seatOfIdentity(room, identityId) {
  return ["host", "guest"].find(function (side) {
    return room.players[side].identityId === identityId;
  }) || "";
}

function ownSeatOf(room, session, identityId) {
  var side = seatOfIdentity(room, identityId) || resolveReconnectSideBySession(room, session, identityId);
  return side && !hasLeftMatch(room, side) ? side : "";
}

function takeSeat(socket, room, side, identityId) {
  attachSocketToRoomSide(socket, room, side, identityId);
  updateWaitingStatus(room);
  syncLobbyEntry(room);
  emitRoomSnapshotToSide(room, side);
  replayEnding(room, side);
}

function recoverSocketFromRoomHint(socket, identityId) {
  if (socket.data.proto !== PROTOCOL) return false;

  var room = rooms.get(sanitizeRoomCode(socket.data.roomCodeHint));
  if (!room) return false;

  var side = seatOfIdentity(room, identityId);
  if (!side || hasLeftMatch(room, side)) return false;

  var presence = socketPresence.get(socket.id);
  if (presence && (presence.roomCode !== room.code || presence.side !== side)) return false;
  var open = openRoomOf(identityId);
  if (open && open !== room) return false;

  takeSeat(socket, room, side, identityId);
  return true;
}

function openRoomOf(identityId) {
  var linked = identityPresence.get(identityId);
  if (!linked) return null;

  var room = rooms.get(linked.roomCode);
  if (!room || (room.status === "finished" && !seatOfIdentity(room, identityId))) {
    identityPresence.delete(identityId);
  }

  return room && room.status !== "finished" ? room : null;
}

function linkSeats(room) {
  ["host", "guest"].forEach(function (side) {
    var player = room.players[side];
    if (player.isBot || !player.identityId) return;
    identityPresence.set(player.identityId, { roomCode: room.code, side: side, socketId: player.socketId });
  });
}

function isSeatedElsewhere(room, side) {
  var player = room.players[side];
  if (player.isBot) return false;

  return Array.from(rooms.values()).some(function (other) {
    if (other === room || other.status === "finished") return false;
    var seat = seatOfIdentity(other, player.identityId);
    return !!seat && !hasLeftMatch(other, seat);
  });
}

function rematchSeatRefusal(room, askingSide) {
  if (isSeatedElsewhere(room, askingSide)) return "already_in_room";

  return isSeatedElsewhere(room, askingSide === "guest" ? "host" : "guest") ? rematchAwayCode(askingSide) : "";
}

function alreadyInRoom(room) {
  return refusal("already_in_room", {
    code: room.code,
    status: room.status === "active" || room.status === "paused" ? "match" : "open",
  });
}

function refuseSocketInRoom(socket, reply) {
  var presence = socketPresence.get(socket.id);
  if (!presence) return false;
  var room = rooms.get(presence.roomCode);
  reply(room ? alreadyInRoom(room) : refusal("already_in_room"));
  return true;
}

function entryRefusal(room, identityId) {
  if (room.status === "finished") return "room_finished";
  if (room.status === "active" || room.status === "paused") return "match_in_progress";

  var guest = room.players.guest;
  if (guest.identityId && guest.identityId !== identityId) return "room_full";

  return "";
}

function roomOffer(room, ownSeat) {
  var math = room.mode === "math" && room.mathConfig ? room.mathConfig : null;
  return {
    ok: true,
    code: room.code,
    status: room.status,
    subjectName: shownSubjectName(room),
    hostName: room.players.host.name,
    mode: room.mode || "subject",
    operations: math ? math.operations.slice() : [],
    difficulty: math ? math.difficulty : "",
    timeLimitSec: room.timeLimitSec,
    visibility: isRoomPublic(room) ? "public" : "private",
    hostAway: !room.players.host.connected,
    ownSeat: ownSeat,
  };
}

// Resolves the host-owned room for a socket, re-attaching presence when a
// reconnect/refresh left socketPresence empty for this socket.id. Recovery is
// authorization-preserving: it only re-attaches the side that matches the
// session by userId/identityId (resolveReconnectSideBySession), so a guest can
// never be promoted to "host" here.
function ensureHostSocketInRoom(socket) {
  var info = ensureSocketInRoom(socket, "host");
  if (info) return info;

  if (socket && socket.data) {
    recoverSocketFromRoomHint(socket, socket.data.identityId);
  }

  return ensureSocketInRoom(socket, "host");
}

function holdsHostSeat(room, session) {
  var uid = toInt(session.uid, 0, 0);
  return uid > 0 && uid === toInt(room.players.host.userId, 0, 0);
}

function refuseSpectator(socket, reply) {
  var presence = socketPresence.get(socket.id);
  if (!presence || presence.side !== "spectator") return false;
  return refuseSocketInRoom(socket, reply);
}

function ownOpenSeat(identityId) {
  var room = openRoomOf(identityId);
  if (!room) return null;

  var side = seatOfIdentity(room, identityId);
  if (side) return { room: room, side: side };

  identityPresence.delete(identityId);
  return null;
}

function blockedByOwnRoom(socket, identityId, target, payload) {
  var presence = socketPresence.get(socket.id);
  if (presence && presence.side === "spectator") {
    var watched = rooms.get(presence.roomCode);
    return watched ? alreadyInRoom(watched) : refusal("already_in_room");
  }

  var refused = otherSeats(socket, identityId, target).find(function (held) {
    if (!isPreStartRoomStatus(held.room.status)) return true;
    var nobodyJoined = held.side === "host" && !held.room.players.guest.identityId;
    return !((!target && nobodyJoined) || (payload && payload.leaveOpenRoom === true));
  });

  return refused ? alreadyInRoom(refused.room) : null;
}

function seatOfSocket(socket) {
  var presence = socketPresence.get(socket.id);
  if (!presence || presence.side === "spectator") return null;

  var room = rooms.get(presence.roomCode);
  if (!room || room.status === "finished" || hasLeftMatch(room, presence.side)) return null;

  return { room: room, side: presence.side };
}

function otherSeats(socket, identityId, target) {
  var own = seatOfSocket(socket);
  var linked = ownOpenSeat(identityId);
  if (own && linked && own.room === linked.room) linked = null;

  return [own, linked].filter(function (held) {
    return !!held && held.room !== target;
  });
}

function leaveOtherRooms(socket, identityId, target) {
  var presence = socketPresence.get(socket.id);
  var finished = presence ? rooms.get(presence.roomCode) : null;
  if (finished && finished !== target && finished.status === "finished") {
    detachSocketPresence(socket.id);
    socket.leave(finished.code);
    clearIdentityPresenceLink(identityId, finished.code, presence.side);
    finished.players[presence.side].connected = false;
    finished.players[presence.side].socketId = "";
    finished.players[presence.side].left = true;
    closeRematch(finished, "left", presence.side);
    emitRoomState(finished);
  }

  otherSeats(socket, identityId, target).forEach(function (held) {
    giveUpSeat(socket, held);
  });
}

function giveUpSeat(socket, held) {
  var room = held.room;
  var seatSocketId = room.players[held.side].socketId;
  if (held.side === "host") {
    closeForHostLeaving(room);
    return;
  }

  if (seatSocketId === socket.id) {
    socketPresence.delete(socket.id);
    socket.leave(room.code);
  } else if (seatSocketId) {
    releaseReplacedSocket(seatSocketId, room);
  }
  clearGuestSeat(room);
  updateWaitingStatus(room);
  syncLobbyEntry(room);
  emitRoomState(room);
  emitVoicePresence(room);
}

function closeForHostLeaving(room) {
  markPreStartClose(room, CLOSE_HOST_LEFT);
  delistRoom(room);
  emitRoomEvent(room.code, "room:closed", {
    code: CLOSE_HOST_LEFT,
  });
  destroyRoom(room.code);
}

function roomMadeBy(identityId, requestId) {
  return (
    Array.from(rooms.values()).find(function (room) {
      return (
        room.status !== "finished" &&
        room.requestId === requestId &&
        room.requestedBy === identityId &&
        room.players.host.identityId === identityId
      );
    }) || null
  );
}

function readRequestId(payload) {
  var value = payload && payload.requestId;
  return typeof value === "string" && value.length <= 64 ? value : "";
}

function readTimeLimit(value) {
  var given = typeof value === "number" || (typeof value === "string" && value.trim() !== "");
  return given && TIME_LIMITS_SEC.indexOf(Number(value)) !== -1 ? Number(value) : DEFAULT_TIME_LIMIT_SEC;
}

function kickKeys(userId, identityId) {
  return [identityId].concat(toInt(userId, 0, 0) > 0 ? ["user:" + toInt(userId, 0, 0)] : []);
}

function kickedFrom(room, session, identityId) {
  return !!room.kicked && kickKeys(session.uid, identityId).some(function (key) {
    return room.kicked.has(key);
  });
}

function sendAwayKickedViewers(room) {
  Array.from(room.spectators).forEach(function (socketId) {
    var viewer = io.sockets.sockets.get(socketId);
    if (!viewer || !kickedFrom(room, viewer.data.session, viewer.data.identityId)) return;
    removeRoomSpectator(room, socketId);
    socketPresence.delete(socketId);
    emitSocketEvent(socketId, "room:closed", { code: "kicked" });
    viewer.leave(room.code);
  });
}

function scheduleDisconnectAction(room, side) {
  setDisconnectTimer(room, side, function () {
    var currentRoom = rooms.get(room.code);
    if (!currentRoom || currentRoom.status === "finished") return;

    var player = currentRoom.players[side];
    if (!player || player.connected) return;
    if (side === "host" && isPreStartRoomStatus(currentRoom.status)) return;

    if (currentRoom.status === "active" || currentRoom.status === "paused") {
      settleSpentAbsence(currentRoom, side);
      return;
    }

    clearGuestSeat(currentRoom);
    updateWaitingStatus(currentRoom);
    syncLobbyEntry(currentRoom);
    emitRoomState(currentRoom);
    emitVoicePresence(currentRoom);
  });
}

let notificationPollBusy = false;
let supportPollBusy = false;

async function emitNotificationSnapshot(socket, sub) {
  if (!socket || !sub) return { maxId: 0, unread: 0 };
  var state = await fetchNotificationStateForUser(sub.uid);
  if (state.unread !== sub.lastUnread) {
    socket.emit("count", { ok: true, unread: state.unread });
    sub.lastUnread = state.unread;
  }
  if (state.maxId > sub.lastId) {
    socket.emit("notifications", {
      ok: true,
      unread: state.unread,
      last_id: state.maxId,
    });
  }
  return state;
}

function supportCanEditMessage(sub, row) {
  if (!sub || !row) return false;
  var senderRole = String(row.sender_role == null ? "" : row.sender_role);
  var senderId = toInt(row.sender_id, 0, 0);
  if (sub.isAdmin) {
    return senderRole === "admin" && senderId === sub.uid;
  }
  return senderRole === "user" && senderId === sub.uid;
}

async function pollSupportSubscription(socket, sub) {
  if (!socket || !sub) return;
  var ticketId = toInt(sub.ticketId, 0, 0);
  if (ticketId <= 0) return;

  var lastKnownMessageId = toInt(sub.lastMessageId, 0, 0);
  var messageRows =
    (
      await dbPool.execute(
        "SELECT m.*, r.message AS reply_message, r.sender_role AS reply_sender_role, " +
          "r.is_deleted AS reply_is_deleted " +
          "FROM support_ticket_messages m " +
          "LEFT JOIN support_ticket_messages r ON r.id = m.reply_to_id " +
          "WHERE m.ticket_id = ? AND m.id > ? ORDER BY m.id ASC",
        [ticketId, lastKnownMessageId],
      )
    )[0] || [];

  var attachmentsByMessage = new Map();
  if (messageRows.length > 0) {
    var attachmentRows =
      (
        await dbPool.execute(
          "SELECT a.*, m.id AS message_id " +
            "FROM support_ticket_attachments a " +
            "JOIN support_ticket_messages m ON m.id = a.message_id " +
            "WHERE m.ticket_id = ? AND m.id > ? ORDER BY a.id ASC",
          [ticketId, lastKnownMessageId],
        )
      )[0] || [];

    attachmentRows.forEach(function (row) {
      var messageId = toInt(row.message_id, 0, 0);
      if (messageId <= 0) return;
      if (!attachmentsByMessage.has(messageId)) {
        attachmentsByMessage.set(messageId, []);
      }
      attachmentsByMessage.get(messageId).push(row);
    });
  }

  messageRows.forEach(function (msg) {
    var messageId = toInt(msg.id, 0, 0);
    if (messageId <= 0) return;
    if (messageId > sub.lastMessageId) {
      sub.lastMessageId = messageId;
    }

    var files = attachmentsByMessage.get(messageId) || [];
    var payloadFiles = files.map(function (file) {
      var mime = String(file.mime_type == null ? "" : file.mime_type);
      var attachmentId = toInt(file.id, 0, 0);
      return {
        id: attachmentId,
        name: String(file.original_name == null ? "" : file.original_name),
        mime: mime,
        is_image: mime.indexOf("image/") === 0,
        download_url: "/support/attachment?id=" + attachmentId,
        view_url: "/support/attachment?id=" + attachmentId + "&view=1",
      };
    });

    socket.emit("support:message", {
      id: messageId,
      ticket_id: sub.publicId,
      sender_role: String(msg.sender_role == null ? "" : msg.sender_role),
      can_edit: supportCanEditMessage(sub, msg),
      reply_to_id: toInt(msg.reply_to_id, 0, 0),
      reply_message: String(msg.reply_message == null ? "" : msg.reply_message),
      reply_sender_role: String(
        msg.reply_sender_role == null ? "" : msg.reply_sender_role,
      ),
      reply_is_deleted: toInt(msg.reply_is_deleted, 0, 0),
      message: String(msg.message == null ? "" : msg.message),
      created_at: String(msg.created_at == null ? "" : msg.created_at),
      updated_at: String(msg.updated_at == null ? "" : msg.updated_at),
      is_deleted: toInt(msg.is_deleted, 0, 0),
      attachments: payloadFiles,
    });
  });

  var statusRows =
    (
      await dbPool.execute(
        "SELECT id, new_status, created_at FROM support_ticket_status_history " +
          "WHERE ticket_id = ? AND id > ? ORDER BY id ASC",
        [ticketId, toInt(sub.lastStatusId, 0, 0)],
      )
    )[0] || [];

  statusRows.forEach(function (row) {
    var statusId = toInt(row.id, 0, 0);
    if (statusId <= 0) return;
    if (statusId > sub.lastStatusId) {
      sub.lastStatusId = statusId;
    }
    var statusMeta = supportStatusPayload(row.new_status);
    socket.emit("support:status", {
      id: statusId,
      new_status: statusMeta.new_status,
      label: statusMeta.label,
      class: statusMeta.class,
      created_at: String(row.created_at == null ? "" : row.created_at),
    });
  });

  var editRows =
    (
      await dbPool.execute(
        "SELECT m.*, r.message AS reply_message, r.sender_role AS reply_sender_role, " +
          "r.is_deleted AS reply_is_deleted " +
          "FROM support_ticket_messages m " +
          "LEFT JOIN support_ticket_messages r ON r.id = m.reply_to_id " +
          "WHERE m.ticket_id = ? AND m.updated_at IS NOT NULL AND m.updated_at > ? " +
          "ORDER BY m.updated_at ASC",
        [ticketId, normalizeSupportDateTime(sub.lastEditAt)],
      )
    )[0] || [];

  editRows.forEach(function (row) {
    var updatedAt = normalizeSupportDateTime(row.updated_at);
    if (updatedAt > sub.lastEditAt) {
      sub.lastEditAt = updatedAt;
    }
    socket.emit("support:edit", {
      id: toInt(row.id, 0, 0),
      sender_role: String(row.sender_role == null ? "" : row.sender_role),
      can_edit: supportCanEditMessage(sub, row),
      reply_to_id: toInt(row.reply_to_id, 0, 0),
      reply_message: String(row.reply_message == null ? "" : row.reply_message),
      reply_sender_role: String(
        row.reply_sender_role == null ? "" : row.reply_sender_role,
      ),
      reply_is_deleted: toInt(row.reply_is_deleted, 0, 0),
      message: String(row.message == null ? "" : row.message),
      updated_at: updatedAt,
      is_deleted: toInt(row.is_deleted, 0, 0),
    });
  });

  if (!sub.isAdmin) {
    var nowMs = Date.now();
    if (nowMs - toInt(sub.lastPresenceTouchAt, 0, 0) >= 5000) {
      await supportPresenceTouch(sub.uid, ticketId);
      sub.lastPresenceTouchAt = nowMs;
    }
  }
}

async function pollNotificationSubscriptions() {
  if (notificationPollBusy) return;
  notificationPollBusy = true;
  try {
    var userEntries = Array.from(notificationUserSockets.entries());
    var idx;
    for (idx = 0; idx < userEntries.length; idx += 1) {
      var entry = userEntries[idx];
      var uid = toInt(entry[0], 0, 0);
      var socketIds = entry[1];
      if (!(socketIds instanceof Set) || socketIds.size <= 0) {
        notificationUserSockets.delete(uid);
        continue;
      }

      var state = await fetchNotificationStateForUser(uid);
      Array.from(socketIds).forEach(function (socketId) {
        var socket = io.sockets.sockets.get(socketId);
        var sub = notificationSubscriptions.get(socketId);
        if (!socket || !sub || sub.uid !== uid) {
          removeNotificationSubscription(socketId);
          return;
        }

        if (state.unread !== sub.lastUnread) {
          socket.emit("count", { ok: true, unread: state.unread });
          sub.lastUnread = state.unread;
        }

        if (state.maxId > sub.lastId) {
          socket.emit("notifications", {
            ok: true,
            unread: state.unread,
            last_id: state.maxId,
          });
        }
      });
    }
  } catch (err) {
    logServerError("notifications-poll", err);
  } finally {
    notificationPollBusy = false;
  }
}

async function pollSupportSubscriptions() {
  if (supportPollBusy) return;
  supportPollBusy = true;
  try {
    var subEntries = Array.from(supportSubscriptions.entries());
    var idx;
    for (idx = 0; idx < subEntries.length; idx += 1) {
      var item = subEntries[idx];
      var socketId = item[0];
      var sub = item[1];
      var socket = io.sockets.sockets.get(socketId);
      if (!socket || !sub) {
        removeSupportSubscription(socketId);
        continue;
      }

      try {
        await pollSupportSubscription(socket, sub);
      } catch (subErr) {
        logServerError("support-poll", subErr);
      }
    }
  } finally {
    supportPollBusy = false;
  }
}

io.use(function (socket, next) {
  var auth =
    socket.handshake && socket.handshake.auth ? socket.handshake.auth : {};

  var token = "";
  if (auth && typeof auth.token === "string") token = auth.token;
  var roomCodeHint = "";
  if (auth && typeof auth.roomCode === "string") {
    roomCodeHint = sanitizeRoomCode(auth.roomCode);
  }

  var verified = verifySocketToken(token);
  if (!verified.ok) {
    next(new Error("unauthorized"));
    return;
  }

  sessionIsActive(dbPool, verified.session, cfg.tokenSecret)
    .then(function (active) {
      if (!active) {
        console.error("[online-game:auth] session inactive uid=" + (Number(verified.session.uid) || 0));
        next(new Error("unauthorized"));
        return;
      }

      if (!admitSocket(io, socket, verified.session, cfg.maxSocketsPerIdentity)) {
        console.error("[online-game:auth] too many connections uid=" + (Number(verified.session.uid) || 0));
        next(new Error(TOO_MANY_CONNECTIONS));
        return;
      }

      socket.data.session = verified.session;
      socket.data.identityId = buildIdentity(verified.session);
      socket.data.roomCodeHint = roomCodeHint;
      socket.data.proto = auth.proto === PROTOCOL ? PROTOCOL : 0;
      next();
    })
    .catch(function (err) {
      logServerError("auth", err);
      next(new Error("server_error"));
    });
});

const realtimeAuthSweep = setInterval(function () {
  io.sockets.sockets.forEach(function (socket) {
    var session = socket.data && socket.data.session;
    if (!session) return;

    if (Number(session.exp || 0) <= nowSec()) {
      socket.disconnect(true);
      return;
    }

    sessionIsActive(dbPool, session, cfg.tokenSecret)
      .then(function (active) {
        if (!active && socket.connected) socket.disconnect(true);
      })
      .catch(function (err) {
        logServerError("auth-sweep", err);
      });
  });
}, 30000);
realtimeAuthSweep.unref();

const on = createSocketHandler({
  log: function (event, message) {
    logServerError("handler:" + event, message);
  },
  failure: refusal("server_error"),
});

function isVersionFreeEvent(event) {
  return event === "session:refresh" || event.indexOf("notifications:") === 0 || event.indexOf("support:") === 0;
}

io.on("connection", function (socket) {
  var session = socket.data.session;
  var identityId = socket.data.identityId;

  socket.use(function (packet, next) {
    if (socket.data.proto === PROTOCOL || isVersionFreeEvent(String(packet[0]))) {
      next();
      return;
    }
    var ack = packet[packet.length - 1];
    if (!hitRateLimit(socket, String(packet[0]), ack)) {
      if (typeof ack === "function") ack(refusal("client_outdated"));
      emitSocketEvent(socket.id, "room:closed", { redirectToMain: true, reason: "client_outdated" });
    }
    if (isSocketEventRateLimited(socket.id, "client_outdated")) socket.disconnect(true);
  });

  emitSocketEvent(socket.id, "session:ready", {
    proto: PROTOCOL,
    authenticated: !!session.authenticated,
    username: session.username || "",
    uid: session.uid,
    expiresAt: toInt(session.exp, 0, 0),
  });

  on(socket, "session:refresh", function (payload, ack) {
    var reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket, "session:refresh", reply)) return;

    var verified = verifySocketToken(
      textOf(payload && payload.token),
    );
    if (!verified.ok || !sameSocketIdentity(session, verified.session)) {
      reply(refusal("unauthorized"));
      return;
    }

    sessionIsActive(dbPool, verified.session, cfg.tokenSecret)
      .then(function (active) {
        if (!active) {
          console.error("[online-game:auth] refresh refused uid=" + (Number(verified.session.uid) || 0));
          reply(refusal("unauthorized"));
          if (socket.connected) socket.disconnect(true);
          return;
        }

        // Mutated in place: the connection closure and `socket.data.session`
        // share this object, and the auth sweep reads the same reference.
        session.exp = verified.session.exp;
        session.username = verified.session.username;
        session.role = verified.session.role;
        session.supportAdmin = verified.session.supportAdmin;
        reply({ ok: true, expiresAt: session.exp });
      })
      .catch(function (err) {
        logServerError("auth-refresh", err);
        reply(refusal("server_error"));
      });
  });

  recoverSocketFromRoomHint(socket, identityId);

  on(socket, "notifications:subscribe", async function (payload, ack) {
    var reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket, "notifications:subscribe", reply)) return;

    if (!session.authenticated || toInt(session.uid, 0, 0) <= 0) {
      reply(refusal("unauthorized"));
      return;
    }

    var lastId = toInt(
      payload && (payload.last_id != null ? payload.last_id : payload.lastId),
      0,
      0,
    );

    removeNotificationSubscription(socket.id);
    var sub = {
      uid: toInt(session.uid, 0, 0),
      lastId: lastId,
      lastUnread: -1,
    };
    notificationSubscriptions.set(socket.id, sub);
    addNotificationSocket(sub.uid, socket.id);

    try {
      var state = await emitNotificationSnapshot(socket, sub);
      reply({
        ok: true,
        unread: state.unread,
        max_id: state.maxId,
      });
    } catch (_) {
      removeNotificationSubscription(socket.id);
      reply(refusal("server_error"));
    }
  });

  on(socket, "notifications:ack", function (payload, ack) {
    var reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket, "notifications:ack", reply)) return;

    var sub = notificationSubscriptions.get(socket.id);
    if (!sub) {
      reply(refusal("subscription_missing"));
      return;
    }

    var lastId = toInt(
      payload && (payload.last_id != null ? payload.last_id : payload.lastId),
      0,
      0,
    );
    if (lastId > sub.lastId) {
      sub.lastId = lastId;
    }
    reply({ ok: true });
  });

  on(socket, "notifications:unsubscribe", function (_payload, ack) {
    var reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket, "notifications:unsubscribe", reply)) return;
    removeNotificationSubscription(socket.id);
    reply({ ok: true });
  });

  on(socket, "support:subscribe", async function (payload, ack) {
    var reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket, "support:subscribe", reply)) return;

    if (!session.authenticated || toInt(session.uid, 0, 0) <= 0) {
      reply(refusal("unauthorized"));
      return;
    }

    var ticketPublicId = normalizeSupportPublicId(
      payload &&
        (payload.ticket_id != null ? payload.ticket_id : payload.ticketId),
    );
    if (!ticketPublicId) {
      reply(refusal("invalid_ticket"));
      return;
    }

    try {
      var access = await verifySupportTicketAccess(ticketPublicId, session);
      if (!access.ok) {
        reply(refusal(access.code || "forbidden"));
        return;
      }

      removeSupportSubscription(socket.id);
      var sub = {
        uid: access.uid,
        role: access.role,
        isAdmin: !!access.isAdmin,
        ticketId: access.ticketId,
        publicId: access.publicId,
        lastMessageId: toInt(
          payload &&
            (payload.last_message_id != null
              ? payload.last_message_id
              : payload.lastMessageId),
          0,
          0,
        ),
        lastStatusId: toInt(
          payload &&
            (payload.last_status_id != null
              ? payload.last_status_id
              : payload.lastStatusId),
          0,
          0,
        ),
        lastEditAt: normalizeSupportDateTime(
          payload &&
            (payload.last_edit_at != null
              ? payload.last_edit_at
              : payload.lastEditAt),
        ),
        lastPresenceTouchAt: 0,
      };

      supportSubscriptions.set(socket.id, sub);
      if (!sub.isAdmin) {
        await supportPresenceTouch(sub.uid, sub.ticketId);
        sub.lastPresenceTouchAt = Date.now();
      }

      await pollSupportSubscription(socket, sub);
      reply({ ok: true });
    } catch (_) {
      removeSupportSubscription(socket.id);
      reply(refusal("server_error"));
    }
  });

  on(socket, "support:unsubscribe", function (_payload, ack) {
    var reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket, "support:unsubscribe", reply)) return;
    removeSupportSubscription(socket.id);
    reply({ ok: true });
  });

  on(socket, "host:subjects:list", async function (_payload, ack) {
    var reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket, "host:subjects:list", reply)) return;

    if (!session.authenticated) {
      reply(refusal("sign_in_required"));
      return;
    }

    try {
      var subjects = await getSubjectsForHost(session.uid);
      reply({ ok: true, subjects: subjects, mathWidened: MATH_WIDENED });
    } catch (err) {
      reply(refusal("server_error"));
    }
  });

  on(socket, "room:invite:create", function (_payload, ack) {
    var reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket, "room:invite:create", reply)) return;

    var info = ensureSocketInRoom(socket, "host");
    if (!info) {
      reply(refusal("host_only"));
      return;
    }

    var room = info.room;
    if (room.status === "finished") {
      reply(refusal("room_finished"));
      return;
    }
    if (room.status !== "waiting" && room.status !== "ready") {
      reply(refusal("invite_closed"));
      return;
    }

    var guest = room.players.guest;
    if (
      guest &&
      guest.connected &&
      guest.identityId &&
      guest.identityId !== identityId
    ) {
      reply(refusal("room_full"));
      return;
    }

    var invite = createInviteTokenForRoom(room.code);
    reply({
      ok: true,
      token: invite.token,
      code: room.code,
      expiresAt: invite.expiresAt,
      ttlSec: Math.max(
        0,
        Math.ceil((Number(invite.expiresAt || 0) - Date.now()) / 1000),
      ),
      oneTime: !!invite.oneTime,
    });
  });

  on(socket, "room:resolve", function (payload, ack) {
    var reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket, "room:resolve", reply)) return;

    var code = textOf(payload && payload.code)
      .replace(/[^0-9]/g, "")
      .slice(0, 6);
    if (!code || code.length !== 6) {
      reply(refusal("room_code_invalid"));
      return;
    }

    var room = liveRoomByCode(code);
    if (!room) {
      reply(refusal("room_not_found"));
      return;
    }

    var ownSeat = ownSeatOf(room, session, identityId);
    var reason = ownSeat ? "" : kickedFrom(room, session, identityId) ? "kicked" : entryRefusal(room, identityId);
    if (reason) {
      reply(refusal(reason));
      return;
    }

    reply(roomOffer(room, ownSeat));
  });

  on(socket, "invite:resolve", function (payload, ack) {
    var reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket, "invite:resolve", reply)) return;

    var token = sanitizeInviteToken(payload && payload.token);
    var record = getActiveInviteRecord(token);
    if (!record) {
      reply(refusal("invite_invalid"));
      return;
    }

    var room = liveRoomByCode(record.roomCode);
    if (!room) {
      removeInviteToken(token);
      reply(refusal("invite_invalid"));
      return;
    }

    var ownSeat = ownSeatOf(room, session, identityId);
    if (!ownSeat) {
      if (room.status === "finished") {
        removeInviteToken(token);
        reply(refusal("invite_invalid"));
        return;
      }
      var reason = kickedFrom(room, session, identityId) ? "kicked" : entryRefusal(room, identityId);
      if (reason) {
        reply(refusal(reason === "match_in_progress" ? "invite_closed" : reason));
        return;
      }
    }

    reply(
      Object.assign(roomOffer(room, ownSeat), {
        token: token,
        expiresAt: record.expiresAt,
        oneTime: !!record.oneTime,
      }),
    );
  });

  on(socket, "room:return", function (payload, ack) {
    var reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket, "room:return", reply)) return;

    var code = sanitizeRoomCode(payload && payload.code);
    if (!code || code.length !== 6) {
      reply(refusal("room_code_invalid"));
      return;
    }

    var room = liveRoomByCode(code);
    if (!room) {
      reply(refusal("room_not_found"));
      return;
    }

    var side = ownSeatOf(room, session, identityId);
    if (!side) {
      reply(refusal(kickedFrom(room, session, identityId) ? "kicked" : entryRefusal(room, identityId) || "not_in_room"));
      return;
    }

    var presence = socketPresence.get(socket.id);
    if (presence && (presence.roomCode !== code || presence.side !== side)) {
      refuseSocketInRoom(socket, reply);
      return;
    }
    var open = openRoomOf(identityId);
    if (open && open !== room) {
      reply(alreadyInRoom(open));
      return;
    }

    socket.data.roomCodeHint = code;
    takeSeat(socket, room, side, identityId);
    reply({ ok: true, code: room.code, youSide: side, state: makeState(room, false, side) });
  });

  on(socket, "room:watch:create", function (_payload, ack) {
    var reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket, "room:watch:create", reply)) return;

    var info = ensureSocketInRoom(socket);
    if (!info) {
      reply(refusal("not_in_room"));
      return;
    }
    if (info.side !== "host" && info.side !== "guest") {
      reply(refusal("players_only"));
      return;
    }

    var room = info.room;
    if (room.status !== "active" && room.status !== "paused") {
      reply(refusal("match_not_active"));
      return;
    }

    var watch = createWatchTokenForRoom(room.code);
    reply({
      ok: true,
      token: watch.token,
      code: room.code,
      expiresAt: watch.expiresAt,
      ttlSec: Math.max(
        0,
        Math.ceil((Number(watch.expiresAt || 0) - Date.now()) / 1000),
      ),
    });
  });

  on(socket, "watch:resolve", function (payload, ack) {
    var reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket, "watch:resolve", reply)) return;

    var token = sanitizeWatchToken(payload && payload.token);
    var record = getActiveWatchRecord(token);
    if (!record) {
      reply(refusal("watch_invalid"));
      return;
    }

    var room = rooms.get(record.roomCode);
    if (!room) {
      removeWatchToken(token);
      reply(refusal("room_not_found"));
      return;
    }
    if (room.status === "finished") {
      removeWatchToken(token);
      reply(refusal("watch_ended"));
      return;
    }

    reply({
      ok: true,
      token: token,
      code: room.code,
      status: room.status,
      subjectName: shownSubjectName(room),
      expiresAt: record.expiresAt,
    });
  });

  on(socket, "room:watch:join", function (payload, ack) {
    var reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket, "room:watch:join", reply)) return;

    var token = sanitizeWatchToken(payload && payload.token);
    var record = getActiveWatchRecord(token);
    if (!record) {
      reply(refusal("watch_invalid"));
      return;
    }

    var room = rooms.get(record.roomCode);
    if (!room) {
      removeWatchToken(token);
      reply(refusal("room_not_found"));
      return;
    }
    if (room.status === "finished") {
      removeWatchToken(token);
      reply(refusal("watch_ended"));
      return;
    }

    // Defence in depth (first layer): a player of this room must never enter it
    // as a spectator. The spectator feed still shows the opponent's question
    // text and live correctness, which is a smaller but real edge. This check
    // only catches a signed-in second session; a logged-out one looks like any
    // other viewer, which is why the live feed is index-free regardless (second
    // layer: maskLiveSpectatorEntry).
    if (resolveReconnectSideBySession(room, session, identityId)) {
      reply(refusal("watch_own_match"));
      return;
    }

    if (kickedFrom(room, session, identityId)) {
      reply(refusal("kicked"));
      return;
    }

    var existingPresence = socketPresence.get(socket.id);
    if (existingPresence) {
      var sameSpectator =
        existingPresence.side === "spectator" &&
        existingPresence.roomCode === room.code;
      if (!sameSpectator) {
        refuseSocketInRoom(socket, reply);
        return;
      }
      reply({
        ok: true,
        code: room.code,
        youSide: "spectator",
        state: makeState(room, true),
      });
      return;
    }

    if (!attachSocketAsSpectator(socket, room)) {
      reply(refusal("watch_own_match"));
      return;
    }
    emitRoomState(room);
    emitVoicePresence(room);

    reply({
      ok: true,
      code: room.code,
      youSide: "spectator",
      state: makeState(room, true),
    });
  });

  // Registered whatever the flag says: with the Node half off and the Laravel
  // half on, an unregistered handler never acks and the section holds its
  // loading block forever. lobbyAccessError() resolves the flag before any
  // directory work, so an off server costs one refusal and no listing.
  on(socket, "lobby:subscribe", function (payload, ack) {
    var reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket, "lobby:subscribe", reply)) return;

    var denied = lobbyAccessError(socket);
    if (denied) {
      reply(refusal(denied));
      return;
    }

    var filters = normalizeLobbyFilters(payload);
    filters.cursor = "";
    socket.join(LOBBY_CHANNEL);

    var page = readLobbyPage(filters);
    reply({
      ok: true,
      rooms: page.rooms,
      cursor: page.cursor,
      total: page.total,
    });
  });

  on(socket, "lobby:unsubscribe", function (_payload, ack) {
    var reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket, "lobby:unsubscribe", reply)) return;

    try {
      socket.leave(LOBBY_CHANNEL);
    } catch (_) {
      // ignore
    }
    reply({ ok: true });
  });

  on(socket, "lobby:page", function (payload, ack) {
    var reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket, "lobby:page", reply)) return;

    var denied = lobbyAccessError(socket);
    if (denied) {
      reply(refusal(denied));
      return;
    }

    var page = readLobbyPage(normalizeLobbyFilters(payload));
    reply({
      ok: true,
      rooms: page.rooms,
      cursor: page.cursor,
      total: page.total,
    });
  });

  on(socket, "room:create", async function (payload, ack) {
    var reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket, "room:create", reply)) return;

    var requestId = readRequestId(payload);
    var key = identityId + "\n" + requestId;
    while (requestId && pendingCreates.has(key)) await pendingCreates.get(key);

    var made = requestId ? roomMadeBy(identityId, requestId) : null;
    if (made) {
      recoverCreatedRoom(made, reply);
      return;
    }
    if (!requestId) {
      await createRoom(payload, reply);
      return;
    }

    var done;
    pendingCreates.set(key, new Promise(function (resolve) {
      done = resolve;
    }));
    try {
      await createRoom(payload, reply);
    } finally {
      pendingCreates.delete(key);
      done();
    }
  });

  function recoverCreatedRoom(room, reply) {
    if (!socket.connected) return;
    if (refuseSpectator(socket, reply)) return;
    var presence = socketPresence.get(socket.id);
    if (presence && (presence.roomCode !== room.code || presence.side !== "host")) {
      refuseSocketInRoom(socket, reply);
      return;
    }
    var open = openRoomOf(identityId);
    if (open && open !== room) {
      reply(alreadyInRoom(open));
      return;
    }
    socket.data.roomCodeHint = room.code;
    takeSeat(socket, room, "host", identityId);
    reply({
      ok: true,
      code: room.code,
      youSide: "host",
      visibility: room.visibility,
      visibilityNotice: "",
      recovered: true,
      state: makeState(room, false, "host"),
    });
  }

  async function createRoom(payload, reply) {
    if (!session.authenticated) {
      reply(refusal("sign_in_required"));
      return;
    }

    var blocked = blockedByOwnRoom(socket, identityId, null, payload);
    if (blocked) {
      reply(blocked);
      return;
    }

    var createMode = normalizeRoomMode(payload && payload.mode);
    var visibility = normalizeRoomVisibility(payload && payload.visibility);
    var visibilityNotice = "";
    var roomLanguage = normalizeContentLanguage(payload && payload.language);
    var subjectId = toInt(payload && payload.subjectId, 0, 0);
    var timeLimitSec = readTimeLimit(payload && payload.timeLimitSec);

    var named = readPlayerName(payload && payload.teamName);
    if (named.refusal) {
      reply(refusal(named.refusal));
      return;
    }

    if (isRoomCreationLimited(socket, session.uid, identityId)) {
      reply(refusal("rate_limited"));
      return;
    }

    var opponentType = normalizeOpponentType(payload && payload.opponentType);

    if (visibility === "public") {
      // The flag is resolved before any directory work, never after.
      if (!cfg.publicRoomsEnabled) {
        visibility = "private";
        visibilityNotice =
          "Ochiq roomlar hozircha yoqilmagan, room yopiq yaratildi.";
      } else if (opponentType === "bot") {
        // A bot fills the guest seat at creation, so a bot room can never be
        // waiting for the opponent a public room advertises.
        reply(refusal("public_bot"));
        return;
      } else if (lobby.isFull(lobbyDirectory)) {
        visibility = "private";
        visibilityNotice =
          "Ochiq roomlar ro'yxati to'lgan, room yopiq yaratildi.";
      }
    }

    var botConfig = null;
    var botName = "";
    if (opponentType === "bot") {
      botConfig = buildBotConfig(payload && payload.bot);
      botName = readPlayerName(payload && payload.bot ? payload.bot.name : "").name || "Bot";
    }

    try {
      var subject = null;
      var questionBank = [];
      var mathConfig = null;

      if (createMode === "math") {
        var mathPayload =
          payload && payload.math && typeof payload.math === "object"
            ? payload.math
            : {};
        var operations = normalizeMathOperations(mathPayload.operations);
        if (!operations.length) {
          operations = ["+"];
        }
        var difficulty = normalizeMathDifficulty(mathPayload.difficulty);
        var questionCount = getMathQuestionCountByTime(timeLimitSec);

        questionBank = buildMathQuestionBank(
          questionCount,
          operations,
          difficulty,
        );
        mathConfig = {
          operations: operations.slice(),
          difficulty: difficulty,
        };
        subject = {
          id: 0,
          name: buildMathSubjectName(operations, difficulty),
        };
      } else {
        if (subjectId <= 0) {
          reply(refusal("set_required"));
          return;
        }

        var bundle = await getSubjectWithQuestions(
          session.uid,
          subjectId,
          visibility === "public",
        );
        if (!bundle.ok) {
          reply(bundle);
          return;
        }

        questionBank = bundle.questions;
        subject = {
          id: bundle.subject.id,
          name: bundle.subject.name,
          language: normalizeContentLanguage(bundle.subject.language),
        };
        roomLanguage =
          normalizeContentLanguage(bundle.subject.language) || roomLanguage;
      }

      // Shared bank: both sides get the SAME questions, each in its own
      // independently shuffled order (see lib/question-queue.cjs).
      var queues = splitQuestionQueues(questionBank, shuffleInPlace);
      if (!queues.hostQueue.length || !queues.guestQueue.length) {
        reply(refusal("set_too_small"));
        return;
      }

      var reserved = await reserveRoomCode();
      if (!reserved) {
        reply(refusal("server_error"));
        return;
      }
      reservedCodes.delete(reserved.code);

      if (!socket.connected) {
        reply(refusal("server_error"));
        return;
      }
      var stillBlocked = blockedByOwnRoom(socket, identityId, null, payload);
      if (stillBlocked) {
        reply(stillBlocked);
        return;
      }

      var code = reserved.code;
      var createdAt = Date.now();
      var waitTimeoutSec =
        visibility === "public"
          ? cfg.publicWaitTimeoutSeconds
          : cfg.roomWaitTimeoutSeconds;
      var room = {
        code: code,
        liveMark: newMark(),
        questionBank: questionBank,
        createdAt: createdAt,
        guestJoinedAt: 0,
        lastActivityAt: createdAt,
        waitDeadlineAt: createdAt + waitTimeoutSec * 1000,
        startedAt: 0,
        pausedAt: 0,
        codeUnchecked: reserved.unchecked,
        codeForeign: false,
        rematch: null,
        rematchDeclined: false,
        ending: null,
        cleanupDue: false,
        requestId: readRequestId(payload),
        requestedBy: identityId,
        waitRenewed: false,
        kicked: new Set(),
        asking: false,
        endedAt: 0,
        timers: {},
        match: null,
        phase: null,
        startsAt: null,
        endsAt: null,
        leftMs: timeLimitSec > 0 ? timeLimitSec * 1000 : null,
        deciding: false,
        tiebreakOpen: false,
        endedByClock: false,
        completedMatchCount: 0,
        spectators: new Set(),
        spectatorQuestion: createEmptySpectatorQuestions(),
        status: "waiting",
        winner: "",
        finishReason: "",
        mode: createMode,
        visibility: visibility,
        language: roomLanguage,
        bot: botConfig,
        mathConfig: mathConfig,
        subject: {
          id: subject.id,
          name: subject.name,
          language: subject.language || "",
        },
        timeLimitSec: timeLimitSec,
        remainingSec: timeLimitSec,
        rope: {
          position: 0,
          limit: ROPE_LIMIT,
        },
        players: {
          host: {
            side: "host",
            name: named.name,
            userId: toInt(session.uid, 0, 0),
            identityId: identityId,
            socketId: "",
            connected: true,
            disconnectedAt: 0,
            ready: true,
            voiceEnabled: false,
            questionQueue: queues.hostQueue,
            ...freshMatchSeat(),
          },
          guest: botConfig
            ? {
                // Virtual bot guest: occupies the guest slot and is marked
                // connected + ready at creation so the host is never blocked
                // waiting for a real second player. It has no socket, so all
                // emitToSide(guest, ...) calls are no-ops by design.
                side: "guest",
                name: botName,
                userId: 0,
                identityId: "bot:" + code,
                socketId: "",
                connected: true,
                disconnectedAt: 0,
                ready: true,
                isBot: true,
                botWrongStreak: 0,
                voiceEnabled: false,
                questionQueue: queues.guestQueue,
                ...freshMatchSeat(),
              }
            : {
                side: "guest",
                name: "Foydalanuvchi",
                userId: 0,
                identityId: "",
                socketId: "",
                connected: false,
                disconnectedAt: 0,
                ready: false,
                isBot: false,
                botWrongStreak: 0,
                voiceEnabled: false,
                questionQueue: queues.guestQueue,
                ...freshMatchSeat(),
              },
        },
      };

      leaveOtherRooms(socket, identityId, null);
      rooms.set(code, room);
      attachSocketToRoomSide(socket, room, "host", identityId);
      updateWaitingStatus(room);
      room.lastActivityAt = Date.now();

      if (room.visibility === "public") {
        var published = publishLobbyEntry(room);
        if (!published.ok) {
          room.visibility = "private";
          room.waitDeadlineAt =
            room.createdAt + cfg.roomWaitTimeoutSeconds * 1000;
          visibilityNotice =
            published.reason === "full"
              ? "Ochiq roomlar ro'yxati to'lgan, room yopiq yaratildi."
              : "Room ro'yxatga qo'shilmadi, room yopiq yaratildi.";
        }
      }

      if (botConfig) {
        beginMatch(room, "start");
      }
      persistRoomSnapshot(room).catch(function (err) {
        logServerError("persist-room-created", err);
      });
      if (!botConfig) {
        emitRoomState(room);
      }
      emitVoicePresence(room);

      reply({
        ok: true,
        code: code,
        youSide: "host",
        visibility: room.visibility,
        visibilityNotice: visibilityNotice,
        state: makeState(room, false, "host"),
      });
    } catch (err) {
      logServerError("room:create", err);
      reply(refusal("server_error"));
    }
  }

  on(socket, "room:join", function (payload, ack) {
    var reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket, "room:join", reply)) return;
    var code = sanitizeRoomCode(payload && payload.code);
    var named = readPlayerName(payload && payload.teamName);
    if (named.refusal) {
      reply(refusal(named.refusal));
      return;
    }

    if (!code || code.length !== 6) {
      reply(refusal("room_code_invalid"));
      return;
    }

    var room = liveRoomByCode(code);
    if (!room) {
      reply(refusal("room_not_found"));
      return;
    }

    if (room.status === "finished") {
      reply(refusal("room_finished"));
      return;
    }

    if (kickedFrom(room, session, identityId)) {
      reply(refusal("kicked"));
      return;
    }

    var blocked = blockedByOwnRoom(socket, identityId, room, payload);
    if (blocked) {
      reply(blocked);
      return;
    }

    var guest = room.players.guest;
    var shouldEmitGuestJoined =
      !guest.identityId || guest.identityId !== identityId;
    if (
      (room.status === "active" || room.status === "paused") &&
      guest.identityId &&
      (guest.identityId !== identityId || guest.left)
    ) {
      reply(refusal("match_in_progress"));
      return;
    }

    if (guest.identityId && guest.identityId !== identityId) {
      reply(refusal("room_full"));
      return;
    }

    if (isRoomPublic(room) && !session.authenticated) {
      reply(refusal("sign_in_required"));
      return;
    }

    if (holdsHostSeat(room, session)) {
      reply(refusal("same_account"));
      return;
    }

    // Before the ack: the window in which two clients both see a room that is
    // already filled closes at the earliest point the join is certain.
    leaveOtherRooms(socket, identityId, room);
    delistRoom(room);

    guest.name = named.name;
    guest.userId = toInt(session.uid, 0, 0);
    if (!room.guestJoinedAt) {
      room.guestJoinedAt = Date.now();
    }
    var readyWanted = true;
    if (payload && Object.prototype.hasOwnProperty.call(payload, "ready")) {
      readyWanted = !!payload.ready;
    }
    guest.ready = readyWanted;
    guest.voiceEnabled = false;

    attachSocketToRoomSide(socket, room, "guest", identityId);
    renewWait(room);
    updateWaitingStatus(room);
    room.lastActivityAt = Date.now();
    persistRoomSnapshot(room).catch(function (err) {
      logServerError("persist-room-joined", err);
    });
    emitRoomState(room);
    emitVoicePresence(room);
    if (shouldEmitGuestJoined) {
      emitRoomEvent(room.code, "room:guest:joined", {
        code: room.code,
        guestName: guest.name,
        joinedAt: Date.now(),
      });
    }

    reply({
      ok: true,
      code: room.code,
      youSide: "guest",
      state: makeState(room, false, "guest"),
    });
  });

  on(socket, "room:joinByInvite", function (payload, ack) {
    var reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket, "room:joinByInvite", reply)) return;

    var token = sanitizeInviteToken(payload && payload.token);
    var record = getActiveInviteRecord(token);
    if (!record) {
      reply(refusal("invite_invalid"));
      return;
    }

    var room = liveRoomByCode(record.roomCode);
    if (!room || room.status === "finished") {
      removeInviteToken(token);
      reply(refusal("invite_invalid"));
      return;
    }
    if (room.status !== "waiting" && room.status !== "ready") {
      reply(refusal("invite_closed"));
      return;
    }

    if (kickedFrom(room, session, identityId)) {
      reply(refusal("kicked"));
      return;
    }
    var blocked = blockedByOwnRoom(socket, identityId, room, payload);
    if (blocked) {
      reply(blocked);
      return;
    }

    var guest = room.players.guest;
    var shouldEmitGuestJoined =
      !guest.identityId || guest.identityId !== identityId;
    if (
      (room.status === "active" || room.status === "paused") &&
      guest.identityId &&
      (guest.identityId !== identityId || guest.left)
    ) {
      reply(refusal("match_in_progress"));
      return;
    }
    if (guest.identityId && guest.identityId !== identityId) {
      reply(refusal("room_full"));
      return;
    }

    var named = readPlayerName(payload && payload.teamName);
    if (named.refusal) {
      reply(refusal(named.refusal));
      return;
    }
    var readyWanted = true;
    if (payload && Object.prototype.hasOwnProperty.call(payload, "ready")) {
      readyWanted = !!payload.ready;
    }

    if (isRoomPublic(room) && !session.authenticated) {
      reply(refusal("sign_in_required"));
      return;
    }

    if (holdsHostSeat(room, session)) {
      reply(refusal("same_account"));
      return;
    }

    leaveOtherRooms(socket, identityId, room);
    delistRoom(room);

    guest.name = named.name;
    guest.userId = toInt(session.uid, 0, 0);
    if (!room.guestJoinedAt) {
      room.guestJoinedAt = Date.now();
    }
    guest.ready = readyWanted;
    guest.voiceEnabled = false;

    attachSocketToRoomSide(socket, room, "guest", identityId);
    renewWait(room);
    updateWaitingStatus(room);
    room.lastActivityAt = Date.now();
    persistRoomSnapshot(room).catch(function (err) {
      logServerError("persist-room-invite-joined", err);
    });
    emitRoomState(room);
    emitVoicePresence(room);
    if (shouldEmitGuestJoined) {
      emitRoomEvent(room.code, "room:guest:joined", {
        code: room.code,
        guestName: guest.name,
        joinedAt: Date.now(),
      });
    }
    markInviteTokenUsed(token, identityId);

    reply({
      ok: true,
      code: room.code,
      youSide: "guest",
      state: makeState(room, false, "guest"),
    });
  });

  on(socket, "room:sync", function (_payload, ack) {
    var reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket, "room:sync", reply)) return;

    var info = ensureSocketInRoom(socket);
    if (!info) {
      reply({ ...refusal("not_in_room"), serverNow: Date.now() });
      return;
    }

    emitSnapshotToSocket(socket.id, info.room, info.side);
    reply({
      ok: true,
      side: info.side,
      code: info.room.code,
      state: makeState(info.room, info.side === "spectator", info.side),
      serverNow: Date.now(),
    });
  });

  on(socket, "room:ready", function (payload, ack) {
    var reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket, "room:ready", reply)) return;
    var info = ensureSocketInRoom(socket, "guest");

    if (!info) {
      reply(refusal("not_in_room"));
      return;
    }

    var room = info.room;
    if (
      room.status === "active" ||
      room.status === "paused" ||
      room.status === "finished"
    ) {
      reply(refusal(room.status === "finished" ? "room_finished" : "match_in_progress"));
      return;
    }

    room.players.guest.ready = !!(payload && payload.ready);
    updateWaitingStatus(room);
    delistRoom(room);
    emitRoomState(room);

    reply({ ok: true, state: makeState(room) });
  });

  on(socket, "room:kick", function (_payload, ack) {
    var reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket, "room:kick", reply)) return;

    var info = ensureSocketInRoom(socket, "host");
    if (!info) {
      reply(refusal("host_only"));
      return;
    }

    var room = info.room;
    if (!isPreStartRoomStatus(room.status)) {
      reply(refusal(room.status === "finished" ? "room_finished" : "match_in_progress"));
      return;
    }

    var guest = room.players.guest;
    if (!guest.identityId || guest.isBot) {
      reply(refusal("guest_left"));
      return;
    }

    kickKeys(guest.userId, guest.identityId).forEach(function (key) {
      room.kicked.add(key);
    });
    var guestSocket = io.sockets.sockets.get(guest.socketId);
    if (guestSocket) {
      socketPresence.delete(guest.socketId);
      emitSocketEvent(guest.socketId, "room:closed", { code: "kicked" });
      guestSocket.data.roomCodeHint = "";
      guestSocket.leave(room.code);
    }
    clearRoomWatchTokens(room.code);
    sendAwayKickedViewers(room);
    clearGuestSeat(room);
    updateWaitingStatus(room);
    syncLobbyEntry(room);
    emitRoomState(room);
    emitVoicePresence(room);
    reply({ ok: true });
  });

  on(socket, "room:start", function (_payload, ack) {
    var reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket, "room:start", reply)) return;
    var info = ensureHostSocketInRoom(socket);

    if (!info) {
      reply(refusal("host_only"));
      return;
    }

    var room = info.room;

    if (isWaitOver(room, Date.now())) {
      closeRoomByWaitTimeout(room);
      reply(refusal("room_not_found"));
      return;
    }
    if (room.asking || room.status === "active") {
      reply(refusal("match_in_progress"));
      return;
    }

    if (room.status === "paused") {
      reply(refusal("match_paused"));
      return;
    }

    if (room.status === "finished") {
      reply(refusal("room_finished"));
      return;
    }

    if (
      !room.players.guest.identityId ||
      !room.players.guest.connected ||
      !room.players.guest.ready
    ) {
      reply(refusal("guest_not_ready"));
      return;
    }

    var sockets = seatSockets(room);
    room.asking = true;
    askAlive(room, ["host", "guest"], function (silent, asked) {
      room.asking = false;
      if (rooms.get(room.code) !== room || isWaitOver(room, Date.now())) {
        liveRoomByCode(room.code);
        reply(refusal("room_not_found"));
        return;
      }
      if (silent.length) {
        dropSilent(asked, silent);
        reply(refusal("opponent_offline"));
        return;
      }
      if (room.status !== "ready" || sockets !== seatSockets(room)) {
        reply(refusal("guest_not_ready"));
        return;
      }

      delistRoom(room);
      beginMatch(room, "start");
      persistRoomSnapshot(room).catch(function (err) {
        logServerError("persist-room-started", err);
      });
      reply({ ok: true, state: makeState(room, false, "host") });
    });
  });
  function onRematch(event, act) {
    on(socket, event, function (_payload, ack) {
      var reply = typeof ack === "function" ? ack : function () {};
      if (hitRateLimit(socket, event, reply)) return;
      var info = ensureSocketInRoom(socket);
      if (!info) {
        reply(refusal("not_in_room"));
        return;
      }
      if (info.side !== "host" && info.side !== "guest") {
        reply(refusal("players_only"));
        return;
      }

      var room = info.room;
      if (room.status === "active" || room.status === "paused" || room.asking) {
        reply(refusal("match_in_progress"));
        return;
      }
      if (room.status !== "finished") {
        reply(refusal("match_not_finished"));
        return;
      }
      if (room.rematch && Date.now() >= room.rematch.expiresAt) {
        closeRematch(room, "expired", room.rematch.offeredBy);
      }
      act(room, info.side, reply);
    });
  }

  onRematch("room:rematch:offer", function (room, side, reply) {
    if (!room.rematch) {
      offerRematch(room, side, reply);
    } else if (room.rematch.offeredBy === side) {
      reply({ ok: true, state: makeState(room, false, side) });
    } else {
      startRematch(room, side, reply);
    }
  });

  onRematch("room:rematch:accept", function (room, side, reply) {
    if (!room.rematch || room.rematch.offeredBy === side) {
      reply(refusal(room.rematchDeclined ? "rematch_declined" : "rematch_expired"));
      return;
    }
    startRematch(room, side, reply);
  });

  onRematch("room:rematch:decline", function (room, side, reply) {
    if (!room.rematch) {
      reply(refusal("rematch_expired"));
      return;
    }
    room.rematchDeclined = true;
    reply({ ok: true });
    closeRematch(room, "declined", side);
  });

  on(socket, "voice:toggle", function (payload, ack) {
    var reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket, "voice:toggle", reply)) return;
    var info = ensureSocketInRoom(socket);

    if (!info || (info.side !== "host" && info.side !== "guest")) {
      reply(refusal("players_only"));
      return;
    }

    var room = info.room;
    var side = info.side;

    if (isRoomPublic(room)) {
      reply(refusal("voice_disabled_public"));
      return;
    }

    if (!isVoiceAllowed(room)) {
      reply(refusal("voice_sign_in"));
      return;
    }

    var enabled = !!(payload && payload.enabled);
    var player = room.players[side];
    if (!player) {
      reply(refusal("not_in_room"));
      return;
    }

    if (!player.connected) {
      enabled = false;
    }

    setPlayerVoiceEnabled(room, side, enabled);
    emitRoomState(room);
    emitVoicePresence(room);

    var opponentSide = side === "host" ? "guest" : "host";
    var opponent = room.players[opponentSide];
    if (enabled && opponent && opponent.connected && opponent.voiceEnabled) {
      emitRoomEvent(room.code, "voice:ready", { initiator: "host" });
    }

    reply({ ok: true, enabled: enabled });
  });

  on(socket, "voice:signal", function (payload, ack) {
    var reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket, "voice:signal", reply)) return;
    var info = ensureSocketInRoom(socket);

    if (!info || (info.side !== "host" && info.side !== "guest")) {
      reply(refusal("players_only"));
      return;
    }

    var room = info.room;
    var side = info.side;

    if (isRoomPublic(room)) {
      reply(refusal("voice_disabled_public"));
      return;
    }

    if (!isVoiceAllowed(room)) {
      reply(refusal("voice_sign_in"));
      return;
    }

    var player = room.players[side];
    if (!player || !player.voiceEnabled) {
      reply(refusal("voice_off"));
      return;
    }

    var opponentSide = side === "host" ? "guest" : "host";
    var opponent = room.players[opponentSide];
    if (
      !opponent ||
      !opponent.connected ||
      !opponent.voiceEnabled ||
      !opponent.socketId
    ) {
      reply(refusal("voice_peer_off"));
      return;
    }

    var data =
      payload && payload.data && typeof payload.data === "object"
        ? payload.data
        : {};
    var outbound = {};

    if (data.description && typeof data.description === "object") {
      var descType = textOf(data.description.type).toLowerCase();
      var descSdp = textOf(data.description.sdp);
      if (
        (descType === "offer" || descType === "answer") &&
        descSdp &&
        descSdp.length <= 16000
      ) {
        outbound.description = {
          type: descType,
          sdp: descSdp,
        };
      }
    }

    if (data.candidate && typeof data.candidate === "object") {
      var candValue = textOf(data.candidate.candidate);
      if (candValue && candValue.length <= 4000) {
        outbound.candidate = {
          candidate: candValue,
          sdpMid: textOf(data.candidate.sdpMid).slice(0, 120),
          sdpMLineIndex: toInt(data.candidate.sdpMLineIndex, 0, 0, 1000),
        };
      }
    }

    if (!outbound.description && !outbound.candidate) {
      reply(refusal("voice_invalid"));
      return;
    }

    emitToSide(room, opponentSide, "voice:signal", {
      from: side,
      data: outbound,
    });
    reply({ ok: true });
  });

  on(socket, "game:answer", function (payload, ack) {
    var reply = typeof ack === "function" ? ack : function () {};
    if (hitAnswerLimit(socket, reply)) return;
    var info = ensureSocketInRoom(socket);

    if (!info) {
      reply(refusal("not_in_room"));
      return;
    }

    if (info.side !== "host" && info.side !== "guest") {
      reply(refusal("players_only"));
      return;
    }

    var room = info.room;
    var side = info.side;
    var player = room.players[side];

    if (!room.match || textOf(payload && payload.matchId) !== room.match.id) {
      reply(refusal("match_mismatch"));
      return;
    }

    var actionId = textOf(payload && payload.actionId).slice(0, 64);
    if (actionId && actionId === player.lastActionId) {
      reply({ ok: true, duplicate: true });
      return;
    }

    if (room.status === "paused") {
      reply(refusal("match_paused"));
      return;
    }

    if (room.status !== "active" || isQuestionHidden(room)) {
      reply(refusal(room.status === "finished" && room.endedByClock ? "time_over" : "match_not_active"));
      return;
    }

    var now = Date.now();
    if (!clock.isInTime(room.endsAt, now)) {
      reply(refusal("time_over"));
      return;
    }

    if (player.nextAt && now < player.nextAt) {
      reply(refusal("answer_too_early", { nextAt: player.nextAt }));
      return;
    }

    if (!player.currentQuestion) {
      reply(refusal("question_none"));
      return;
    }

    var seq = toInt(payload && payload.seq, 0, 0);
    var optionIndex = toInt(payload && payload.optionIndex, -1, -1, 10);

    if (seq !== player.currentQuestion.seq) {
      reply(refusal("question_stale"));
      return;
    }

    if (player.currentQuestion.answered) {
      reply(refusal("question_answered"));
      return;
    }

    if (
      optionIndex < 0 ||
      optionIndex >= player.currentQuestion.options.length
    ) {
      reply(refusal("option_invalid"));
      return;
    }

    applyAnswer(room, side, optionIndex, actionId);
    reply({ ok: true });
    advanceAfterAnswer(room, side);
  });

  // O-92: public-room report before the directory flag may flip. The server
  // names the other seat; the client only chooses a fixed reason code.
  on(
    socket,
    "room:report",
    createRoomReportHandler({
      socket: socket,
      session: session,
      hitRateLimit: hitRateLimit,
      toInt: toInt,
      socketPresence: socketPresence,
      rooms: rooms,
      isRoomPublic: isRoomPublic,
      roomReport: roomReport,
      assertTablesReady: assertOnlineStatsTablesReady,
      dbPool: dbPool,
      logServerError: logServerError,
    }),
  );

  on(socket, "room:leave", function (_payload, ack) {
    var reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket, "room:leave", reply)) return;

    var presence = detachSocketPresence(socket.id);
    if (!presence) {
      reply({ ok: true });
      return;
    }

    var room = rooms.get(presence.roomCode);
    if (!room) {
      reply({ ok: true });
      return;
    }

    try {
      socket.leave(room.code);
    } catch (_) {
      // ignore
    }

    var side = presence.side;
    if (side === "spectator") {
      removeRoomSpectator(room, socket.id);
      emitRoomState(room);
      reply({ ok: true });
      return;
    }

    clearIdentityPresenceLink(presence.identityId, room.code, side);

    var player = room.players[side];
    if (player) {
      player.connected = false;
      player.socketId = "";
      player.disconnectedAt = Date.now();
      player.ready = false;
      player.voiceEnabled = false;
    }
    emitVoicePresence(room);

    if (room.status === "finished") {
      player.left = true;
      closeRematch(room, "left", side);
      emitRoomState(room);
      reply({ ok: true });
      return;
    }

    if (room.status === "active" || room.status === "paused") {
      var otherSide = side === "host" ? "guest" : "host";
      player.left = true;
      if (!isNeeded(room, side)) {
        emitRoomState(room);
      } else if (isOut(room, otherSide)) {
        finishAgainstOut(room);
      } else {
        finalizeGame(room, "forfeit", otherSide);
      }
      reply({ ok: true });
      return;
    }

    if (side === "guest") {
      clearGuestSeat(room);
      updateWaitingStatus(room);
      syncLobbyEntry(room);
      emitRoomState(room);
      emitVoicePresence(room);
      reply({ ok: true });
      return;
    }

    closeForHostLeaving(room);
    reply({ ok: true });
  });

  on(socket, "room:close", async function (_payload, ack) {
    var reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket, "room:close", reply)) return;
    var info = ensureSocketInRoom(socket);
    if (!info) {
      reply({ ok: true });
      return;
    }

    var room = info.room;
    if (room.status !== "finished") {
      reply(refusal("match_not_finished"));
      return;
    }

    delistRoom(room);

    var side = info.side;
    var identityId = info.presence ? info.presence.identityId : "";
    detachSocketPresence(socket.id);
    if (side === "spectator") {
      removeRoomSpectator(room, socket.id);
      try {
        socket.leave(room.code);
      } catch (_) {
        // ignore
      }
      emitRoomState(room);
      reply({ ok: true });
      return;
    }

    clearIdentityPresenceLink(identityId, room.code, side);
    try {
      socket.leave(room.code);
    } catch (_) {
      // ignore
    }

    var player = room.players[side];
    if (player) {
      player.connected = false;
      player.socketId = "";
      player.disconnectedAt = Date.now();
      player.ready = false;
      player.voiceEnabled = false;
      player.left = true;
    }

    closeRematch(room, "left", side);
    emitRoomState(room);
    emitVoicePresence(room);
    reply({ ok: true });
  });

  on(socket, "disconnect", function () {
    clearSocketEventRate(socket.id);
    removeNotificationSubscription(socket.id);
    removeSupportSubscription(socket.id);
    var presence = detachSocketPresence(socket.id);
    if (!presence) return;

    var room = rooms.get(presence.roomCode);
    if (!room) return;

    var side = presence.side;
    if (side === "spectator") {
      removeRoomSpectator(room, socket.id);
      emitRoomState(room);
      return;
    }

    var player = room.players[side];
    if (!player) return;
    if (player.socketId && player.socketId !== socket.id) {
      // Ignore stale disconnect from an older socket after session handoff.
      return;
    }

    loseSeatSocket(room, side, presence.identityId);
  });
});

setInterval(function () {
  var nowMs = Date.now();
  rooms.forEach(function (room) {
    if (isWaitOver(room, nowMs)) {
      closeRoomByWaitTimeout(room);
      return;
    }

    if (room.status === "paused") {
      settleSpentPause(room, nowMs);
      return;
    }

    if (room.status === "active") emitTick(room);
  });
}, 1000);

setInterval(function () {
  pollNotificationSubscriptions().catch(function (err) {
    logServerError("notifications-poll", err);
  });
}, 4000);

setInterval(function () {
  pollSupportSubscriptions().catch(function (err) {
    logServerError("support-poll", err);
  });
}, 1200);

setInterval(function () {
  cleanupInviteTokens();
  cleanupWatchTokens();
  cleanupIpEventRateState();
}, 15000);

async function start() {
  try {
    await enableRedisAdapter();
    await assertOnlineStatsTablesReady();
    httpServer.listen(cfg.port, cfg.host, function () {
      console.log(
        "[online-game] listening on " +
          cfg.host +
          ":" +
          cfg.port +
          " — SINGLE-INSTANCE only (room state is in-process; horizontal scaling needs shared room state or pin-affinity routing)",
      );
    });
  } catch (err) {
    logServerError("start", err);
    process.exit(1);
  }
}

let closing = false;

async function shutdown(signal) {
  if (closing) return;
  closing = true;
  giveUpAllSaving("shutdown");
  rooms.forEach(function (room) {
    emitRoomEvent(room.code, "room:closed", { code: "server_restart", redirectToMain: true });
  });
  await new Promise(function (resolve) {
    setTimeout(resolve, GOODBYE_MS);
  });
  giveUpAllSaving("shutdown");

  try {
    io.close();
  } catch (_) {
    // ignore
  }

  try {
    httpServer.close();
  } catch (_) {
    // ignore
  }

  try {
    await withinLimit(dbPool.end(), DB_ATTEMPT_MS);
  } catch (_) {
    // ignore
  }

  try {
    if (redisPub) await redisPub.quit();
  } catch (_) {
    // ignore
  }

  try {
    if (redisSub) await redisSub.quit();
  } catch (_) {
    // ignore
  }

  process.exit(0);
}

process.on("SIGINT", function () {
  shutdown("SIGINT").catch(function (err) {
    logServerError("shutdown", err);
  });
});

process.on("SIGTERM", function () {
  shutdown("SIGTERM").catch(function (err) {
    logServerError("shutdown", err);
  });
});

process.on("uncaughtException", function (err) {
  try {
    logServerError("uncaughtException", err);
    giveUpAllSaving("uncaught_exception");
  } finally {
    process.exit(1);
  }
});

process.on("unhandledRejection", function (reason) {
  logServerError("unhandledRejection", reason);
});

start();
