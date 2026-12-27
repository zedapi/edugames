"use strict";

const crypto = require("node:crypto");
const { liveKey, sameSignature, signReply, signRequest } = require("../../../lib/live-signing.cjs");

function signedHeaders(options) {
  const { secret, method, path, body = "", label = "live-control:v2", time = Date.now() } = options;
  const nonce = options.nonce || crypto.randomBytes(16).toString("hex");
  const signature = signRequest(liveKey(secret, label), { method, path, time, nonce, body });
  return { "X-Live-Time": String(time), "X-Live-Nonce": nonce, "X-Live-Signature": signature };
}

async function signedCall(base, options) {
  const { secret, method = "GET", path, body, label = "live-control:v2" } = options;
  const headers = signedHeaders({ ...options, method, body: body || "" });
  const answer = await fetch(base + path, { method, headers, body });
  const bytes = Buffer.from(await answer.arrayBuffer());
  const expected = signReply(liveKey(secret, label), { status: answer.status, nonce: headers["X-Live-Nonce"], body: bytes });
  const signed = sameSignature(answer.headers.get("x-live-signature"), expected);
  return { status: answer.status, type: answer.headers.get("content-type"), signed, bytes, json: () => JSON.parse(bytes.toString("utf8")) };
}

module.exports = { signedCall, signedHeaders };
