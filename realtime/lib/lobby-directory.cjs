"use strict";

// Public-room directory for the online tug-of-war lobby. Extracted from the
// authoritative realtime server so the listing contract can be unit-tested
// (mirrors the question-queue.cjs / winner.cjs / spectator-mask.cjs pattern).
// It owns no sockets, no timers and no I/O.
//
// CACHE, NEVER AUTHORITY
// `rooms` in the server is the only authority. `list()` re-reads every entry's
// room through the caller's resolver and drops the entry when that room is gone
// or no longer joinable, so a missed remove() costs one stale read instead of a
// ghost room nobody can join.
//
// PUBLIC OUTPUT
// An entry is broadcast to every lobby subscriber. It carries the fields
// below and nothing else: no question or option text, no invite or watch token,
// no user id, e-mail, IP or session digest.

const VISIBILITY_PUBLIC = "public";
const JOINABLE_STATUS = "waiting";
const ACCESS_DISABLED = "disabled";
const ACCESS_UNAUTHENTICATED = "unauthenticated";
const ACCESS_IN_ROOM = "in-room";
const DEFAULT_MAX_ENTRIES = 200;
const DEFAULT_PAGE_SIZE = 20;
const MAX_PAGE_SIZE = 50;
const CODE_MAX_LENGTH = 16;
const NAME_MAX_LENGTH = 32;
const SUBJECT_MAX_LENGTH = 80;
const MODE_MAX_LENGTH = 16;
const LANGUAGE_MAX_LENGTH = 8;

function toSafeInt(value, fallback, min, max) {
  var num = parseInt(String(value == null ? "" : value), 10);
  if (!Number.isFinite(num)) num = fallback;
  if (typeof min === "number" && num < min) num = min;
  if (typeof max === "number" && num > max) num = max;
  return num;
}

function toMillis(value) {
  var num = Number(value);
  if (!Number.isFinite(num) || num < 0) return 0;
  return Math.floor(num);
}

function safeText(value, maxLength) {
  var text = String(value == null ? "" : value)
    .replace(/[<>]/g, "")
    .replace(/[\r\n\t]+/g, " ")
    .replace(/\s+/g, " ")
    .trim();
  if (text.length > maxLength) text = text.slice(0, maxLength);
  return text;
}

function createDirectory(options) {
  var opts = options && typeof options === "object" ? options : {};
  return {
    maxEntries: toSafeInt(opts.maxEntries, DEFAULT_MAX_ENTRIES, 1, 100000),
    entries: new Map(),
  };
}

function directorySize(directory) {
  if (!directory || !(directory.entries instanceof Map)) return 0;
  return directory.entries.size;
}

function isFull(directory) {
  if (!directory || !(directory.entries instanceof Map)) return true;
  return directory.entries.size >= directory.maxEntries;
}

// A public room is listable only while every one of these holds: it is public,
// waiting, the host is connected, the guest seat is free, and the wait deadline
// is still ahead.
function isRoomListable(room, atMs) {
  if (!room || typeof room !== "object") return false;
  if (String(room.visibility == null ? "" : room.visibility) !== VISIBILITY_PUBLIC) {
    return false;
  }
  if (String(room.status == null ? "" : room.status) !== JOINABLE_STATUS) {
    return false;
  }

  var players = room.players && typeof room.players === "object" ? room.players : {};
  var host = players.host;
  var guest = players.guest;
  if (!host || !host.connected) return false;
  if (!guest || guest.connected || guest.identityId || guest.isBot) return false;

  var nowMs = Number.isFinite(atMs) && atMs > 0 ? atMs : Date.now();
  var deadlineAt = toMillis(room.waitDeadlineAt);
  if (deadlineAt <= nowMs) return false;

  return true;
}

// Who may read the directory, in one place for every caller. The flag is
// resolved before identity so a disabled server answers instead of leaking why,
// and anything short of `authenticated === true` is a guest: O-91 closed the
// listing to a visitor with no account, and an absent claim fails closed.
function lobbyAccessRefusal(context) {
  var ctx = context && typeof context === "object" ? context : {};
  if (ctx.enabled !== true) return ACCESS_DISABLED;
  if (ctx.authenticated !== true) return ACCESS_UNAUTHENTICATED;
  if (ctx.inRoom === true) return ACCESS_IN_ROOM;
  return "";
}

// The one place a room's visibility is asserted before its code becomes public
// output, so a private room's code can never reach the directory.
function buildEntry(room) {
  if (!room || typeof room !== "object") return null;
  if (String(room.visibility == null ? "" : room.visibility) !== VISIBILITY_PUBLIC) {
    return null;
  }

  var code = safeText(room.code, CODE_MAX_LENGTH);
  if (!code) return null;

  var players = room.players && typeof room.players === "object" ? room.players : {};
  var host = players.host && typeof players.host === "object" ? players.host : {};
  var bank = Array.isArray(host.questionQueue) ? host.questionQueue.length : 0;
  var subject = room.subject && typeof room.subject === "object" ? room.subject : {};

  var math = room.mode === "math" && room.mathConfig ? room.mathConfig : null;

  return {
    code: code,
    ...(math ? { math: { operations: math.operations.slice(), difficulty: math.difficulty } } : {}),
    hostName: safeText(host.name, NAME_MAX_LENGTH) || "Foydalanuvchi",
    mode: safeText(room.mode, MODE_MAX_LENGTH) || "subject",
    subjectName: room.mode === "math" ? "" : safeText(subject.name, SUBJECT_MAX_LENGTH),
    questionCount: toSafeInt(bank, 0, 0),
    timeLimitSec: toSafeInt(room.timeLimitSec, 0, 0, 86400),
    language: safeText(room.language, LANGUAGE_MAX_LENGTH),
    createdAt: toMillis(room.createdAt),
    waitDeadlineAt: toMillis(room.waitDeadlineAt),
  };
}

// Past maxEntries a new code is refused and nothing is evicted: a room someone
// is sitting in is never dropped to make space for a newer one.
function upsert(directory, entry) {
  if (!directory || !(directory.entries instanceof Map)) {
    return { ok: false, reason: "invalid" };
  }
  if (!entry || typeof entry !== "object") {
    return { ok: false, reason: "invalid" };
  }

  var code = safeText(entry.code, CODE_MAX_LENGTH);
  if (!code) return { ok: false, reason: "invalid" };

  var replaced = directory.entries.has(code);
  if (!replaced && directory.entries.size >= directory.maxEntries) {
    return { ok: false, reason: "full" };
  }

  directory.entries.set(code, Object.assign({}, entry, { code: code }));
  return { ok: true, replaced: replaced };
}

function remove(directory, code) {
  if (!directory || !(directory.entries instanceof Map)) return false;
  var safeCode = safeText(code, CODE_MAX_LENGTH);
  if (!safeCode) return false;
  return directory.entries.delete(safeCode);
}

function compareEntries(a, b) {
  if (a.createdAt !== b.createdAt) return a.createdAt - b.createdAt;
  if (a.code < b.code) return -1;
  if (a.code > b.code) return 1;
  return 0;
}

// The cursor is exactly the pair the sort orders by. Anything else — an index,
// a page number, a field the sort does not follow — merges or skips a page as
// soon as two rooms share a createdAt.
function serializeCursor(entry) {
  if (!entry) return null;
  return String(toMillis(entry.createdAt)) + ":" + safeText(entry.code, CODE_MAX_LENGTH);
}

function parseCursor(value) {
  var text = String(value == null ? "" : value).trim();
  if (!text) return null;

  var separator = text.indexOf(":");
  if (separator <= 0) return null;

  var createdAt = toMillis(text.slice(0, separator));
  var code = safeText(text.slice(separator + 1), CODE_MAX_LENGTH);
  if (!createdAt || !code) return null;

  return { createdAt: createdAt, code: code };
}

function isAfterCursor(entry, cursor) {
  if (!cursor) return true;
  if (entry.createdAt !== cursor.createdAt) return entry.createdAt > cursor.createdAt;
  return entry.code > cursor.code;
}

function matchesFilters(entry, filters) {
  if (filters.mode && entry.mode !== filters.mode) return false;
  if (filters.language && entry.language !== filters.language) return false;
  if (filters.timeLimitSec !== null && entry.timeLimitSec !== filters.timeLimitSec) {
    return false;
  }
  return true;
}

function list(directory, options) {
  var result = { rooms: [], cursor: null, total: 0, dropped: [] };
  if (!directory || !(directory.entries instanceof Map)) return result;

  var opts = options && typeof options === "object" ? options : {};
  // Fails closed: without a resolver the directory cannot be reconciled against
  // `rooms`, and an unreconciled list is a list of rooms nobody can join.
  var resolveRoom = typeof opts.resolveRoom === "function" ? opts.resolveRoom : null;
  var nowMs = Number.isFinite(opts.now) && opts.now > 0 ? opts.now : Date.now();
  var limit = toSafeInt(opts.limit, DEFAULT_PAGE_SIZE, 1, MAX_PAGE_SIZE);
  var cursor = parseCursor(opts.cursor);
  var filters = {
    mode: safeText(opts.mode, MODE_MAX_LENGTH),
    language: safeText(opts.language, LANGUAGE_MAX_LENGTH),
    timeLimitSec:
      opts.timeLimitSec == null || opts.timeLimitSec === ""
        ? null
        : toSafeInt(opts.timeLimitSec, -1, -1, 86400),
  };

  var matched = [];
  directory.entries.forEach(function (entry, code) {
    var room = resolveRoom ? resolveRoom(code) : null;
    if (!isRoomListable(room, nowMs)) {
      result.dropped.push(code);
      return;
    }
    if (!matchesFilters(entry, filters)) return;
    matched.push(entry);
  });

  result.dropped.forEach(function (code) {
    directory.entries.delete(code);
  });

  matched.sort(compareEntries);
  result.total = matched.length;

  var i;
  for (i = 0; i < matched.length; i += 1) {
    if (!isAfterCursor(matched[i], cursor)) continue;
    if (result.rooms.length >= limit) {
      result.cursor = serializeCursor(result.rooms[result.rooms.length - 1]);
      break;
    }
    result.rooms.push(matched[i]);
  }

  return result;
}

module.exports = {
  VISIBILITY_PUBLIC: VISIBILITY_PUBLIC,
  DEFAULT_MAX_ENTRIES: DEFAULT_MAX_ENTRIES,
  DEFAULT_PAGE_SIZE: DEFAULT_PAGE_SIZE,
  MAX_PAGE_SIZE: MAX_PAGE_SIZE,
  ACCESS_DISABLED: ACCESS_DISABLED,
  ACCESS_UNAUTHENTICATED: ACCESS_UNAUTHENTICATED,
  ACCESS_IN_ROOM: ACCESS_IN_ROOM,
  lobbyAccessRefusal: lobbyAccessRefusal,
  createDirectory: createDirectory,
  directorySize: directorySize,
  isFull: isFull,
  isRoomListable: isRoomListable,
  buildEntry: buildEntry,
  upsert: upsert,
  remove: remove,
  list: list,
  serializeCursor: serializeCursor,
  parseCursor: parseCursor,
};
