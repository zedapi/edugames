"use strict";

const path = require("path");
const fs = require("fs");
const crypto = require("crypto");
const http = require("http");
const dotenv = require("dotenv");
const mysql = require("mysql2/promise");
const Redis = require("ioredis");
const { Server } = require("socket.io");
const { createAdapter } = require("@socket.io/redis-adapter");
const {
  parseSignedSocketToken,
  sameSocketIdentity,
  sessionIsActive,
} = require("./lib/socket-token.cjs");
const { clientIpFromHandshake } = require("./lib/client-ip.cjs");
const {
  TOO_MANY_CONNECTIONS,
  admitSocket,
  resolveSocketsPerIdentity,
} = require("./lib/socket-cap.cjs");
const { textOf } = require("./lib/client-text.cjs");
const { createSocketHandler } = require("./lib/socket-handler.cjs");
const {
  ROOM_STATUS_MAX_LENGTH,
  persistedRoomStatus,
} = require("./lib/room-status.cjs");
const { liveRoomCount } = require("./lib/live-rooms.cjs");
const { storeQuizResult, dbConfigFromEnv } = require("./lib/quiz-result-store.cjs");
const {
  MAX_ROUNDS: PERSIST_MAX_ROUNDS,
  resultSettled,
  sweepFinishedRoom,
  unsavedFinishedRooms,
} = require("./lib/persist-retry.cjs");
const { appendDeadLetter } = require("./lib/result-dead-letter.cjs");
const {
  playableRowOptions,
  isSelectableOption,
  emptyOptionCounts,
} = require("./lib/quiz-options.cjs");
const { buildMediaImageUrl } = require("./lib/media-url.cjs");
const { mediaAssetIsUnusable } = require("./lib/media-unusable.cjs");
const { buildRoomMediaGrant } = require("./lib/socket-token.cjs");
const {
  minQuestionsFromClaim,
  hasEnoughQuestions,
} = require("./lib/quiz-minimum.cjs");
const {
  roomLifetimeDecision,
  lifetimeLimitMinutes,
  syncExpiryWarning,
  sweepLiveRoom,
  hostAwayDeadline,
  roomsToSupersede,
  HARD_CAP_MS,
} = require("./lib/quiz-room-lifetime.cjs");

const envPaths = [];
if (process.env.ONLINE_QUIZ_ENV) {
  envPaths.push(path.resolve(String(process.env.ONLINE_QUIZ_ENV)));
}
envPaths.push(path.resolve(__dirname, ".env"));
envPaths.push(path.resolve(process.cwd(), ".env"));
envPaths.push(path.resolve(process.cwd(), "realtime/.env"));

const loadedEnvPaths = [];
const loadedSet = new Set();
for (const envPath of envPaths) {
  if (!envPath || loadedSet.has(envPath)) continue;
  loadedSet.add(envPath);
  if (!fs.existsSync(envPath)) continue;
  dotenv.config({ path: envPath, override: false, quiet: true });
  loadedEnvPaths.push(envPath);
}

function toInt(value, fallback, min, max) {
  let num = parseInt(textOf(value), 10);
  if (!Number.isFinite(num)) num = fallback;
  if (typeof min === "number" && num < min) num = min;
  if (typeof max === "number" && num > max) num = max;
  return num;
}

function toTrimmed(value, fallback) {
  const text = String(value == null ? "" : value).trim();
  return text === "" ? String(fallback || "") : text;
}

function toOptionalSecret(value) {
  const text = String(value == null ? "" : value).trim();
  if (!text) return "";
  if (text.toLowerCase() === "null") return "";
  return text;
}

function parseJsonObject(value, fallback) {
  if (!value) return fallback || {};
  if (typeof value === "object" && !Array.isArray(value)) {
    return value;
  }
  try {
    const parsed = JSON.parse(String(value));
    if (parsed && typeof parsed === "object" && !Array.isArray(parsed)) {
      return parsed;
    }
  } catch (_) {}
  return fallback || {};
}

function sanitizeHexColor(value, fallback) {
  const text = textOf(value).trim();
  if (/^#[0-9a-fA-F]{6}$/.test(text)) {
    return text.toUpperCase();
  }
  return String(fallback || "#FFFFFF").toUpperCase();
}

function hexToRgb(hex) {
  const safe = sanitizeHexColor(hex, "#000000").slice(1);
  return {
    r: parseInt(safe.slice(0, 2), 16),
    g: parseInt(safe.slice(2, 4), 16),
    b: parseInt(safe.slice(4, 6), 16),
  };
}

function mixHexColors(baseHex, mixHex, ratio) {
  const base = hexToRgb(baseHex);
  const mix = hexToRgb(mixHex);
  const pct = Math.max(0, Math.min(1, Number(ratio) || 0));
  const r = Math.round(base.r + (mix.r - base.r) * pct);
  const g = Math.round(base.g + (mix.g - base.g) * pct);
  const b = Math.round(base.b + (mix.b - base.b) * pct);
  return (
    "#" +
    [r, g, b]
      .map((channel) => channel.toString(16).padStart(2, "0"))
      .join("")
      .toUpperCase()
  );
}

function luminanceOf(hex) {
  const rgb = hexToRgb(hex);
  const channels = [rgb.r, rgb.g, rgb.b].map((value) => {
    const normalized = value / 255;
    return normalized <= 0.03928
      ? normalized / 12.92
      : Math.pow((normalized + 0.055) / 1.055, 2.4);
  });
  return 0.2126 * channels[0] + 0.7152 * channels[1] + 0.0722 * channels[2];
}

function readableTextColor(backgroundHex) {
  return luminanceOf(backgroundHex) >= 0.42 ? "#111827" : "#F8FAFC";
}

const roomThemePresets = {
  yellow: {
    id: "yellow",
    background: "#F6B90A",
    accent: "#4A2A00",
    surface: "#FFF1B8",
  },
  spring: {
    id: "spring",
    background: "#A5DFC5",
    accent: "#1F4A4A",
    surface: "#FFF4F6",
  },
  ocean: {
    id: "ocean",
    background: "#118AB2",
    accent: "#E0FBFC",
    surface: "#D8F1FF",
  },
  berry: {
    id: "berry",
    background: "#C43D7C",
    accent: "#FFE7A6",
    surface: "#FFF0F7",
  },
  midnight: {
    id: "midnight",
    background: "#FF7A59",
    accent: "#1E293B",
    surface: "#FFE6DE",
  },
};

function parseCorsOrigins(raw) {
  const text = String(raw == null ? "" : raw);
  if (!text.trim()) return [];
  return text
    .split(",")
    .map((item) => item.trim())
    .filter(Boolean);
}

function buildDefaultCorsOrigins(values) {
  const inputs = Array.isArray(values) ? values : [values];
  const seen = new Set();
  const origins = [];

  const pushOrigin = (origin) => {
    if (!origin || seen.has(origin)) return;
    seen.add(origin);
    origins.push(origin);
  };

  for (const value of inputs) {
    const text = String(value == null ? "" : value).trim();
    if (!text) continue;

    try {
      const parsed = new URL(text);
      pushOrigin(parsed.origin);

      const host = String(parsed.hostname || "").toLowerCase();
      if (host !== "127.0.0.1" && host !== "localhost") {
        continue;
      }

      const protocol = parsed.protocol === "https:" ? "https://" : "http://";
      const port = parsed.port ? ":" + parsed.port : "";
      pushOrigin(protocol + "127.0.0.1" + port);
      pushOrigin(protocol + "localhost" + port);
    } catch (_) {
      // Ignore malformed fallback origins and keep explicit env overrides authoritative.
    }
  }

  return origins;
}

function parseBase64UrlJson(value) {
  const safe = String(value || "")
    .replace(/-/g, "+")
    .replace(/_/g, "/");
  const pad = safe.length % 4 === 0 ? "" : "=".repeat(4 - (safe.length % 4));
  const raw = Buffer.from(safe + pad, "base64").toString("utf8");
  return JSON.parse(raw);
}

function randomId(size) {
  return crypto.randomBytes(size).toString("hex");
}

function randomPin() {
  return String(crypto.randomInt(0, 1000000)).padStart(6, "0");
}

function shuffleCopy(list) {
  const items = Array.isArray(list) ? list.slice() : [];
  for (let i = items.length - 1; i > 0; i -= 1) {
    const j = crypto.randomInt(i + 1);
    const temp = items[i];
    items[i] = items[j];
    items[j] = temp;
  }
  return items;
}

function nowMs() {
  return Date.now();
}

function nowSec() {
  return Math.floor(nowMs() / 1000);
}

function sqlDateTime(ms) {
  if (!Number.isFinite(ms) || ms <= 0) return null;
  const d = new Date(ms);
  const two = (n) => String(n).padStart(2, "0");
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

function sanitizeNickname(value, fallback, maxLength) {
  let safe = textOf(value)
    .replace(/[<>]/g, "")
    .replace(/[\r\n\t]+/g, " ")
    .replace(/\s+/g, " ")
    .trim();
  const fallbackValue =
    fallback !== undefined && fallback !== null ? String(fallback) : "Player";
  if (!safe) safe = fallbackValue;
  if (maxLength !== false) {
    let limit = Number(maxLength || 40);
    if (!Number.isFinite(limit) || limit <= 0) limit = 40;
    if (safe.length > limit) safe = safe.slice(0, limit);
  }
  return safe;
}

const avatarCodes = new Set([
  "rocket",
  "cat",
  "fox",
  "owl",
  "robot",
  "bolt",
  "star",
  "crown",
  "brain",
  "book",
]);

function sanitizeAvatar(value) {
  const safe = textOf(value)
    .trim()
    .toLowerCase();
  if (avatarCodes.has(safe)) return safe;
  return "rocket";
}

function storagePathForMediaAsset(disk, relativePath) {
  const safeRelativePath = path
    .normalize(String(relativePath || ""))
    .replace(/^([/\\])+/, "");
  if (
    !safeRelativePath ||
    safeRelativePath === ".." ||
    safeRelativePath.startsWith(".." + path.sep)
  ) {
    return "";
  }

  const appRoot = path.resolve(__dirname, "..");
  const normalizedDisk = String(disk || "local").trim().toLowerCase();
  const diskRoot =
    normalizedDisk === "public"
      ? path.join(appRoot, "storage", "app", "public")
      : path.join(appRoot, "storage", "app");

  return path.join(diskRoot, safeRelativePath);
}

function mediaAssetFileExists(disk, relativePath) {
  const absolutePath = storagePathForMediaAsset(disk, relativePath);
  return absolutePath !== "" && fs.existsSync(absolutePath);
}

// A CDN-backed asset has no file on this host, so a file check refuses every one of them; the
// origin resolves it by uuid, which is what the room sends
function mediaAssetIsReachable(disk, relativePath, uuid) {
  // Compared strictly, as `mediaAssetIsUnusable` and `MediaAssetUrl::isCdnBacked` both do, so an
  // unexpected spelling falls to the file check rather than past it
  if (String(disk || "") === "cdn") {
    return String(uuid || "").trim() !== "";
  }

  return mediaAssetFileExists(disk, relativePath);
}

function normalizeRoomTheme(rawTheme, locale, coverUuid, mediaGrant) {
  const theme = rawTheme && typeof rawTheme === "object" ? rawTheme : {};
  const requestedPreset = textOf(theme.preset).trim().toLowerCase();
  const preset =
    roomThemePresets[requestedPreset] || roomThemePresets.yellow;
  const background =
    requestedPreset === "custom"
      ? sanitizeHexColor(theme.background_color, preset.background)
      : preset.background;
  const accent =
    requestedPreset === "custom"
      ? sanitizeHexColor(theme.accent_color, preset.accent)
      : preset.accent;
  const surface =
    requestedPreset === "custom"
      ? sanitizeHexColor(theme.surface_color, preset.surface)
      : preset.surface;
  const text = readableTextColor(background);
  const muted =
    text === "#111827"
      ? mixHexColors(text, "#FFFFFF", 0.38)
      : mixHexColors(text, "#0F172A", 0.34);
  const backgroundAlt =
    text === "#111827"
      ? mixHexColors(background, "#FFFFFF", 0.18)
      : mixHexColors(background, "#000000", 0.22);
  const panel =
    text === "#111827"
      ? mixHexColors(surface, "#FFFFFF", 0.46)
      : mixHexColors(surface, "#0B1220", 0.18);
  const coverImageUrl = buildMediaImageUrl(locale, coverUuid, mediaGrant);
  const useCoverImage =
    !!coverImageUrl &&
    (theme.use_cover_image === true ||
      textOf(theme.use_cover_image) === "1");

  return {
    preset: requestedPreset === "custom" ? "custom" : preset.id,
    backgroundColor: background,
    backgroundColorAlt: backgroundAlt,
    accentColor: accent,
    surfaceColor: surface,
    panelColor: panel,
    textColor: text,
    mutedColor: muted,
    coverImageUrl,
    useCoverImage,
  };
}

const databaseConfig = dbConfigFromEnv(process.env);

const cfg = {
  host: toTrimmed(process.env.ONLINE_QUIZ_HOST, "127.0.0.1"),
  port: toInt(process.env.ONLINE_QUIZ_PORT || process.env.PORT, 3200, 1, 65535),
  socketPath: (() => {
    let p = toTrimmed(process.env.ONLINE_QUIZ_SOCKET_PATH, "/socket.io-quiz");
    if (p.charAt(0) !== "/") p = "/" + p;
    p = p.replace(/\/+$/g, "");
    return p || "/socket.io-quiz";
  })(),
  corsOrigins: parseCorsOrigins(process.env.ONLINE_QUIZ_CORS_ORIGINS),
  tokenSecret: toTrimmed(process.env.ONLINE_QUIZ_TOKEN_SECRET, ""),
  // A grant lives at most as long as a room can: HARD_CAP_MS is the relay's own room ceiling
  mediaGrantTtlSeconds: toInt(
    process.env.ONLINE_QUIZ_MEDIA_GRANT_TTL_SECONDS,
    HARD_CAP_MS / 1000,
    300,
    HARD_CAP_MS / 1000,
  ),
  finishedRoomTtlMs: toInt(
    process.env.ONLINE_QUIZ_FINISHED_ROOM_TTL_MS,
    1000 * 60 * 20,
    60000,
  ),
  hostDisconnectGraceMs: toInt(
    process.env.ONLINE_QUIZ_HOST_DISCONNECT_GRACE_MS,
    1000 * 60,
    10000,
    600000,
  ),
  hostDisconnectGraceWithPlayersMs: toInt(
    process.env.ONLINE_QUIZ_HOST_DISCONNECT_GRACE_WITH_PLAYERS_MS,
    1000 * 180,
    10000,
    600000,
  ),
  emptyPlayersGraceMs: toInt(
    process.env.ONLINE_QUIZ_EMPTY_PLAYERS_GRACE_MS,
    8000,
    0,
    120000,
  ),
  autoAdvanceMs: toInt(
    process.env.ONLINE_QUIZ_AUTO_ADVANCE_MS,
    5000,
    2000,
    20000,
  ),
  resultRevealMs: toInt(
    process.env.ONLINE_QUIZ_RESULT_REVEAL_MS,
    3000,
    0,
    10000,
  ),
  dbPoolSize: toInt(process.env.ONLINE_QUIZ_DB_POOL, 15, 2, 80),
  dbHost: databaseConfig.host,
  dbPort: databaseConfig.port,
  dbName: databaseConfig.database,
  dbUser: databaseConfig.user,
  dbPass: databaseConfig.password,
  redisHost: toTrimmed(process.env.REDIS_HOST, "127.0.0.1"),
  redisPort: toInt(process.env.REDIS_PORT, 6379, 1, 65535),
  redisPassword: toOptionalSecret(process.env.REDIS_PASSWORD),
  redisDb: toInt(process.env.REDIS_DB, 0, 0, 15),
  redisTimeoutMs: toInt(process.env.REDIS_TIMEOUT_MS, 1500, 200, 10000),
  trustedProxyHops: toInt(process.env.ONLINE_QUIZ_TRUSTED_PROXY_HOPS, 1, 0, 10),
  maxSocketsPerIdentity: resolveSocketsPerIdentity(process.env.ONLINE_QUIZ_MAX_SOCKETS_PER_IDENTITY, 200),
  maxRoomsPerIdentity: toInt(process.env.ONLINE_QUIZ_MAX_ROOMS_PER_IDENTITY, 1, 1, 20),
  maxRooms: toInt(process.env.ONLINE_QUIZ_MAX_ROOMS, 500, 1, 20000),
  maxPlayersPerRoom: toInt(process.env.ONLINE_QUIZ_MAX_PLAYERS_PER_ROOM, 100, 2, 1000),
};

if (cfg.corsOrigins.length === 0) {
  cfg.corsOrigins = buildDefaultCorsOrigins([
    process.env.APP_URL,
    process.env.PUBLIC_APP_URL,
  ]);
}

if (!cfg.tokenSecret) {
  throw new Error("ONLINE_QUIZ_TOKEN_SECRET kiritilishi shart.");
}

if (cfg.tokenSecret === "edugames-online-default-secret") {
  throw new Error(
    "ONLINE_QUIZ token secret xavfsiz qiymatga almashtirilishi kerak.",
  );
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

const REQUIRED_ONLINE_QUIZ_TABLES = Object.freeze([
  "online_quiz_subjects",
  "online_quiz_questions",
  "online_quiz_rooms",
  "online_quiz_room_players",
  "online_quiz_answers",
  "online_quiz_room_question_stats",
  "media_assets",
  "sessions",
]);

async function assertOnlineQuizTablesReady() {
  for (const tableName of REQUIRED_ONLINE_QUIZ_TABLES) {
    try {
      await dbPool.query("SELECT 1 FROM " + tableName + " LIMIT 0");
    } catch (_) {
      throw new Error(
        'Required MySQL table "' +
          tableName +
          '" is unavailable. Check MySQL and run Laravel migrations before starting realtime server.',
      );
    }
  }
}

function verifyToken(rawToken) {
  try {
    const payload = parseSignedSocketToken(rawToken, {
      secret: cfg.tokenSecret,
      audience: "online-quiz",
      purpose: "socket-auth",
      maxTtlSeconds: 300,
    });
    if (!payload) return null;

    const uid = toInt(payload.uid, 0, 0);
    const gid = String(payload.gid || "").trim();
    const sid = String(payload.sid || "").trim();
    const username = String(payload.uname || "").trim();
    const role = String(payload.role || "guest").trim() || "guest";
    const identityId = uid > 0
      ? "u:" + uid + ":s:" + sid
      : "g:" + gid + ":" + sid.slice(0, 12);
    return {
      uid,
      gid,
      sid,
      username,
      role,
      minQuestions: minQuestionsFromClaim(payload.min_questions),
      identityId,
      exp: toInt(payload.exp, 0, 0),
    };
  } catch (_) {
    return null;
  }
}

function makeRoomCode() {
  return randomId(8);
}

function statusLabel(status) {
  switch (status) {
    case "waiting":
      return "Kutilmoqda";
    case "question":
      return "Savol aktiv";
    case "question_result":
      return "Savol natijasi";
    case "finished":
      return "Yakunlandi";
    default:
      return "Kutilmoqda";
  }
}

function computeAvgResponseMs(player) {
  if (!player || player.answerCount <= 0) return 0;
  return Math.round(player.totalResponseMs / player.answerCount);
}

function buildRanking(room) {
  const players = Array.from(room.players.values());
  players.forEach((player) => {
    player.avgResponseMs = computeAvgResponseMs(player);
  });
  players.sort((a, b) => {
    if (b.score !== a.score) return b.score - a.score;
    if (b.correctCount !== a.correctCount)
      return b.correctCount - a.correctCount;
    if (a.avgResponseMs !== b.avgResponseMs)
      return a.avgResponseMs - b.avgResponseMs;
    return a.joinedAt - b.joinedAt;
  });
  players.forEach((p, idx) => {
    p.rank = idx + 1;
  });
  return players;
}

function activePlayerCount(room) {
  if (!room) return 0;
  let count = 0;
  for (const player of room.players.values()) {
    if (player && player.connected) count += 1;
  }
  return count;
}

function answeredCountForCurrentQuestion(room) {
  if (!room || room.questionIndex < 0) return 0;
  let count = 0;
  for (const player of room.players.values()) {
    if (player && player.answers.has(room.questionIndex)) count += 1;
  }
  return count;
}

function buildQuestionStats(room) {
  if (!room || !room.currentQuestion || room.questionIndex < 0) return null;

  const counts = emptyOptionCounts(room.currentQuestion);
  let answeredCount = 0;
  let correctCount = 0;
  let incorrectCount = 0;
  let timeoutCount = 0;
  const totalPlayers = room.players.size;
  const correctOption = toInt(room.currentQuestion.correctOption, 0, 0, 3);

  for (const player of room.players.values()) {
    if (!player) continue;
    const entry = player.answers.get(room.questionIndex);
    if (!entry) {
      timeoutCount += 1;
      continue;
    }
    const selected = toInt(entry.selectedOption, -1, -1, 3);
    if (selected >= 0 && selected < counts.length) {
      counts[selected] += 1;
      answeredCount += 1;
      if (selected === correctOption) correctCount += 1;
      else incorrectCount += 1;
      continue;
    }
    timeoutCount += 1;
  }

  const denominator = answeredCount > 0 ? answeredCount : 1;
  return {
    answeredCount,
    totalPlayers,
    notAnsweredCount: timeoutCount,
    correctCount,
    incorrectCount,
    timeoutCount,
    correctRate:
      totalPlayers > 0 ? Math.round((correctCount * 100) / totalPlayers) : 0,
    options: counts.map((count, optionIndex) => ({
      optionIndex,
      count,
      percent: answeredCount > 0 ? Math.round((count * 100) / denominator) : 0,
      isCorrect: optionIndex === correctOption,
    })),
  };
}

function snapshotStandings(room) {
  return new Map(
    buildRanking(room).map((player) => [
      player.participantId,
      {
        score: player.score,
        correctCount: player.correctCount,
        answerCount: player.answerCount,
        avgResponseMs: player.avgResponseMs,
        rank: player.rank,
      },
    ]),
  );
}

function visibleStandings(room, participant, ranking) {
  if (participant.role === "host" || room.status !== "question") return ranking;
  const unranked = {
    score: 0,
    correctCount: 0,
    answerCount: 0,
    avgResponseMs: 0,
    rank: ranking.length,
  };
  return ranking
    .map((player) => ({
      ...player,
      ...(room.boardSnapshot.get(player.participantId) || unranked),
    }))
    .sort((a, b) => a.rank - b.rank);
}

function makeParticipantState(room, participant, ranking) {
  const question = room.currentQuestion;
  const questionStats = buildQuestionStats(room);
  const isResultStage = room.status === "question_result" || room.status === "finished";
  const leaderboardVisible =
    room.status === "question_result" && room.resultStage === "leaderboard";
  const isLastQuestion = room.questionIndex >= room.questions.length - 1;
  const questionObj = question
    ? {
        index: room.questionIndex + 1,
        total: room.questions.length,
        text: question.text,
        imageUrl: String(question.imageUrl || ""),
        imageUnavailable: !!question.imageUnavailable,
        mediaVisible: !!room.mediaVisible,
        options: question.options.slice(),
        correctOption: isResultStage ? question.correctOption : null,
        endsAt: room.status === "question" ? question.endsAt : 0,
        timeLimitSec: toInt(question.timeLimitSec, 20, 5, 300),
      }
    : null;

  const answerEntry = participant.answers.get(room.questionIndex) || null;
  const isHost = participant.role === "host";
  const answerResult =
    !isHost &&
    answerEntry &&
    (room.status === "question_result" || room.status === "finished")
      ? {
          selectedOption: toInt(answerEntry.selectedOption, -1, -1, 3),
          isCorrect: !!answerEntry.isCorrect,
          responseMs: toInt(answerEntry.responseMs, 0, 0),
          scoreAwarded: toInt(answerEntry.scoreAwarded, 0, 0),
          source: String(answerEntry.source || ""),
          correctOption: question ? toInt(question.correctOption, 0, 0, 3) : -1,
        }
      : null;
  const canAnswer =
    !isHost &&
    room.status === "question" &&
    !!question &&
    !answerEntry &&
    participant.connected;

  // Answer secrecy: never expose option-level correctness/distribution to
  // players while the question is live. Hosts always see full stats; players
  // only after the result stage. Progress counters remain visible to all.
  const revealStats = isHost || isResultStage;
  const safeQuestionStats = !questionStats
    ? null
    : revealStats
      ? questionStats
      : {
          answeredCount: questionStats.answeredCount,
          totalPlayers: questionStats.totalPlayers,
          notAnsweredCount: questionStats.notAnsweredCount,
        };

  return {
    pin: room.pin,
    roomCode: room.code,
    serverNow: nowMs(),
    role: participant.role,
    participantId: participant.participantId,
    reconnectToken: participant.reconnectToken,
    subjectId: room.subjectId,
    subjectName: room.subjectName,
    status: room.status,
    statusLabel: statusLabel(room.status),
    statusReason: room.statusReason || "",
    statusLimitMinutes: lifetimeLimitMinutes(room.statusReason),
    endedAt: toInt(room.endedAt, 0, 0),
    players: visibleStandings(room, participant, ranking).map((player) => ({
      participantId: player.participantId,
      nickname: player.nickname,
      avatar: player.avatar,
      score: player.score,
      correctCount: player.correctCount,
      answerCount: player.answerCount,
      avgResponseMs: player.avgResponseMs || 0,
      connected: !!player.connected,
      rank: player.rank || 0,
      isMe: player.participantId === participant.participantId,
    })),
    question: questionObj,
    playerViewOnlyOptions: !isHost && !room.showQuestionsOnDevices,
    canAnswer,
    myAnswerIndex: answerEntry ? answerEntry.selectedOption : -1,
    answerResult,
    revealAnswers:
      isResultStage,
    resultText: room.resultText || "",
    hostCanStart:
      isHost &&
      room.status === "waiting" &&
      room.questions.length > 0 &&
      activePlayerCount(room) > 0,
    hostCanNext:
      isHost && room.status === "question_result" && !!question,
    hostNextAction:
      isHost && room.status === "question_result"
        ? leaderboardVisible
          ? isLastQuestion
            ? "finish"
            : "next_question"
          : "show_leaderboard"
        : "",
    hostCanToggleMedia:
      isHost &&
      !!question &&
      String(question.imageUrl || "") !== "" &&
      (room.status === "question" || room.status === "question_result"),
    hostCanEnd:
      isHost &&
      (room.status === "waiting" ||
        room.status === "question" ||
        room.status === "question_result"),
    totalQuestions: room.questions.length,
    questionAnsweredCount: answeredCountForCurrentQuestion(room),
    questionStats: safeQuestionStats,
    showQuestionsOnDevices: !!room.showQuestionsOnDevices,
    leaderboardVisible,
    mediaVisible: !!room.mediaVisible,
    roomTheme: room.subjectTheme || null,
    top5OpenAt: room.status === "question_result" ? toInt(room.top5OpenAt, 0, 0) : 0,
    autoNextAt: room.status === "question_result" ? toInt(room.autoNextAt, 0, 0) : 0,
    winnerName: room.winnerName || "",
    winnerScore: toInt(room.winnerScore, 0, 0),
    expiryWarning: isHost ? expiryWarningOf(room) : null,
    hostAway: isHost ? null : hostAwayOf(room),
  };
}

function hostAwayOf(room) {
  if (room.status === "finished") return null;

  const endsAt = hostAwayDeadline(room, {
    hostDisconnectGraceMs: cfg.hostDisconnectGraceMs,
    hostDisconnectGraceWithPlayersMs: cfg.hostDisconnectGraceWithPlayersMs,
  });

  if (endsAt <= 0) return null;

  return {
    endsAt,
    secondsLeft: Math.max(0, Math.ceil((endsAt - nowMs()) / 1000)),
  };
}

function expiryWarningOf(room) {
  const decision = roomLifetimeDecision(room, nowMs());
  if (decision.action !== "warn") return null;
  return {
    reason: decision.reason,
    endsAt: decision.endsAt,
    minutesLeft: decision.minutesLeft,
    limitMinutes: lifetimeLimitMinutes(decision.reason),
  };
}

function markHostAction(room) {
  room.lastHostActionAt = nowMs();
}

const roomsByCode = new Map();
const roomCodeByPin = new Map();
const socketPresence = new Map();
const roomPinLocks = new Set();
const rateState = new Map();
const createAttempts = new Map();
const createQueues = new Map();
const CREATE_ATTEMPT_ID = /^[A-Za-z0-9_-]{16,80}$/;
const CREATE_ATTEMPT_TTL_MS = 6 * 60 * 60 * 1000;
const CREATE_TASK_TIMEOUT_MS = 9000;

// One stalled query must own one host's lane, never every host's: the lane is the attempt, or the
// account when the client sends no attempt id.
function enqueueCreate(key, task) {
  const lane = String(key || "");
  const previous = createQueues.get(lane) || Promise.resolve();
  const run = previous.then(task, task);
  const chain = run.then(
    () => {},
    () => {},
  );
  createQueues.set(lane, chain);
  chain.then(() => {
    if (createQueues.get(lane) === chain) createQueues.delete(lane);
  });
  return run;
}

function pruneCreateAttempts() {
  const cutoff = nowMs() - CREATE_ATTEMPT_TTL_MS;
  for (const [id, record] of createAttempts) {
    if (!record || toInt(record.at, 0, 0) < cutoff) createAttempts.delete(id);
  }
}

function rememberCreateAttempt(id, record) {
  if (!id) return;
  if (createAttempts.size > 500) pruneCreateAttempts();
  createAttempts.set(id, Object.assign({ at: nowMs() }, record));
}

function markCreateAttemptEnded(room, reason) {
  const id = room && room.createAttemptId ? String(room.createAttemptId) : "";
  if (!id || !createAttempts.has(id)) return;
  const current = createAttempts.get(id);
  if (!current || (current.outcome !== "live" && current.outcome !== "pending")) return;
  const endedReason = reason || "completed";
  createAttempts.set(
    id,
    Object.assign({}, current, {
      at: nowMs(),
      outcome: endedReason === "superseded" ? "superseded" : "ended",
      reason: endedReason,
      pin: room.pin,
      code: room.code,
    }),
  );
}

function hostAdvanceAction(room) {
  if (!room || room.status !== "question_result") return "";
  if (room.resultStage === "leaderboard") {
    return room.questionIndex >= room.questions.length - 1 ? "finish" : "next_question";
  }
  return "show_leaderboard";
}

function createAttemptReply(attempt) {
  if (!attempt) {
    return {
      ok: false,
      attempt: "unknown",
      error: "Xona ochish tasdiqlanmagan. Qayta tasdiqlang.",
    };
  }
  if (attempt.outcome === "mismatch") {
    return {
      ok: false,
      attempt: "mismatch",
      error: "Bu urinish boshqa hisob yoki mavzuga tegishli.",
    };
  }
  if (attempt.outcome === "uncertain") {
    return {
      ok: false,
      attempt: "uncertain",
      error: attempt.error || "Xona ochish natijasi noma'lum. Qayta tasdiqlang.",
    };
  }
  if (attempt.outcome === "rejected") {
    return {
      ok: false,
      attempt: "rejected",
      error: attempt.error || "Xona ochish natijasi noma'lum. Qayta tasdiqlang.",
    };
  }
  return {
    ok: false,
    attempt: attempt.outcome === "superseded" ? "superseded" : "ended",
    error: "Bu urinish yakunlangan. Yangi xona uchun qayta tasdiqlang.",
  };
}

function presenceOf(socketId) {
  return socketPresence.get(socketId) || null;
}

function bindSocketToParticipant(socket, room, participant, options) {
  const finishPreviousHost = !options || options.finishPreviousHost !== false;
  const previous = presenceOf(socket.id);
  if (
    previous &&
    (previous.code !== room.code ||
      previous.participantId !== participant.participantId)
  ) {
    const detached = detachSocket(socket.id);
    if (detached && detached.room) {
      try {
        socket.leave(detached.room.pin);
      } catch (_) {}
      if (
        finishPreviousHost &&
        detached.participant &&
        detached.participant.role === "host" &&
        detached.room.status !== "finished"
      ) {
        finishRoom(detached.room, "host_switched_room");
      } else {
        makeRoomStateForAll(detached.room);
      }
    }
  }

  if (participant.socketId && participant.socketId !== socket.id) {
    socketPresence.delete(participant.socketId);
  }
  participant.socketId = socket.id;
  participant.connected = true;
  participant.disconnectedAt = 0;
  participant.lastSeenAt = nowMs();
  socketPresence.set(socket.id, {
    code: room.code,
    participantId: participant.participantId,
  });
  socket.join(room.pin);
  syncEmptyPlayersFinish(room, "connect");
}

function detachSocket(socketId) {
  const presence = presenceOf(socketId);
  if (!presence) return null;
  socketPresence.delete(socketId);
  const room = roomsByCode.get(presence.code);
  if (!room) return null;
  const participant = room.participantsById.get(presence.participantId);
  if (!participant) return null;
  if (participant.socketId === socketId) {
    participant.socketId = "";
    participant.connected = false;
    participant.disconnectedAt = nowMs();
  }
  return { room, participant };
}

function hitRateLimit(socketId, eventName, maxCount, windowMs) {
  const key = socketId + "|" + eventName;
  const now = nowMs();
  let item = rateState.get(key);
  if (!item || item.resetAt <= now) {
    item = { count: 0, resetAt: now + windowMs };
    rateState.set(key, item);
  }
  item.count += 1;
  return item.count > maxCount;
}

function clientIpOf(socket) {
  try {
    return clientIpFromHandshake(
      (socket && socket.handshake) || {},
      cfg.trustedProxyHops,
    );
  } catch (err) {
    return "";
  }
}

// Per-IP ceiling that persists across many sockets from the same origin, so an
// attacker cannot bypass the per-socket limit by opening a fresh socket per
// probe. Supplements (never replaces) the per-socket limit, reuses the swept
// rateState map, fails open when the IP is unknown, and stays generous so a
// large classroom behind a single NAT is never blocked.
function hitIpRateLimit(socket, eventName, maxCount, windowMs) {
  const ip = clientIpOf(socket);
  if (!ip) return false;
  return hitRateLimit("ip:" + ip, eventName, maxCount, windowMs);
}

function cleanupRateState() {
  const now = nowMs();
  for (const [key, item] of rateState.entries()) {
    if (!item || item.resetAt <= now) {
      rateState.delete(key);
    }
  }
}

function destroyRoom(room) {
  if (!room) return;
  clearTimeout(room.questionTimer);
  clearTimeout(room.resultRevealTimer);
  clearTimeout(room.autoAdvanceTimer);
  clearTimeout(room.emptyPlayersTimer);
  room.questionTimer = null;
  room.resultRevealTimer = null;
  room.autoAdvanceTimer = null;
  room.emptyPlayersTimer = null;
  roomsByCode.delete(room.code);
  roomCodeByPin.delete(room.pin);

  for (const participant of room.participantsById.values()) {
    if (participant.socketId) {
      socketPresence.delete(participant.socketId);
    }
  }
}

function answerToLogEntry(
  room,
  player,
  question,
  selectedOption,
  isCorrect,
  responseMs,
  scoreAwarded,
  source,
) {
  return {
    roomCode: room.code,
    roomPin: room.pin,
    participantId: player.participantId,
    questionId: question.id,
    questionIndex: room.questionIndex,
    selectedOption,
    isCorrect,
    responseMs,
    scoreAwarded,
    source: String(source || "player"),
    answeredAtMs: nowMs(),
  };
}

function scoreForAnswer(question, responseMs, streakBefore) {
  if (!question) return 0;
  const maxPoints = toInt(question.points, 1000, 100, 10000);
  const durationMs = Math.max(
    1000,
    toInt(question.timeLimitSec, 20, 5, 300) * 1000,
  );
  const elapsed = Math.max(
    0,
    Math.min(durationMs, toInt(responseMs, durationMs, 0)),
  );
  const speed = (durationMs - elapsed) / durationMs;
  const speedBonus = maxPoints * 0.6 * speed;
  const base = maxPoints * 0.4;
  const streakBonus = streakBefore >= 2 ? Math.min(250, streakBefore * 20) : 0;
  return Math.max(0, Math.round(base + speedBonus + streakBonus));
}

async function loadSubjectAndQuestions(userId, subjectId, minQuestions) {
  const uid = toInt(userId, 0, 1);
  const sid = toInt(subjectId, 0, 1);
  if (!uid || !sid) return null;

  const [subjectRows] = await dbPool.execute(
    "SELECT s.id, s.user_id, s.name, s.language, s.config, s.visibility, m.uuid AS cover_uuid, m.disk AS cover_disk, m.metadata AS cover_metadata " +
      "FROM online_quiz_subjects s " +
      "LEFT JOIN media_assets m ON m.id = s.cover_media_id " +
      "WHERE s.id = ? AND s.is_active = 1 AND (s.user_id = ? OR (s.visibility = 'public' " +
      "AND NOT EXISTS (SELECT 1 FROM users u WHERE u.id = s.user_id AND u.is_ban = 1))) LIMIT 1",
    [sid, uid],
  );
  const subject = Array.isArray(subjectRows) ? subjectRows[0] : null;
  if (!subject) return null;
  const subjectLocale = toTrimmed(subject.language, "uz");
  const subjectConfig = parseJsonObject(subject.config, {});

  // A room's players are not the subject's owner, so the origin would refuse a private subject's
  // pictures; the grant names this subject alone. A public subject needs none, and minting one
  // would both outlive a later flip to private and make every room its own cache key.
  const mediaGrant =
    toTrimmed(subject.visibility, "") === "public"
      ? ""
      : buildRoomMediaGrant(toInt(subject.id, 0), {
          secret: cfg.tokenSecret,
          audience: "online-quiz",
          ttlSeconds: cfg.mediaGrantTtlSeconds,
        });

  const [questionRows] = await dbPool.execute(
    "SELECT q.id, q.question_text, q.option_a, q.option_b, q.option_c, q.option_d, q.correct_option, q.time_limit_sec, q.points, m.uuid AS image_uuid, m.disk AS image_disk, m.path AS image_path, m.metadata AS image_metadata " +
      "FROM online_quiz_questions q LEFT JOIN media_assets m ON m.id = q.image_media_id WHERE q.subject_id = ? ORDER BY q.sort_order ASC, q.id ASC",
    [sid],
  );
  const raw = Array.isArray(questionRows) ? questionRows : [];

  const questions = raw
    .map((row) => {
      const optionItems = playableRowOptions(row);
      if (!optionItems) return null;
      const shuffledOptions = shuffleCopy(optionItems);
      const correctOption = shuffledOptions.findIndex((item) => item.isCorrect);
      if (correctOption < 0) return null;
      // An image the CDN will never serve is flagged, never linked: the room paints the url it is
      // given, so a 404 would sit beside the room's own unavailable note
      const imageUnusable = mediaAssetIsUnusable(row.image_disk, row.image_metadata);
      return {
        id: toInt(row.id, 0, 1),
        text: String(row.question_text || "")
          .trim()
          .slice(0, 1200),
        imageUrl:
          !imageUnusable && mediaAssetIsReachable(row.image_disk, row.image_path, row.image_uuid)
            ? buildMediaImageUrl(subjectLocale, row.image_uuid, mediaGrant)
            : "",
        imageUnavailable: imageUnusable,
        options: shuffledOptions.map((item) => item.text),
        correctOption,
        timeLimitSec: toInt(row.time_limit_sec, 20, 5, 120),
        points: toInt(row.points, 1000, 100, 5000),
      };
    })
    .filter(Boolean);

  if (!hasEnoughQuestions(questions.length, minQuestions)) return null;

  // A cover the CDN will never serve must not reach the room: `[data-room-cover="on"]` paints it in
  // place of the theme gradient, so a 404 leaves the room with no ground and unreadable text
  const coverUuid = mediaAssetIsUnusable(subject.cover_disk, subject.cover_metadata)
    ? ""
    : String(subject.cover_uuid || "");

  return {
    id: toInt(subject.id, 0, 1),
    ownerId: toInt(subject.user_id, 0, 0),
    name: String(subject.name || "Mavzu"),
    locale: subjectLocale,
    coverUuid,
    mediaGrant,
    questions: shuffleCopy(questions),
    theme: normalizeRoomTheme(subjectConfig.theme || {}, subjectLocale, coverUuid, mediaGrant),
  };
}

function makeRoom(pin, hostSession, hostName, subjectData) {
  const code = makeRoomCode();
  const hostParticipant = {
    participantId: "host-" + randomId(8),
    reconnectToken: randomId(24),
    role: "host",
    userId: hostSession.uid,
    identityId: hostSession.identityId,
    nickname: sanitizeNickname(hostName, hostSession.username || "Host"),
    avatar: "crown",
    socketId: "",
    connected: false,
    disconnectedAt: 0,
    joinedAt: nowMs(),
    lastSeenAt: nowMs(),
    score: 0,
    correctCount: 0,
    answerCount: 0,
    totalResponseMs: 0,
    avgResponseMs: 0,
    streak: 0,
    rank: 0,
    answers: new Map(),
  };

  const createdAt = nowMs();
  const room = {
    code,
    pin,
    createdAt,
    updatedAt: createdAt,
    lastHostActionAt: createdAt,
    subjectId: subjectData.id,
    subjectOwnerId: subjectData.ownerId,
    subjectName: subjectData.name,
    questions: subjectData.questions,
    hostUserId: hostSession.uid,
    host: hostParticipant,
    players: new Map(),
    participantsById: new Map(),
    removedIdentities: new Set(),
    removedUserIds: new Set(),
    boardSnapshot: new Map(),
    status: "waiting",
    statusReason: "",
    questionIndex: -1,
    currentQuestion: null,
    resultText: "",
    winnerName: "",
    winnerScore: 0,
    showQuestionsOnDevices: true,
    subjectTheme: subjectData.theme || normalizeRoomTheme({}, "uz", ""),
    subjectLocale: String(subjectData.locale || "uz") || "uz",
    subjectCoverUuid: String(subjectData.coverUuid || ""),
    subjectMediaGrant: String(subjectData.mediaGrant || ""),
    mediaVisible: false,
    resultStage: "answers",
    top5OpenAt: 0,
    autoNextAt: 0,
    questionTimer: null,
    resultRevealTimer: null,
    autoAdvanceTimer: null,
    emptyPlayersTimer: null,
    startedAt: 0,
    endedAt: 0,
    answerLog: [],
    persisted: false,
    persisting: false,
    createAttemptId: "",
  };

  room.participantsById.set(hostParticipant.participantId, hostParticipant);
  return room;
}

function tryReservePin() {
  for (let attempt = 0; attempt < 20; attempt += 1) {
    const pin = randomPin();
    if (roomCodeByPin.has(pin) || roomPinLocks.has(pin)) continue;
    roomPinLocks.add(pin);
    return pin;
  }
  return "";
}

function releasePinLock(pin) {
  roomPinLocks.delete(pin);
}

function findPlayerByIdentity(room, identityId) {
  if (!room || !identityId) return null;
  for (const player of room.players.values()) {
    if (player.identityId === identityId) return player;
  }
  return null;
}

function isRemovedFromRoom(room, session) {
  const uid = toInt(session.uid, 0, 0);
  return (
    room.removedIdentities.has(session.identityId) ||
    (uid > 0 && room.removedUserIds.has(uid))
  );
}

function isLiveRoom(room) {
  return !!room && room.status !== "finished";
}

// Rooms are keyed to the host's user id, not the socket or session id: a signed
// token replayed across many sockets must not multiply a host's room allowance.
function activeRoomsHostedBy(userId) {
  const uid = toInt(userId, 0, 0);
  if (uid <= 0) return [];

  const owned = [];
  for (const room of roomsByCode.values()) {
    if (isLiveRoom(room) && toInt(room.hostUserId, 0, 0) === uid) {
      owned.push(room);
    }
  }

  return owned.sort((a, b) => toInt(a.createdAt, 0, 0) - toInt(b.createdAt, 0, 0));
}

function countLiveRooms() {
  let total = 0;
  for (const room of roomsByCode.values()) {
    if (isLiveRoom(room)) total += 1;
  }

  return total;
}

function makePlayer(session, nickname, avatar) {
  return {
    participantId: "pl-" + randomId(8),
    reconnectToken: randomId(24),
    role: "player",
    userId: session.uid || 0,
    identityId: session.identityId,
    nickname: sanitizeNickname(nickname, "Player"),
    avatar: sanitizeAvatar(avatar),
    socketId: "",
    connected: false,
    disconnectedAt: 0,
    joinedAt: nowMs(),
    lastSeenAt: nowMs(),
    score: 0,
    correctCount: 0,
    answerCount: 0,
    totalResponseMs: 0,
    avgResponseMs: 0,
    streak: 0,
    rank: 0,
    answers: new Map(),
  };
}

function clearQuestionTimers(room) {
  clearTimeout(room.questionTimer);
  clearTimeout(room.resultRevealTimer);
  clearTimeout(room.autoAdvanceTimer);
  room.questionTimer = null;
  room.resultRevealTimer = null;
  room.autoAdvanceTimer = null;
}

function clearEmptyPlayersTimer(room) {
  if (!room) return;
  clearTimeout(room.emptyPlayersTimer);
  room.emptyPlayersTimer = null;
}

function buildRoomSettingsSnapshot(room) {
  if (!room) return null;
  const theme = room.subjectTheme || null;

  return {
    manualProgression: true,
    mediaReveal: true,
    showQuestionsOnDevices: !!room.showQuestionsOnDevices,
    // The cover url carries a live room-media grant and this row outlives the room, so the
    // credential is dropped on the way to storage and only the path is kept
    theme: theme
      ? Object.assign({}, theme, {
          coverImageUrl: String(theme.coverImageUrl || "").split("?")[0],
        })
      : null,
  };
}

function buildRoomQuestionAnalytics(room) {
  if (!room || room.questionIndex < 0) return [];
  const playedQuestionCount = Math.min(
    room.questions.length,
    Math.max(0, room.questionIndex + 1),
  );

  return room.questions.slice(0, playedQuestionCount).map((question, index) => {
    const optionCounts = emptyOptionCounts(question);
    const totalPlayers = room.players.size;
    let answeredCount = 0;
    let correctCount = 0;
    let incorrectCount = 0;
    let timeoutCount = 0;
    let responseTotal = 0;
    let fastestResponseMs = 0;
    let slowestResponseMs = 0;

    for (const player of room.players.values()) {
      if (!player) continue;
      const answer = player.answers.get(index);
      if (!answer) {
        timeoutCount += 1;
        continue;
      }

      const selected = toInt(answer.selectedOption, -1, -1, 3);
      if (selected < 0 || selected >= optionCounts.length) {
        timeoutCount += 1;
        continue;
      }

      optionCounts[selected] += 1;
      answeredCount += 1;
      responseTotal += toInt(answer.responseMs, 0, 0);
      if (fastestResponseMs === 0 || answer.responseMs < fastestResponseMs) {
        fastestResponseMs = toInt(answer.responseMs, 0, 0);
      }
      if (answer.responseMs > slowestResponseMs) {
        slowestResponseMs = toInt(answer.responseMs, 0, 0);
      }

      if (answer.isCorrect) correctCount += 1;
      else incorrectCount += 1;
    }

    const correctRate =
      totalPlayers > 0
        ? Math.round((correctCount / totalPlayers) * 10000) / 100
        : 0;

    return {
      questionIndex: index,
      questionId: toInt(question.id, 0, 0),
      questionText: String(question.text || ""),
      options: Array.isArray(question.options) ? question.options.slice(0, 4) : [],
      correctOption: toInt(question.correctOption, 0, 0, 3),
      totalPlayers,
      answeredCount,
      correctCount,
      incorrectCount,
      timeoutCount,
      averageResponseMs:
        answeredCount > 0 ? Math.round(responseTotal / answeredCount) : 0,
      fastestResponseMs,
      slowestResponseMs,
      correctRate,
      mediaUsed: String(question.imageUrl || "") !== "",
      optionCounts,
    };
  });
}

function shouldAutoFinishForEmptyPlayers(room) {
  if (!room || room.status === "finished" || room.status === "waiting") {
    return false;
  }
  if (room.players.size <= 0) return false;
  return activePlayerCount(room) <= 0;
}

function syncEmptyPlayersFinish(room, source) {
  if (!room) return "skip";
  if (!shouldAutoFinishForEmptyPlayers(room)) {
    clearEmptyPlayersTimer(room);
    return "clear";
  }

  let delayMs = String(source || "") === "leave" ? 0 : cfg.emptyPlayersGraceMs;
  if (
    delayMs > 0 &&
    room.status === "question_result" &&
    toInt(room.autoNextAt, 0, 0) > nowMs()
  ) {
    const untilNextMs = Math.max(0, toInt(room.autoNextAt, 0, 0) - nowMs());
    delayMs = Math.min(delayMs, Math.max(0, untilNextMs - 50));
  }
  clearEmptyPlayersTimer(room);

  if (delayMs <= 0) {
    finishRoom(room, "all_players_left");
    return "finished";
  }

  room.emptyPlayersTimer = setTimeout(() => {
    room.emptyPlayersTimer = null;
    if (shouldAutoFinishForEmptyPlayers(room)) {
      finishRoom(room, "all_players_left");
    }
  }, delayMs);
  return "scheduled";
}

function makeRoomStateForAll(room) {
  const ranking = buildRanking(room);
  for (const participant of room.participantsById.values()) {
    if (!participant.socketId) continue;
    io.to(participant.socketId).emit(
      "quiz:state",
      makeParticipantState(room, participant, ranking),
    );
  }
}

function appendNoAnswerEntry(room, player, reason) {
  if (!room || !player || !room.currentQuestion) return false;
  if (player.answers.has(room.questionIndex)) return false;
  const q = room.currentQuestion;
  player.streak = 0;
  const responseMs = Math.max(
    0,
    Math.min(q.timeLimitSec * 1000, nowMs() - q.startedAt),
  );
  const entry = {
    questionIndex: room.questionIndex,
    questionId: q.id,
    selectedOption: -1,
    isCorrect: false,
    responseMs,
    scoreAwarded: 0,
    source: reason || "timeout",
    answeredAtMs: nowMs(),
  };
  player.answers.set(room.questionIndex, entry);
  room.answerLog.push(
    answerToLogEntry(room, player, q, 4, false, responseMs, 0, entry.source),
  );
  return true;
}

function appendNoAnswerEntries(room, reason) {
  if (!room.currentQuestion) return;
  for (const player of room.players.values()) {
    if (!player) continue;
    if (player.answers.has(room.questionIndex)) continue;
    appendNoAnswerEntry(room, player, reason);
  }
}

function endCurrentQuestion(room, reason) {
  if (!room || room.status !== "question" || !room.currentQuestion) return;
  clearQuestionTimers(room);

  appendNoAnswerEntries(room, reason || "timeout");
  room.status = "question_result";
  room.resultStage = "answers";
  room.top5OpenAt = 0;
  room.autoNextAt = 0;
  room.resultText =
    "To'g'ri javob: " +
    ["A", "B", "C", "D"][room.currentQuestion.correctOption];
  if (syncEmptyPlayersFinish(room, "state") === "finished") {
    return;
  }
  makeRoomStateForAll(room);
}

function nextQuestion(room) {
  if (
    !room ||
    (room.status !== "waiting" && room.status !== "question_result")
  ) {
    return false;
  }
  clearQuestionTimers(room);

  const nextIndex = room.questionIndex + 1;
  if (nextIndex >= room.questions.length) {
    finishRoom(room, "completed");
    return false;
  }

  room.questionIndex = nextIndex;
  const baseQuestion = room.questions[nextIndex];
  room.currentQuestion = {
    id: baseQuestion.id,
    text: baseQuestion.text,
    imageUrl: String(baseQuestion.imageUrl || ""),
    imageUnavailable: !!baseQuestion.imageUnavailable,
    options: baseQuestion.options.slice(),
    correctOption: baseQuestion.correctOption,
    timeLimitSec: baseQuestion.timeLimitSec,
    points: baseQuestion.points,
    startedAt: nowMs(),
    endsAt: nowMs() + baseQuestion.timeLimitSec * 1000,
  };
  room.boardSnapshot = snapshotStandings(room);
  room.status = "question";
  room.resultStage = "answers";
  room.mediaVisible = String(baseQuestion.imageUrl || "") !== "";
  room.top5OpenAt = 0;
  room.autoNextAt = 0;
  room.resultText = "";

  room.questionTimer = setTimeout(
    () => {
      endCurrentQuestion(room, "timeout");
    },
    room.currentQuestion.timeLimitSec * 1000 + 50,
  );

  if (syncEmptyPlayersFinish(room, "state") === "finished") {
    return false;
  }
  makeRoomStateForAll(room);
  return true;
}

function finishRoom(room, reason) {
  if (!room || room.status === "finished") return;
  clearQuestionTimers(room);
  clearEmptyPlayersTimer(room);

  if (room.status === "question") {
    appendNoAnswerEntries(room, reason || "forced_finish");
  }

  room.status = "finished";
  room.resultStage = "leaderboard";
  room.top5OpenAt = 0;
  room.autoNextAt = 0;
  room.statusReason = reason || "completed";
  room.endedAt = nowMs();
  if (!room.startedAt) room.startedAt = room.endedAt;

  const ranking = buildRanking(room);
  const winner = ranking[0] || null;
  room.winnerName = winner ? winner.nickname : "";
  room.winnerScore = winner ? toInt(winner.score, 0, 0) : 0;
  room.resultText = room.winnerName
    ? "G'olib: " + room.winnerName
    : "Natija: ishtirokchi javob bermadi";

  for (const participant of room.participantsById.values()) {
    participant.avgResponseMs = computeAvgResponseMs(participant);
    participant.lastSeenAt = nowMs();
  }
  markCreateAttemptEnded(room, room.statusReason);
  makeRoomStateForAll(room);

  persistRoom(room).catch(() => {});
}

const PERSIST_MAX_ATTEMPTS = 3;
const PERSIST_RETRY_BASE_MS = 750;

function sleep(ms) {
  return new Promise((resolve) => {
    const timer = setTimeout(resolve, Math.max(0, toInt(ms, 0, 0)));
    if (typeof timer.unref === "function") timer.unref();
  });
}

async function persistRoom(room) {
  if (!room || room.persisted || room.persisting) return;
  room.persisting = true;

  try {
    for (let attempt = 1; attempt <= PERSIST_MAX_ATTEMPTS; attempt += 1) {
      try {
        await writeRoomResult(room);
        // Only a committed transaction may mark the result stored, so a crash
        // between phases leaves the room retryable instead of silently lost.
        room.persisted = true;
        return;
      } catch (err) {
        console.error(
          "[online-quiz:persist] pin=" +
            room.pin +
            " attempt=" +
            attempt +
            "/" +
            PERSIST_MAX_ATTEMPTS +
            " failed: " +
            (err && err.message ? String(err.message) : "unknown"),
        );
        if (attempt >= PERSIST_MAX_ATTEMPTS) {
          room.persistFailedAt = nowMs();
          room.persistRounds = toInt(room.persistRounds, 0, 0) + 1;
          console.error(
            "[online-quiz:persist] pin=" +
              room.pin +
              " result NOT saved, round " +
              room.persistRounds +
              "/" +
              PERSIST_MAX_ROUNDS,
          );
          return;
        }
        await sleep(PERSIST_RETRY_BASE_MS * attempt);
      }
    }
  } finally {
    room.persisting = false;
  }
}

const UNSAVED_RESULTS_PATH = path.resolve(__dirname, "..", "storage", "logs", "online-quiz-unsaved.jsonl");

function deadLetterRoom(room, reason) {
  if (!room || room.deadLettered === true || room.persisted === true) return;
  try {
    appendDeadLetter(UNSAVED_RESULTS_PATH, reason, buildRoomResultPayload(room));
    room.deadLettered = true;
    console.error(
      "[online-quiz:unsaved] pin=" +
        room.pin +
        " result written to " +
        UNSAVED_RESULTS_PATH +
        " (" +
        reason +
        "); replay with node realtime/scripts/replay-unsaved-results.cjs",
    );
  } catch (err) {
    console.error(
      "[online-quiz:unsaved] pin=" +
        room.pin +
        " result LOST (" +
        reason +
        "): " +
        String(err && err.message ? err.message : err),
    );
  }
}

async function writeRoomResult(room) {
  const connection = await dbPool.getConnection();

  try {
    await storeQuizResult(connection, buildRoomResultPayload(room));
  } finally {
    connection.release();
  }
}

function buildRoomResultPayload(room) {
  const roomStatus = persistedRoomStatus(room.statusReason);
  if (room.statusReason && roomStatus !== room.statusReason) {
    console.warn(
      "[online-quiz:persist] pin=" +
        room.pin +
        " end reason '" +
        room.statusReason +
        "' exceeds " +
        ROOM_STATUS_MAX_LENGTH +
        " characters; stored as '" +
        roomStatus +
        "'",
    );
  }

  const ranking = buildRanking(room);
  const rankMap = new Map();
  ranking.forEach((player, idx) => {
    rankMap.set(player.participantId, idx + 1);
  });

  return {
    room: {
      room_pin: room.pin,
      subject_id: room.subjectId,
      subject_owner_id: room.subjectOwnerId > 0 ? room.subjectOwnerId : null,
      subject_name: room.subjectName,
      host_user_id: room.hostUserId > 0 ? room.hostUserId : null,
      host_name: room.host.nickname,
      status: roomStatus,
      total_questions: room.questions.length,
      settings_snapshot: JSON.stringify(buildRoomSettingsSnapshot(room)),
      started_at: sqlDateTime(room.startedAt),
      ended_at: sqlDateTime(room.endedAt || nowMs()),
    },
    players: [room.host].concat(ranking).map((participant) => {
      const isHost = participant.role === "host";
      return {
        participant_id: participant.participantId,
        user_id: participant.userId > 0 ? participant.userId : null,
        nickname: participant.nickname,
        avatar_code: participant.avatar,
        is_host: isHost ? 1 : 0,
        score: toInt(participant.score, 0, 0),
        correct_count: toInt(participant.correctCount, 0, 0),
        answer_count: toInt(participant.answerCount, 0, 0),
        total_response_ms: toInt(participant.totalResponseMs, 0, 0),
        avg_response_ms: toInt(
          participant.avgResponseMs || computeAvgResponseMs(participant),
          0,
          0,
        ),
        rank_position: isHost ? 0 : toInt(rankMap.get(participant.participantId), 0, 0),
        joined_at: sqlDateTime(participant.joinedAt),
        left_at: participant.disconnectedAt > 0 ? sqlDateTime(participant.disconnectedAt) : null,
      };
    }),
    answers: room.answerLog.map((answer) => ({
      participant_id: answer.participantId,
      question_id: toInt(answer.questionId, 0, 0),
      question_index: toInt(answer.questionIndex, 0, 0),
      selected_option: toInt(answer.selectedOption, 4, 0, 4),
      is_correct: answer.isCorrect ? 1 : 0,
      response_ms: toInt(answer.responseMs, 0, 0),
      score_awarded: toInt(answer.scoreAwarded, 0, 0),
      answer_source: String(answer.source || "player").slice(0, 24),
      answered_at: sqlDateTime(answer.answeredAtMs),
    })),
    stats: buildRoomQuestionAnalytics(room).map((stat) => ({
      question_id: toInt(stat.questionId, 0, 0),
      question_index: toInt(stat.questionIndex, 0, 0),
      question_text_snapshot: String(stat.questionText || "").slice(0, 5000),
      question_options_snapshot: JSON.stringify(stat.options || []),
      correct_option: toInt(stat.correctOption, 0, 0, 3),
      total_players: toInt(stat.totalPlayers, 0, 0),
      answered_count: toInt(stat.answeredCount, 0, 0),
      correct_count: toInt(stat.correctCount, 0, 0),
      incorrect_count: toInt(stat.incorrectCount, 0, 0),
      timeout_count: toInt(stat.timeoutCount, 0, 0),
      average_response_ms: toInt(stat.averageResponseMs, 0, 0),
      fastest_response_ms: toInt(stat.fastestResponseMs, 0, 0),
      slowest_response_ms: toInt(stat.slowestResponseMs, 0, 0),
      correct_rate: Number.isFinite(Number(stat.correctRate)) ? Number(stat.correctRate) : 0,
      media_used: stat.mediaUsed ? 1 : 0,
      option_counts: JSON.stringify(stat.optionCounts || [0, 0, 0, 0]),
    })),
  };
}

function ensurePresence(socket) {
  const info = presenceOf(socket.id);
  if (!info) return null;
  const room = roomsByCode.get(info.code);
  if (!room) return null;
  const participant = room.participantsById.get(info.participantId);
  if (!participant) return null;
  return { room, participant };
}

function setCrawlerNoIndexHeaders(res) {
  if (!res || typeof res.setHeader !== "function") return;
  res.setHeader("X-Robots-Tag", "noindex, nofollow, noarchive");
}

const httpServer = http.createServer((req, res) => {
  setCrawlerNoIndexHeaders(res);
  if (req.url === "/healthz") {
    res.statusCode = 200;
    res.setHeader("Content-Type", "application/json; charset=utf-8");
    res.end(
      JSON.stringify({
        ok: true,
        service: "online-quiz",
        rooms: liveRoomCount(roomsByCode, resultSettled),
      }),
    );
    return;
  }
  res.statusCode = 404;
  res.setHeader("Content-Type", "text/plain; charset=utf-8");
  res.end("Not found");
});

const normalizedCorsSet = new Set(
  cfg.corsOrigins.map((v) => String(v).trim().toLowerCase()).filter(Boolean),
);

const io = new Server(httpServer, {
  path: cfg.socketPath,
  serveClient: false,
  transports: ["polling", "websocket"],
  allowEIO3: false,
  maxHttpBufferSize: 64 * 1024,
  pingInterval: 25000,
  pingTimeout: 20000,
  cors: {
    credentials: true,
    methods: ["GET", "POST"],
    origin:
      cfg.corsOrigins.length > 0
        ? function (origin, callback) {
            if (!origin) return callback(null, true);
            const safe = String(origin || "")
              .toLowerCase()
              .replace(/\/+$/g, "");
            callback(null, normalizedCorsSet.has(safe));
          }
        : true,
  },
  connectionStateRecovery: {
    maxDisconnectionDuration: 120000,
    // Never skip: the auth middleware is the only place token expiry and
    // session revocation are checked, so a recovered socket must re-run it.
    skipMiddlewares: false,
  },
});

io.engine.on("headers", (headers) => {
  headers["X-Robots-Tag"] = "noindex, nofollow, noarchive";
});

io.engine.on("connection_error", (err) => {
  const code = err && err.code ? String(err.code) : "";
  const message = err && err.message ? String(err.message) : "";
  const req = err && err.req ? err.req : null;
  const url = req && req.url ? String(req.url) : "";
  const origin =
    req && req.headers && req.headers.origin ? String(req.headers.origin) : "";
  console.error(
    "[online-quiz:engine:error] code=" +
      code +
      " message=" +
      message +
      " origin=" +
      origin +
      " url=" +
      url,
  );
});

io.use((socket, next) => {
  const handshake = socket && socket.handshake ? socket.handshake : {};
  const auth =
    handshake.auth && typeof handshake.auth === "object"
      ? handshake.auth
      : {};
  // Accept the token only from the handshake auth payload, never the URL
  // query string (query lands in proxy/access logs and Referer headers).
  const token = textOf(auth.token || auth.wsToken).trim();
  const session = verifyToken(token);
  if (!session) {
    const origin =
      socket &&
      socket.handshake &&
      socket.handshake.headers &&
      socket.handshake.headers.origin
        ? String(socket.handshake.headers.origin)
        : "";
    console.error(
      "[online-quiz:auth] unauthorized origin=" +
        origin +
        " hasToken=" +
        (token ? "1" : "0"),
    );
    next(new Error("unauthorized"));
    return;
  }
  sessionIsActive(dbPool, session, cfg.tokenSecret)
    .then((active) => {
      if (!active) {
        console.error("[online-quiz:auth] session inactive uid=" + (Number(session.uid) || 0));
        next(new Error("unauthorized"));
        return;
      }

      if (!admitSocket(io, socket, session, cfg.maxSocketsPerIdentity)) {
        console.error("[online-quiz:auth] too many connections uid=" + (Number(session.uid) || 0));
        next(new Error(TOO_MANY_CONNECTIONS));
        return;
      }

      socket.data.session = session;
      next();
    })
    .catch(() => next(new Error("unauthorized")));
});

const realtimeAuthSweep = setInterval(() => {
  io.sockets.sockets.forEach((socket) => {
    const session = socket.data && socket.data.session;
    if (!session) return;

    if (Number(session.exp || 0) <= nowSec()) {
      socket.disconnect(true);
      return;
    }

    sessionIsActive(dbPool, session, cfg.tokenSecret)
      .then((active) => {
        if (!active && socket.connected) socket.disconnect(true);
      })
      .catch(() => {
        if (socket.connected) socket.disconnect(true);
      });
  });
}, 30000);
realtimeAuthSweep.unref();

let redisPub = null;
let redisSub = null;

// Connects Redis and installs the socket.io Redis adapter. IMPORTANT: the
// adapter only fans socket.io emits out across processes — it does NOT share
// the in-process room state (`roomsByCode`). This server must run as a SINGLE
// instance; several behind a load balancer without pin/room affinity routing
// cause "room not found" on cross-instance joins.
async function enableRedisAdapter() {
  const opts = {
    host: cfg.redisHost,
    port: cfg.redisPort,
    db: cfg.redisDb,
    connectTimeout: cfg.redisTimeoutMs,
    lazyConnect: true,
    maxRetriesPerRequest: 1,
  };
  if (cfg.redisPassword) opts.password = cfg.redisPassword;

  redisPub = new Redis(opts);
  redisSub = redisPub.duplicate();

  redisPub.on("error", function () {});
  redisSub.on("error", function () {});

  await redisPub.connect();
  await redisSub.connect();
  io.adapter(createAdapter(redisPub, redisSub));
}

const on = createSocketHandler({
  log: (event, message) => console.error("[online-quiz:handler] " + event + " " + message),
  failure: { ok: false, error: "Server band. Birozdan so'ng qayta urinib ko'ring." },
});

io.on("connection", (socket) => {
  const session = socket.data.session || {};

  socket.emit("session:ready", {
    authenticated: toInt(session.uid, 0, 0) > 0,
    expiresAt: toInt(session.exp, 0, 0),
  });

  on(socket, "session:refresh", (payload, ack) => {
    const reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket.id, "session:refresh", 12, 60000)) {
      reply({ ok: false, error: "Juda ko'p so'rov." });
      return;
    }

    const next = verifyToken(
      textOf(payload && payload.token).trim(),
    );
    if (!next || !sameSocketIdentity(session, next)) {
      reply({ ok: false, error: "unauthorized" });
      return;
    }

    sessionIsActive(dbPool, next, cfg.tokenSecret)
      .then((active) => {
        if (!active) {
          console.error("[online-quiz:auth] refresh refused uid=" + (Number(next.uid) || 0));
          reply({ ok: false, error: "unauthorized" });
          if (socket.connected) socket.disconnect(true);
          return;
        }

        // Mutated in place: the connection closure and `socket.data.session`
        // share this object, and the auth sweep reads the same reference.
        session.exp = next.exp;
        session.username = next.username;
        session.role = next.role;
        session.minQuestions = next.minQuestions;
        reply({ ok: true, expiresAt: session.exp });
      })
      .catch(() => reply({ ok: false, error: "unauthorized" }));
  });

  on(socket, "quiz:host:create", (payload, ack) => {
    const reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket.id, "quiz:host:create", 8, 15000)) {
      reply({ ok: false, error: "Juda ko'p so'rov." });
      return;
    }

    const uid = toInt(session.uid, 0, 0);
    if (uid <= 0) {
      reply({ ok: false, error: "Boshlovchi bo'lish uchun tizimga kiring." });
      return;
    }
    if (
      hitRateLimit("uid:" + uid, "quiz:host:create", 6, 60000) ||
      hitIpRateLimit(socket, "quiz:host:create", 30, 60000)
    ) {
      reply({ ok: false, error: "Juda ko'p so'rov." });
      return;
    }

    const subjectId = toInt(payload && payload.subjectId, 0, 1);
    const hostName = sanitizeNickname(
      payload && payload.hostName,
      session.username || "Boshlovchi",
    );
    if (!subjectId) {
      reply({ ok: false, error: "Mavzu tanlanmagan." });
      return;
    }

    const attemptRaw = textOf(payload && payload.createAttemptId).trim();
    const hasAttempt = attemptRaw !== "";
    const replay = !!(payload && payload.createAttemptReplay);
    if (hasAttempt && !CREATE_ATTEMPT_ID.test(attemptRaw)) {
      reply({
        ok: false,
        attempt: "unknown",
        error: "Xona ochish tasdiqlanmagan. Qayta tasdiqlang.",
      });
      return;
    }

    let replied = false;
    const replyOnce = (payload) => {
      if (replied) return;
      replied = true;
      reply(payload);
    };
    const stallTimer = setTimeout(() => {
      if (replied) return;
      if (hasAttempt) {
        rememberCreateAttempt(attemptRaw, {
          uid,
          subjectId,
          outcome: "uncertain",
          pin: "",
          code: "",
          error: "Xona ochish natijasi noma'lum. Qayta tasdiqlang.",
        });
      }
      replyOnce({
        ok: false,
        attempt: "uncertain",
        error: "Xona ochish natijasi noma'lum. Qayta tasdiqlang.",
      });
    }, CREATE_TASK_TIMEOUT_MS);

    enqueueCreate(hasAttempt ? "attempt:" + attemptRaw : "uid:" + uid, async () => {
      if (hasAttempt) {
        const known = createAttempts.get(attemptRaw);
        if (known && (known.uid !== uid || known.subjectId !== subjectId)) {
          replyOnce({
            ok: false,
            attempt: "mismatch",
            error: "Bu urinish boshqa hisob yoki mavzuga tegishli.",
          });
          return;
        }
        if (known && known.outcome === "live") {
          const live = known.code ? roomsByCode.get(known.code) : null;
          if (live && live.status !== "finished" && live.host && live.hostUserId === uid) {
            bindSocketToParticipant(socket, live, live.host, { finishPreviousHost: false });
            makeRoomStateForAll(live);
            const liveAck = { ok: true };
            liveAck.pin = live.pin;
            liveAck.role = "host";
            liveAck.participantId = live.host.participantId;
            liveAck.reconnectToken = live.host.reconnectToken;
            liveAck.state = makeParticipantState(live, live.host, buildRanking(live));
            replyOnce(liveAck);
            return;
          }
          markCreateAttemptEnded(live || { createAttemptId: attemptRaw, pin: known.pin, code: known.code, statusReason: "ended" }, "ended");
          replyOnce(createAttemptReply(createAttempts.get(attemptRaw)));
          return;
        }
        if (known && known.outcome !== "pending") {
          replyOnce(createAttemptReply(known));
          return;
        }
        if (!known && replay) {
          replyOnce({
            ok: false,
            attempt: "unknown",
            error: "Xona ochish tasdiqlanmagan. Qayta tasdiqlang.",
          });
          return;
        }
        if (!known) {
          rememberCreateAttempt(attemptRaw, {
            uid,
            subjectId,
            outcome: "pending",
            pin: "",
            code: "",
            error: "",
          });
        }
      }

      const failAttempt = (outcome, error) => {
        if (hasAttempt) {
          rememberCreateAttempt(attemptRaw, {
            uid,
            subjectId,
            outcome,
            pin: "",
            code: "",
            error,
          });
        }
        replyOnce(hasAttempt ? Object.assign({ attempt: outcome }, { ok: false, error }) : { ok: false, error });
      };

      if (countLiveRooms() >= cfg.maxRooms) {
        failAttempt("rejected", "Server band. Birozdan so'ng qayta urinib ko'ring.");
        return;
      }

      let subjectData = null;
      try {
        subjectData = await loadSubjectAndQuestions(uid, subjectId, session.minQuestions);
      } catch (err) {
        failAttempt("uncertain", hasAttempt ? "Xona ochish natijasi noma'lum. Qayta tasdiqlang." : "Mavzu yuklanmadi.");
        return;
      }
      if (!subjectData) {
        failAttempt("rejected", "Mavzu topilmadi yoki savollar soni yetarli emas.");
        return;
      }

      const pin = tryReservePin();
      if (!pin) {
        failAttempt("rejected", "Room PIN yaratib bo'lmadi.");
        return;
      }

      try {
        const supersededRooms = roomsToSupersede(
          activeRoomsHostedBy(uid),
          cfg.maxRoomsPerIdentity,
        );
        const room = makeRoom(pin, session, hostName, subjectData);
        room.createAttemptId = hasAttempt ? attemptRaw : "";
        roomsByCode.set(room.code, room);
        roomCodeByPin.set(room.pin, room.code);
        if (hasAttempt) {
          rememberCreateAttempt(attemptRaw, {
            uid,
            subjectId,
            outcome: "live",
            pin: room.pin,
            code: room.code,
            error: "",
          });
        }

        for (const stale of supersededRooms) {
          markCreateAttemptEnded(stale, "superseded");
        }
        const host = room.host;
        bindSocketToParticipant(socket, room, host);
        for (const stale of supersededRooms) {
          finishRoom(stale, "superseded");
        }
        makeRoomStateForAll(room);

        replyOnce({
          ok: true,
          pin: room.pin,
          role: "host",
          participantId: host.participantId,
          reconnectToken: host.reconnectToken,
          state: makeParticipantState(room, host, buildRanking(room)),
        });
      } finally {
        releasePinLock(pin);
      }
    }).catch(() => {
      if (hasAttempt) {
        rememberCreateAttempt(attemptRaw, {
          uid,
          subjectId,
          outcome: "uncertain",
          pin: "",
          code: "",
          error: "Xona ochish natijasi noma'lum. Qayta tasdiqlang.",
        });
        replyOnce({
          ok: false,
          attempt: "uncertain",
          error: "Xona ochish natijasi noma'lum. Qayta tasdiqlang.",
        });
        return;
      }
      replyOnce({ ok: false, error: "Mavzu yuklanmadi." });
    }).finally(() => clearTimeout(stallTimer));
  });

  on(socket, "quiz:pin:check", (payload, ack) => {
    const reply = typeof ack === "function" ? ack : function () {};
    if (
      hitRateLimit(socket.id, "quiz:pin:check", 24, 12000) ||
      hitIpRateLimit(socket, "quiz:pin:check", 240, 60000)
    ) {
      reply({ ok: false, error: "Juda ko'p urinish." });
      return;
    }

    const pin = textOf(payload && payload.pin)
      .replace(/[^0-9]/g, "")
      .slice(0, 6);
    if (pin.length !== 6) {
      reply({ ok: false, error: "PIN noto'g'ri." });
      return;
    }

    const code = roomCodeByPin.get(pin);
    const room = code ? roomsByCode.get(code) : null;
    if (!room) {
      reply({ ok: false, error: "Room topilmadi." });
      return;
    }
    if (room.status === "finished") {
      reply({ ok: false, error: "Room yakunlangan." });
      return;
    }

    if (isRemovedFromRoom(room, session)) {
      reply({ ok: false, error: "Boshlovchi sizni sessiyadan chiqardi." });
      return;
    }

    const existing = findPlayerByIdentity(room, session.identityId);
    if (room.status !== "waiting" && !existing) {
      reply({
        ok: false,
        error: "O'yin boshlangan. Yangi ishtirokchi qo'shila olmaydi.",
      });
      return;
    }
    if (!existing && room.players.size >= cfg.maxPlayersPerRoom) {
      reply({ ok: false, error: "Room to'lgan." });
      return;
    }

    reply({
      ok: true,
      pin: room.pin,
      state: {
        status: room.status,
        statusLabel: statusLabel(room.status),
        subjectName: room.subjectName,
      },
    });
  });

  on(socket, "quiz:player:join", (payload, ack) => {
    const reply = typeof ack === "function" ? ack : function () {};
    if (
      hitRateLimit(socket.id, "quiz:player:join", 14, 12000) ||
      hitIpRateLimit(socket, "quiz:player:join", 180, 60000)
    ) {
      reply({ ok: false, error: "Juda ko'p urinish." });
      return;
    }

    const pin = textOf(payload && payload.pin)
      .replace(/[^0-9]/g, "")
      .slice(0, 6);
    if (pin.length !== 6) {
      reply({ ok: false, error: "PIN noto'g'ri." });
      return;
    }

    const code = roomCodeByPin.get(pin);
    const room = code ? roomsByCode.get(code) : null;
    if (!room) {
      reply({ ok: false, error: "Room topilmadi." });
      return;
    }
    if (room.status === "finished") {
      reply({ ok: false, error: "Room yakunlangan." });
      return;
    }

    if (isRemovedFromRoom(room, session)) {
      reply({ ok: false, error: "Boshlovchi sizni sessiyadan chiqardi." });
      return;
    }

    const existing = findPlayerByIdentity(room, session.identityId);
    if (room.status !== "waiting" && !existing) {
      reply({
        ok: false,
        error: "O'yin boshlangan. Yangi ishtirokchi qo'shila olmaydi.",
      });
      return;
    }
    if (!existing && room.players.size >= cfg.maxPlayersPerRoom) {
      reply({ ok: false, error: "Room to'lgan." });
      return;
    }
    const nickname = sanitizeNickname(payload && payload.nickname, "", false);
    if (nickname.length < 1 || nickname.length > 40) {
      reply({
        ok: false,
        error: "Ism 1-40 belgidan iborat bo'lishi kerak.",
      });
      return;
    }
    const avatar = sanitizeAvatar(payload && payload.avatar);

    let player = existing;
    if (!player) {
      player = makePlayer(session, nickname, avatar);
      room.players.set(player.participantId, player);
      room.participantsById.set(player.participantId, player);
    } else if (room.status === "waiting") {
      player.nickname = nickname;
      player.avatar = avatar;
    }

    bindSocketToParticipant(socket, room, player);
    room.updatedAt = nowMs();

    makeRoomStateForAll(room);
    reply({
      ok: true,
      pin: room.pin,
      role: "player",
      participantId: player.participantId,
      reconnectToken: player.reconnectToken,
      state: makeParticipantState(room, player, buildRanking(room)),
    });
  });

  on(socket, "quiz:player:update-profile", (payload, ack) => {
    const reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket.id, "quiz:player:update-profile", 20, 12000)) {
      reply({ ok: false, error: "Juda ko'p urinish." });
      return;
    }

    const info = ensurePresence(socket);
    if (!info) {
      reply({ ok: false, error: "Room topilmadi." });
      return;
    }

    const { room, participant } = info;
    if (participant.role !== "player") {
      reply({ ok: false, error: "Faqat ishtirokchi profilini yangilaydi." });
      return;
    }
    if (room.status !== "waiting") {
      reply({
        ok: false,
        error: "O'yin boshlanganidan keyin avatarni o'zgartirib bo'lmaydi.",
      });
      return;
    }

    participant.avatar = sanitizeAvatar(payload && payload.avatar);
    room.updatedAt = nowMs();
    makeRoomStateForAll(room);
    reply({ ok: true, avatar: participant.avatar });
  });

  on(socket, "quiz:reconnect", (payload, ack) => {
    const reply = typeof ack === "function" ? ack : function () {};
    if (
      hitRateLimit(socket.id, "quiz:reconnect", 20, 15000) ||
      hitIpRateLimit(socket, "quiz:reconnect", 300, 60000)
    ) {
      reply({ ok: false, error: "Juda ko'p urinish." });
      return;
    }

    const pin = textOf(payload && payload.pin)
      .replace(/[^0-9]/g, "")
      .slice(0, 6);
    const participantId = textOf(payload && payload.participantId).trim();
    const reconnectToken = textOf(payload && payload.reconnectToken).trim();
    if (!pin || !participantId || !reconnectToken) {
      reply({ ok: false, error: "Reconnect ma'lumotlari noto'g'ri." });
      return;
    }

    const code = roomCodeByPin.get(pin);
    const room = code ? roomsByCode.get(code) : null;
    if (!room) {
      reply({ ok: false, error: "Room topilmadi." });
      return;
    }

    const participant = room.participantsById.get(participantId);
    if (!participant || participant.reconnectToken !== reconnectToken) {
      reply({ ok: false, error: "Room topilmadi." });
      return;
    }

    bindSocketToParticipant(socket, room, participant);
    room.updatedAt = nowMs();
    makeRoomStateForAll(room);

    reply({
      ok: true,
      role: participant.role,
      pin: room.pin,
      state: makeParticipantState(room, participant, buildRanking(room)),
    });
  });

  on(socket, "quiz:host:restore", (payload, ack) => {
    const reply = typeof ack === "function" ? ack : function () {};
    if (
      hitRateLimit(socket.id, "quiz:host:restore", 20, 15000) ||
      hitIpRateLimit(socket, "quiz:host:restore", 300, 60000)
    ) {
      reply({ ok: false, error: "Juda ko'p urinish." });
      return;
    }

    const uid = toInt(session.uid, 0, 0);
    if (uid <= 0) {
      reply({ ok: false, error: "Boshlovchi bo'lish uchun tizimga kiring." });
      return;
    }

    const pin = textOf(payload && payload.pin)
      .replace(/[^0-9]/g, "")
      .slice(0, 6);
    if (!pin) {
      reply({ ok: false, error: "Room ma'lumoti topilmadi." });
      return;
    }

    const code = roomCodeByPin.get(pin);
    const room = code ? roomsByCode.get(code) : null;
    if (!room) {
      reply({ ok: false, error: "Room topilmadi." });
      return;
    }
    if (toInt(room.hostUserId, 0, 0) !== uid || !room.host) {
      reply({ ok: false, error: "Room topilmadi." });
      return;
    }

    bindSocketToParticipant(socket, room, room.host);
    room.updatedAt = nowMs();
    makeRoomStateForAll(room);

    reply({
      ok: true,
      role: "host",
      pin: room.pin,
      participantId: room.host.participantId,
      reconnectToken: room.host.reconnectToken,
      state: makeParticipantState(room, room.host, buildRanking(room)),
    });
  });

  on(socket, "quiz:host:start", (payload, ack) => {
    const reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket.id, "quiz:host:start", 10, 12000)) {
      reply({ ok: false, error: "Juda ko'p so'rov." });
      return;
    }

    const info = ensurePresence(socket);
    if (!info) {
      reply({ ok: false, error: "Room topilmadi." });
      return;
    }
    const { room, participant } = info;
    if (participant.role !== "host") {
      reply({ ok: false, error: "Faqat host boshlaydi." });
      return;
    }
    if (room.status !== "waiting") {
      reply({ ok: false, error: "Hozir boshlash mumkin emas." });
      return;
    }
    if (activePlayerCount(room) <= 0) {
      reply({ ok: false, error: "Kamida 1 ta o'quvchi ulanmagan." });
      return;
    }

    room.startedAt = nowMs();
    markHostAction(room);
    const ok = nextQuestion(room);
    if (!ok) {
      reply({ ok: false, error: "Savollar topilmadi." });
      return;
    }
    reply({ ok: true });
  });

  on(socket, "quiz:host:next", (payload, ack) => {
    const reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket.id, "quiz:host:next", 20, 12000)) {
      reply({ ok: false, error: "Juda ko'p so'rov." });
      return;
    }

    const info = ensurePresence(socket);
    if (!info) {
      reply({ ok: false, error: "Room topilmadi." });
      return;
    }
    const { room, participant } = info;
    if (participant.role !== "host") {
      reply({ ok: false, error: "Faqat host o'tkazadi." });
      return;
    }
    if (room.status !== "question_result") {
      reply({ ok: false, error: "Hali natija bosqichi emas." });
      return;
    }
    const phaseGuarded =
      payload &&
      (Object.prototype.hasOwnProperty.call(payload, "questionIndex") ||
        Object.prototype.hasOwnProperty.call(payload, "expectedAction"));
    if (phaseGuarded) {
      const sentIndex = toInt(payload.questionIndex, 0, 0);
      const sentAction = textOf(payload.expectedAction);
      const currentAction = hostAdvanceAction(room);
      if (sentIndex !== room.questionIndex + 1 || !currentAction || sentAction !== currentAction) {
        reply({
          ok: false,
          attempt: "stale",
          error: "Bu bosqich allaqachon o'tib ketgan.",
          state: makeParticipantState(room, participant, buildRanking(room)),
        });
        return;
      }
    }
    markHostAction(room);

    if (room.resultStage !== "leaderboard") {
      room.resultStage = "leaderboard";
      room.updatedAt = nowMs();
      makeRoomStateForAll(room);
      reply({ ok: true, action: "show_leaderboard" });
      return;
    }

    if (room.questionIndex >= room.questions.length - 1) {
      finishRoom(room, "completed");
      reply({ ok: true, action: "finish" });
      return;
    }

    const ok = nextQuestion(room);
    if (!ok && room.status !== "finished") {
      reply({ ok: false, error: "Keyingi savolga o'tib bo'lmadi." });
      return;
    }
    reply({ ok: true, action: "next_question" });
  });

  on(socket, "quiz:host:end", (payload, ack) => {
    const reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket.id, "quiz:host:end", 10, 12000)) {
      reply({ ok: false, error: "Juda ko'p so'rov." });
      return;
    }

    const info = ensurePresence(socket);
    if (!info) {
      reply({ ok: false, error: "Room topilmadi." });
      return;
    }
    const { room, participant } = info;
    if (participant.role !== "host") {
      reply({ ok: false, error: "Faqat host yakunlaydi." });
      return;
    }

    finishRoom(room, "host_end");
    reply({ ok: true });
  });

  on(socket, "quiz:host:keep-alive", (payload, ack) => {
    const reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket.id, "quiz:host:keep-alive", 10, 12000)) {
      reply({ ok: false, error: "Juda ko'p so'rov." });
      return;
    }

    const info = ensurePresence(socket);
    if (!info) {
      reply({ ok: false, error: "Room topilmadi." });
      return;
    }
    const { room, participant } = info;
    if (participant.role !== "host") {
      reply({ ok: false, error: "Bu room sizga tegishli emas." });
      return;
    }
    if (room.status === "finished") {
      reply({ ok: false, error: "Room yakunlangan." });
      return;
    }

    markHostAction(room);
    syncExpiryWarning(room, roomLifetimeDecision(room, nowMs()), makeRoomStateForAll);
    reply({ ok: true });
  });

  on(socket, "quiz:host:kick", (payload, ack) => {
    const reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket.id, "quiz:host:kick", 30, 15000)) {
      reply({ ok: false, error: "Juda ko'p urinish." });
      return;
    }

    const info = ensurePresence(socket);
    if (!info) {
      reply({ ok: false, error: "Room topilmadi." });
      return;
    }
    const { room, participant } = info;
    if (participant.role !== "host") {
      reply({ ok: false, error: "Faqat host chiqaradi." });
      return;
    }
    if (room.status !== "waiting") {
      reply({
        ok: false,
        error: "O'yin boshlanganidan keyin ishtirokchini chiqarib bo'lmaydi.",
      });
      return;
    }

    const targetId = textOf(payload && payload.participantId).trim();
    if (!targetId) {
      reply({ ok: false, error: "Ishtirokchi belgilanmagan." });
      return;
    }

    const target = room.participantsById.get(targetId);
    if (!target || target.role !== "player") {
      reply({ ok: false, error: "Ishtirokchi topilmadi." });
      return;
    }

    const targetSocketId = String(target.socketId || "");
    if (targetSocketId) {
      try {
        io.to(targetSocketId).emit("quiz:error", {
          message: "Boshlovchi sizni sessiyadan chiqardi.",
        });
      } catch (_) {}
      try {
        io.to(targetSocketId).emit("quiz:kicked", {
          reason: "host_kick",
          pin: room.pin,
        });
      } catch (_) {}
      socketPresence.delete(targetSocketId);
      target.socketId = "";
      target.connected = false;
      target.disconnectedAt = nowMs();

      try {
        const targetSocket = io.sockets.sockets.get(targetSocketId);
        if (targetSocket) targetSocket.leave(room.pin);
      } catch (_) {}
    }

    room.removedIdentities.add(target.identityId);
    if (toInt(target.userId, 0, 0) > 0) {
      room.removedUserIds.add(toInt(target.userId, 0, 0));
    }
    room.players.delete(target.participantId);
    room.participantsById.delete(target.participantId);
    room.updatedAt = nowMs();
    markHostAction(room);

    if (room.status === "question" && room.currentQuestion) {
      const allAnswered =
        room.players.size <= 0 ||
        Array.from(room.players.values()).every((player) =>
          player.answers.has(room.questionIndex),
        );
      if (allAnswered) {
        endCurrentQuestion(room, "all_answered");
      } else {
        makeRoomStateForAll(room);
      }
    } else {
      makeRoomStateForAll(room);
    }

    reply({ ok: true });
  });

  on(socket, "quiz:host:settings", (payload, ack) => {
    const reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket.id, "quiz:host:settings", 30, 10000)) {
      reply({ ok: false, error: "Juda ko'p so'rov." });
      return;
    }

    const info = ensurePresence(socket);
    if (!info) {
      reply({ ok: false, error: "Room topilmadi." });
      return;
    }
    const { room, participant } = info;
    if (participant.role !== "host") {
      reply({ ok: false, error: "Faqat host sozlaydi." });
      return;
    }
    room.showQuestionsOnDevices = !!(
      payload && payload.showQuestionsOnDevices
    );
    if (payload && payload.theme && typeof payload.theme === "object") {
      room.subjectTheme = normalizeRoomTheme(
        payload.theme,
        room.subjectLocale || "uz",
        room.subjectCoverUuid || "",
        room.subjectMediaGrant || "",
      );
    }
    room.updatedAt = nowMs();
    markHostAction(room);
    makeRoomStateForAll(room);
    reply({
      ok: true,
      showQuestionsOnDevices: !!room.showQuestionsOnDevices,
      roomTheme: room.subjectTheme || null,
    });
  });

  on(socket, "quiz:host:media-toggle", (payload, ack) => {
    const reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket.id, "quiz:host:media-toggle", 30, 10000)) {
      reply({ ok: false, error: "Juda ko'p so'rov." });
      return;
    }

    const info = ensurePresence(socket);
    if (!info) {
      reply({ ok: false, error: "Room topilmadi." });
      return;
    }

    const { room, participant } = info;
    if (participant.role !== "host") {
      reply({ ok: false, error: "Faqat host media boshqaradi." });
      return;
    }
    if (!room.currentQuestion || !String(room.currentQuestion.imageUrl || "").trim()) {
      reply({ ok: false, error: "Savolga media biriktirilmagan." });
      return;
    }
    if (room.status !== "question" && room.status !== "question_result") {
      reply({ ok: false, error: "Media hozir ochib bo'lmaydi." });
      return;
    }

    const nextVisible =
      payload && Object.prototype.hasOwnProperty.call(payload, "visible")
        ? !!payload.visible
        : !room.mediaVisible;
    room.mediaVisible = nextVisible;
    room.updatedAt = nowMs();
    markHostAction(room);
    makeRoomStateForAll(room);
    reply({ ok: true, mediaVisible: !!room.mediaVisible });
  });

  on(socket, "quiz:player:answer", (payload, ack) => {
    const reply = typeof ack === "function" ? ack : function () {};
    if (hitRateLimit(socket.id, "quiz:player:answer", 40, 10000)) {
      reply({ ok: false, error: "Juda ko'p urinish." });
      return;
    }

    const info = ensurePresence(socket);
    if (!info) {
      reply({ ok: false, error: "Room topilmadi." });
      return;
    }
    const { room, participant } = info;
    if (participant.role !== "player") {
      reply({ ok: false, error: "Faqat o'quvchi javob beradi." });
      return;
    }
    if (room.status !== "question" || !room.currentQuestion) {
      reply({ ok: false, error: "Hozir savol aktiv emas." });
      return;
    }

    const answerGuarded = payload && Object.prototype.hasOwnProperty.call(payload, "questionIndex");
    if (answerGuarded) {
      const sentIndex = toInt(payload.questionIndex, 0, 0);
      if (sentIndex !== room.questionIndex + 1) {
        reply({ ok: false, error: "Bu savolga javob qabul qilinmaydi." });
        return;
      }
    }
    if (nowMs() > toInt(room.currentQuestion.endsAt, 0, 0)) {
      reply({ ok: false, error: "Savol vaqti tugagan." });
      return;
    }

    const selectedOption = toInt(payload && payload.optionIndex, -1, -1, 3);
    if (!isSelectableOption(room.currentQuestion, selectedOption)) {
      reply({ ok: false, error: "Variant noto'g'ri." });
      return;
    }

    if (participant.answers.has(room.questionIndex)) {
      reply({ ok: true, duplicate: true });
      return;
    }

    const question = room.currentQuestion;
    const responseMs = Math.max(
      0,
      Math.min(question.timeLimitSec * 1000, nowMs() - question.startedAt),
    );
    const isCorrect = selectedOption === question.correctOption;
    let scoreAwarded = 0;
    if (isCorrect) {
      scoreAwarded = scoreForAnswer(question, responseMs, participant.streak);
      participant.score += scoreAwarded;
      participant.correctCount += 1;
      participant.streak += 1;
    } else {
      participant.streak = 0;
    }
    participant.answerCount += 1;
    participant.totalResponseMs += responseMs;
    participant.avgResponseMs = computeAvgResponseMs(participant);

    const entry = {
      questionIndex: room.questionIndex,
      questionId: question.id,
      selectedOption,
      isCorrect,
      responseMs,
      scoreAwarded,
      source: "player",
      answeredAtMs: nowMs(),
    };
    participant.answers.set(room.questionIndex, entry);
    room.answerLog.push(
      answerToLogEntry(
        room,
        participant,
        question,
        selectedOption,
        isCorrect,
        responseMs,
        scoreAwarded,
        entry.source,
      ),
    );
    room.updatedAt = nowMs();

    const allAnswered = Array.from(room.players.values()).every((player) =>
      player.answers.has(room.questionIndex),
    );
    if (allAnswered) {
      endCurrentQuestion(room, "all_answered");
    } else {
      makeRoomStateForAll(room);
    }
    reply({ ok: true });
  });

  on(socket, "quiz:room:leave", (payload, ack) => {
    const reply = typeof ack === "function" ? ack : function () {};
    const info = ensurePresence(socket);
    if (!info) {
      reply({ ok: true });
      return;
    }
    const { room, participant } = info;
    socketPresence.delete(socket.id);
    participant.socketId = "";
    participant.connected = false;
    participant.disconnectedAt = nowMs();

    try {
      socket.leave(room.pin);
    } catch (_) {}

    if (participant.role === "host") {
      finishRoom(room, "host_left");
    } else {
      if (room.status === "question") {
        appendNoAnswerEntry(room, participant, "leave");
      }
      const emptyPlayersState = syncEmptyPlayersFinish(room, "leave");
      if (emptyPlayersState !== "finished") {
        const allAnswered = Array.from(room.players.values()).every((player) =>
          player.answers.has(room.questionIndex),
        );
        if (room.status === "question" && allAnswered) {
          endCurrentQuestion(room, "all_answered");
        } else {
          makeRoomStateForAll(room);
        }
      }
    }
    reply({ ok: true });
  });

  on(socket, "disconnect", () => {
    const detached = detachSocket(socket.id);
    if (!detached) return;
    const { room, participant } = detached;
    if (participant.role === "host" && room.status !== "finished") {
      room.updatedAt = nowMs();
    }
    const emptyPlayersState =
      participant.role === "player"
        ? syncEmptyPlayersFinish(room, "disconnect")
        : "clear";
    if (emptyPlayersState !== "finished") {
      makeRoomStateForAll(room);
    }
  });
});

function cleanupRooms() {
  const now = nowMs();
  pruneCreateAttempts();
  for (const room of roomsByCode.values()) {
    if (room.status === "finished") {
      sweepFinishedRoom(room, now, cfg.finishedRoomTtlMs, {
        persist: (target) => persistRoom(target).catch(() => {}),
        deadLetter: deadLetterRoom,
        destroy: destroyRoom,
        log: (message) => console.error(message),
      });
      continue;
    }

    sweepLiveRoom(room, now, {
      hostDisconnectGraceMs: cfg.hostDisconnectGraceMs,
      hostDisconnectGraceWithPlayersMs: cfg.hostDisconnectGraceWithPlayersMs,
      finish: finishRoom,
      broadcast: makeRoomStateForAll,
    });
  }

  cleanupRateState();
}

async function start() {
  try {
    await enableRedisAdapter();
    await assertOnlineQuizTablesReady();
    httpServer.listen(cfg.port, cfg.host, () => {
      console.log(
        "[online-quiz:listening] " +
          cfg.host +
          ":" +
          String(cfg.port) +
          " path=" +
          cfg.socketPath +
          " — SINGLE-INSTANCE only (room state is in-process; horizontal scaling needs shared room state or pin-affinity routing)",
      );
    });
  } catch (err) {
    if (loadedEnvPaths.length > 0) {
      console.error("[online-quiz:env] loaded: " + loadedEnvPaths.join(", "));
    } else {
      console.error("[online-quiz:env] loaded: none");
    }
    console.error(
      "[online-quiz:start] " + String(err && err.message ? err.message : err),
    );
    process.exit(1);
  }
}

async function shutdown() {
  for (const room of unsavedFinishedRooms(roomsByCode.values())) {
    deadLetterRoom(room, "shutdown");
  }
  try {
    io.close();
  } catch (_) {}
  try {
    httpServer.close();
  } catch (_) {}
  try {
    await dbPool.end();
  } catch (_) {}
  try {
    if (redisPub) await redisPub.quit();
  } catch (_) {}
  try {
    if (redisSub) await redisSub.quit();
  } catch (_) {}
  process.exit(0);
}

setInterval(cleanupRooms, 5000);

process.on("SIGINT", shutdown);
process.on("SIGTERM", shutdown);
process.on("uncaughtException", (err) => {
  try {
    console.error(
      "[online-quiz:uncaughtException] " +
        String(err && err.message ? err.message : err),
    );
    for (const room of unsavedFinishedRooms(roomsByCode.values())) {
      deadLetterRoom(room, "uncaught_exception");
    }
  } finally {
    process.exit(1);
  }
});
process.on("unhandledRejection", (reason) => {
  console.error(
    "[online-quiz:unhandledRejection] " +
      String(reason && reason.message ? reason.message : reason),
  );
});

start();
