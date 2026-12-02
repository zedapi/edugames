"use strict";

const assert = require("node:assert/strict");
const crypto = require("node:crypto");
const test = require("node:test");
const {
  parseSignedSocketToken,
  sameSocketIdentity,
  sessionIsActive,
  sessionSupportAdmin,
  authorizeSupportTicket,
} = require("../lib/socket-token.cjs");

const SECRET = "socket-token-test-secret";
const NOW = 1783929600;

function sign(overrides) {
  const payload = {
    uid: 7,
    sid: "session-abc",
    gid: "",
    iat: NOW,
    exp: NOW + 300,
    nonce: "nonce-123",
    aud: "online-game",
    purpose: "socket-auth",
    ...overrides,
  };
  const encoded = Buffer.from(JSON.stringify(payload)).toString("base64url");
  const signature = crypto.createHmac("sha256", SECRET).update(encoded).digest("hex");

  return encoded + "." + signature;
}

function verify(token, audience = "online-game") {
  return parseSignedSocketToken(token, {
    secret: SECRET,
    audience,
    purpose: "socket-auth",
    maxTtlSeconds: 300,
    nowSec: NOW,
  });
}

test("accepts a short-lived token bound to the expected audience and purpose", () => {
  assert.equal(verify(sign({})).sid, "session-abc");
});

test("rejects expired, future-issued, overlong and inverted token lifetimes", () => {
  assert.equal(verify(sign({ exp: NOW })), null);
  assert.equal(verify(sign({ iat: NOW + 61, exp: NOW + 120 })), null);
  assert.equal(verify(sign({ exp: NOW + 301 })), null);
  assert.equal(verify(sign({ exp: NOW - 1 })), null);
});

test("rejects missing session, nonce, wrong audience and wrong purpose", () => {
  assert.equal(verify(sign({ sid: "" })), null);
  assert.equal(verify(sign({ nonce: "" })), null);
  assert.equal(verify(sign({ aud: "online-quiz" })), null);
  assert.equal(verify(sign({ purpose: "spectator-share" })), null);
});

test("rejects a 64-char signature whose byte length differs without throwing", () => {
  const encoded = sign({}).split(".")[0];
  const multibyte = encoded + "." + "a".repeat(63) + "\u00e9";

  assert.equal(multibyte.split(".")[1].length, 64);
  assert.doesNotThrow(() => verify(multibyte));
  assert.equal(verify(multibyte), null);
  assert.equal(verify(encoded + "." + "z".repeat(64)), null);
  assert.equal(verify(encoded + "." + "a".repeat(65)), null);
});

test("still accepts a valid lowercase hex signature after the format guard", () => {
  const token = sign({});
  const [encoded, signature] = token.split(".");

  assert.match(signature, /^[0-9a-f]{64}$/);
  assert.equal(verify(token).uid, 7);
  assert.equal(verify(encoded + "." + signature.toUpperCase()), null);
});

test("support_admin capability is only trusted when explicitly true", () => {
  assert.equal(sessionSupportAdmin({ support_admin: true }), true);
  assert.equal(sessionSupportAdmin({ support_admin: 1 }), true);
  assert.equal(sessionSupportAdmin({ support_admin: "1" }), true);
  assert.equal(sessionSupportAdmin({ support_admin: false }), false);
  assert.equal(sessionSupportAdmin({ role: "admin" }), false);
  assert.equal(sessionSupportAdmin({}), false);
  assert.equal(sessionSupportAdmin(null), false);
});

test("support-ticket authorization ignores role and trusts only the scoped capability", () => {
  // Owner may always access their own ticket.
  assert.deepEqual(authorizeSupportTicket(7, { uid: 7, supportAdmin: false }), {
    ok: true,
    isAdmin: false,
  });

  // Staff with admin.access (role=admin) but no support-queue capability must be
  // forbidden on another user's ticket — the H-01 privilege-escalation fix.
  assert.equal(
    authorizeSupportTicket(999, { uid: 7, role: "admin", supportAdmin: false }).ok,
    false,
  );
  assert.equal(
    authorizeSupportTicket(999, { uid: 7, role: "admin", supportAdmin: false }).code,
    "forbidden",
  );

  // A real support agent (scoped capability) may access any ticket.
  assert.deepEqual(authorizeSupportTicket(999, { uid: 7, supportAdmin: true }), {
    ok: true,
    isAdmin: true,
  });

  // Guests / unauthenticated sessions are rejected.
  assert.equal(authorizeSupportTicket(999, { uid: 0, supportAdmin: true }).code, "unauthorized");
});

test("a refreshed token may only extend the identity that already owns the socket", () => {
  const current = { uid: 7, sid: "session-abc", gid: "", exp: NOW + 300 };

  assert.equal(
    sameSocketIdentity(current, { uid: 7, sid: "session-abc", gid: "", exp: NOW + 600 }),
    true,
  );
  assert.equal(sameSocketIdentity(current, { uid: 8, sid: "session-abc", gid: "" }), false);
  assert.equal(sameSocketIdentity(current, { uid: 7, sid: "session-xyz", gid: "" }), false);
  assert.equal(sameSocketIdentity(current, { uid: 7, sid: "session-abc", gid: "g-1" }), false);
  assert.equal(sameSocketIdentity(current, null), false);
  assert.equal(sameSocketIdentity(null, current), false);

  const guest = { uid: 0, sid: "session-guest", gid: "guest-1" };
  assert.equal(sameSocketIdentity(guest, { uid: 0, sid: "session-guest", gid: "guest-1" }), true);
  assert.equal(sameSocketIdentity(guest, { uid: 0, sid: "session-guest", gid: "guest-2" }), false);
  assert.equal(sameSocketIdentity(guest, { uid: 5, sid: "session-guest", gid: "guest-1" }), false);
});

function digest(sessionId, secret = SECRET) {
  return crypto.createHmac("sha256", secret).update(sessionId).digest("hex");
}

test("checks authenticated session revocation against the database", async () => {
  const activePool = { execute: async () => [[{ id: "session-abc" }]] };
  const revokedPool = { execute: async () => [[]] };
  const session = { uid: 7, sid: digest("session-abc") };

  assert.equal(await sessionIsActive(activePool, session, SECRET), true);
  assert.equal(await sessionIsActive(revokedPool, session, SECRET), false);
  assert.equal(await sessionIsActive(revokedPool, { uid: 0, sid: "guest" }, SECRET), true);
  assert.equal(await sessionIsActive(activePool, { uid: 7, sid: "" }, SECRET), false);
});

test("accepts the sid digest of one of the user's stored session ids and nothing else", async () => {
  const pool = { execute: async () => [[{ id: "session-phone" }, { id: "session-laptop" }]] };

  assert.equal(await sessionIsActive(pool, { uid: 7, sid: digest("session-laptop") }, SECRET), true);
  assert.equal(await sessionIsActive(pool, { uid: 7, sid: digest("session-foreign") }, SECRET), false);
  assert.equal(await sessionIsActive(pool, { uid: 7, sid: digest("session-laptop", "other") }, SECRET), false);
  assert.equal(await sessionIsActive(pool, { uid: 7, sid: digest("session-laptop", "") }, ""), false);
});

test("rejects the raw session id as a claim even when the row exists", async () => {
  const pool = { execute: async () => [[{ id: "session-laptop" }]] };

  assert.equal(await sessionIsActive(pool, { uid: 7, sid: "session-laptop" }, SECRET), false);
});
