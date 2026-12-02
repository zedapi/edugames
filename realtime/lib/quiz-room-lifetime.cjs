"use strict";

const MINUTE_MS = 60 * 1000;
const LOBBY_TTL_MS = 30 * MINUTE_MS;
const IDLE_LIMIT_MS = 20 * MINUTE_MS;
const HARD_CAP_MS = 3 * 60 * MINUTE_MS;
const EXPIRY_WARNING_MS = 3 * MINUTE_MS;

const KEEP = Object.freeze({ action: "none", reason: "", endsAt: 0, minutesLeft: 0 });

function timeOf(value) {
  const ms = Number(value);
  return Number.isFinite(ms) && ms > 0 ? ms : 0;
}

const LIMIT_MS_BY_REASON = Object.freeze({
  lobby_ttl: LOBBY_TTL_MS,
  idle_timeout: IDLE_LIMIT_MS,
  hard_cap: HARD_CAP_MS,
});

function deadlineDecision(reason, endsAt, now) {
  if (now >= endsAt) return { action: "end", reason, endsAt, minutesLeft: 0 };
  if (now >= endsAt - EXPIRY_WARNING_MS) {
    return { action: "warn", reason, endsAt, minutesLeft: Math.ceil((endsAt - now) / MINUTE_MS) };
  }

  return KEEP;
}

function roomLifetimeDecision(room, now) {
  if (room.status === "finished") return KEEP;
  const createdAt = timeOf(room.createdAt);

  if (room.status === "waiting") return deadlineDecision("lobby_ttl", createdAt + LOBBY_TTL_MS, now);

  const hardCapAt = createdAt + HARD_CAP_MS;
  const idleAt = Math.max(createdAt, timeOf(room.lastHostActionAt)) + IDLE_LIMIT_MS;

  return hardCapAt <= idleAt ? deadlineDecision("hard_cap", hardCapAt, now) : deadlineDecision("idle_timeout", idleAt, now);
}

function lifetimeLimitMinutes(reason) {
  return Math.round((LIMIT_MS_BY_REASON[reason] || 0) / MINUTE_MS);
}

function expiryWarningKey(decision) {
  return decision.action === "warn" ? decision.reason + ":" + decision.minutesLeft : "";
}

function syncExpiryWarning(room, decision, broadcast) {
  const warningKey = expiryWarningKey(decision);
  if (warningKey === (room.expiryWarningKey || "")) return false;

  room.expiryWarningKey = warningKey;
  broadcast(room);
  return true;
}

function connectedPlayerCount(room) {
  const players = room.players;
  if (!players || typeof players.values !== "function") return 0;

  let count = 0;
  for (const player of players.values()) {
    if (player && player.connected) count += 1;
  }

  return count;
}

function hostGraceMs(room, deps) {
  const base = timeOf(deps.hostDisconnectGraceMs);
  const withPlayers = timeOf(deps.hostDisconnectGraceWithPlayersMs);

  // A class waiting in the room is worth holding for; an empty room the host
  // opened and walked away from is not.
  return connectedPlayerCount(room) > 0 ? Math.max(base, withPlayers) : base;
}

function hostAwayDeadline(room, deps) {
  const host = room.host;
  const awaySince = host ? timeOf(host.disconnectedAt) : 0;

  return awaySince > 0 ? awaySince + hostGraceMs(room, deps) : 0;
}

function playedEveryQuestion(room) {
  const total = Array.isArray(room.questions) ? room.questions.length : 0;

  return total > 0 && room.status === "question_result" && Number(room.questionIndex) >= total - 1;
}

function sweepLiveRoom(room, now, deps) {
  const hostDeadline = hostAwayDeadline(room, deps);
  if (hostDeadline > 0 && now > hostDeadline) {
    if (playedEveryQuestion(room)) {
      deps.finish(room, "completed");
    } else {
      deps.finish(room, "host_disconnect_timeout");
    }

    return;
  }

  const decision = roomLifetimeDecision(room, now);
  if (decision.action === "end") {
    deps.finish(room, decision.reason);
    return;
  }

  syncExpiryWarning(room, decision, deps.broadcast);
}

function roomsToSupersede(ownedLiveRooms, maxPerIdentity) {
  const limit = Math.max(1, Math.floor(Number(maxPerIdentity)) || 1);

  return ownedLiveRooms.length >= limit ? ownedLiveRooms.slice(0, ownedLiveRooms.length - limit + 1) : [];
}

module.exports = {
  LOBBY_TTL_MS,
  hostAwayDeadline,
  playedEveryQuestion,
  IDLE_LIMIT_MS,
  HARD_CAP_MS,
  EXPIRY_WARNING_MS,
  roomLifetimeDecision,
  lifetimeLimitMinutes,
  expiryWarningKey,
  syncExpiryWarning,
  sweepLiveRoom,
  roomsToSupersede,
};
