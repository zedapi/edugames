"use strict";

const crypto = require("node:crypto");

const WINDOW_MS = 10000;
const MAX_NONCES = 10000;

function liveKey(secret, label) {
  return crypto.createHmac("sha256", secret).update(label).digest();
}

function digest(body) {
  return crypto.createHash("sha256").update(body).digest("hex");
}

function sign(key, parts) {
  return crypto.createHmac("sha256", key).update(parts.join("\n")).digest("hex");
}

function signRequest(key, call) {
  return sign(key, ["req", call.method, call.path, String(call.time), call.nonce, digest(call.body)]);
}

function signReply(key, reply) {
  return sign(key, ["res", String(reply.status), reply.nonce, digest(reply.body)]);
}

function sameSignature(given, expected) {
  if (typeof given !== "string" || !/^[0-9a-f]{64}$/.test(given)) return false;
  return crypto.timingSafeEqual(Buffer.from(given), Buffer.from(expected));
}

function createNonceBook(now) {
  const seen = new Map();
  return {
    take(nonce) {
      const at = now();
      for (const [known, until] of seen) {
        if (until > at) break;
        seen.delete(known);
      }
      if (seen.has(nonce) || seen.size >= MAX_NONCES) return false;
      seen.set(nonce, at + 2 * WINDOW_MS);
      return true;
    },
  };
}

function verifyRequest(key, book, call, now) {
  const { method, path, headers, body } = call;
  const time = Number(headers["x-live-time"]);
  const nonce = headers["x-live-nonce"];
  if (!Number.isSafeInteger(time) || Math.abs(now - time) > WINDOW_MS) return false;
  if (typeof nonce !== "string" || !/^[0-9a-f]{32}$/.test(nonce)) return false;
  if (!sameSignature(headers["x-live-signature"], signRequest(key, { method, path, time, nonce, body }))) return false;
  return book.take(nonce);
}

module.exports = { WINDOW_MS, liveKey, signRequest, signReply, sameSignature, createNonceBook, verifyRequest };
