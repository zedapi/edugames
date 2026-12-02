"use strict";

const crypto = require("crypto");

function parseSignedSocketToken(rawToken, options) {
  const token = String(rawToken || "").trim();
  const secret = String(options && options.secret ? options.secret : "");
  const expectedAudience = String(options && options.audience ? options.audience : "");
  const expectedPurpose = String(options && options.purpose ? options.purpose : "socket-auth");
  const maxTtlSeconds = Number(options && options.maxTtlSeconds) || 300;
  const clockSkewSeconds = Number(options && options.clockSkewSeconds) || 60;
  const currentTime = Number(options && options.nowSec) || Math.floor(Date.now() / 1000);

  if (!token || !secret || !expectedAudience) return null;
  const parts = token.split(".");
  if (parts.length !== 2 || !parts[0] || !parts[1]) return null;

  const expected = crypto.createHmac("sha256", secret).update(parts[0]).digest("hex");
  const supplied = String(parts[1]);
  if (!/^[0-9a-f]{64}$/.test(supplied)) return null;
  if (!crypto.timingSafeEqual(Buffer.from(supplied), Buffer.from(expected))) return null;

  let payload;
  try {
    payload = JSON.parse(Buffer.from(parts[0].replace(/-/g, "+").replace(/_/g, "/"), "base64").toString("utf8"));
  } catch (_) {
    return null;
  }

  const iat = Number(payload && payload.iat);
  const exp = Number(payload && payload.exp);
  const uid = Number(payload && payload.uid) || 0;
  const sid = String(payload && payload.sid ? payload.sid : "").trim();
  const nonce = String(payload && payload.nonce ? payload.nonce : "").trim();

  if (!Number.isInteger(iat) || !Number.isInteger(exp)) return null;
  if (iat <= 0 || iat > currentTime + clockSkewSeconds) return null;
  if (exp <= currentTime || exp <= iat || exp - iat > maxTtlSeconds) return null;
  if (payload.aud !== expectedAudience || payload.purpose !== expectedPurpose) return null;
  if (!nonce || nonce.length > 128 || !sid || sid.length > 128) return null;
  if (uid > 0 && !sid) return null;

  return payload;
}

// Support-queue capability is resolved server-side (real Laravel permission check)
// at token-mint time and signed into the payload. It is NOT the generic `role`
// claim: a staff member with `admin.access` but without support.view/reply/assign
// must never read another user's ticket.
function sessionSupportAdmin(payload) {
  const value = payload && payload.support_admin;

  return value === true || value === 1 || value === "1";
}

// Fail-closed support-ticket authorization: only the ticket owner or a session
// holding the support-queue capability may access a ticket.
function authorizeSupportTicket(ticketUserId, session) {
  const uid = Number(session && session.uid) || 0;
  if (uid <= 0) {
    return { ok: false, code: "unauthorized" };
  }

  const isAdmin = !!(session && session.supportAdmin);
  const ownerId = Number(ticketUserId) || 0;
  if (!isAdmin && ownerId !== uid) {
    return { ok: false, code: "forbidden" };
  }

  return { ok: true, isAdmin: isAdmin };
}

// A refreshed socket token may only extend the lifetime of the identity that
// already owns the connection; it must never swap user, session or guest id.
function sameSocketIdentity(current, next) {
  if (!current || !next) return false;

  const currentUid = Number(current.uid) || 0;
  const nextUid = Number(next.uid) || 0;
  if (currentUid !== nextUid) return false;

  if (String(current.sid || "").trim() !== String(next.sid || "").trim()) return false;
  if (String(current.gid || "").trim() !== String(next.gid || "").trim()) return false;

  return true;
}

// `sid` is hash_hmac(sha256, session id, token secret) from OnlineGameService::sessionDigest().
async function sessionIsActive(dbPool, session, secret) {
  const uid = Number(session && session.uid) || 0;
  const sid = String(session && session.sid ? session.sid : "").trim();
  const key = String(secret || "");
  if (uid <= 0) return true;
  if (!sid || !key) return false;

  const [rows] = await dbPool.execute(
    "SELECT id FROM sessions WHERE user_id = ? ORDER BY last_activity DESC LIMIT 50",
    [uid],
  );
  if (!Array.isArray(rows)) return false;

  const claim = Buffer.from(sid);
  for (const row of rows) {
    const id = String(row && row.id ? row.id : "");
    if (!id) continue;
    const expected = Buffer.from(crypto.createHmac("sha256", key).update(id).digest("hex"));
    if (expected.length === claim.length && crypto.timingSafeEqual(expected, claim)) return true;
  }

  return false;
}

// The one token this side mints rather than verifies. It carries a single subject id and nothing
// else, so a leaked grant reads that subject's room media and can reach no other subject and no
// other capability; `MediaImageController` still checks the asset belongs to the subject named here.
function buildRoomMediaGrant(subjectId, options) {
  const subject = Number(subjectId);
  const secret = String(options && options.secret ? options.secret : "");
  const audience = String(options && options.audience ? options.audience : "");
  const ttlSeconds = Number(options && options.ttlSeconds) || 0;
  const now = Number(options && options.nowSec) || Math.floor(Date.now() / 1000);

  if (!Number.isInteger(subject) || subject <= 0) return "";
  if (!secret || !audience || ttlSeconds <= 0) return "";

  const payload = {
    iat: now,
    exp: now + ttlSeconds,
    nonce: crypto.randomBytes(8).toString("hex"),
    aud: audience,
    purpose: "room-media",
    subject,
  };

  const part = Buffer.from(JSON.stringify(payload), "utf8")
    .toString("base64")
    .replace(/\+/g, "-")
    .replace(/\//g, "_")
    .replace(/=+$/, "");

  return part + "." + crypto.createHmac("sha256", secret).update(part).digest("hex");
}

module.exports = {
  parseSignedSocketToken,
  buildRoomMediaGrant,
  sameSocketIdentity,
  sessionIsActive,
  sessionSupportAdmin,
  authorizeSupportTicket,
};
