"use strict";

const { createNonceBook, signReply, verifyRequest } = require("./live-signing.cjs");

const MAX_BODY = 4096;
const BODY_TIMEOUT_MS = 5000;
const FORWARDED = ["x-forwarded-for", "x-real-ip", "cf-connecting-ip"];

function ignore() {}

function isDirect(req) {
  const address = String(req.socket.remoteAddress || "");
  if (address !== "::1" && !/^(::ffff:)?127\./.test(address)) return false;
  return !FORWARDED.some((name) => name in req.headers);
}

function refuse(res, status) {
  res.writeHead(status, { "Content-Type": "text/plain; charset=utf-8", Connection: "close" });
  res.end("Refused");
}

function readBody(raw) {
  try {
    const body = JSON.parse(raw.toString("utf8"));
    return body && typeof body === "object" && !Array.isArray(body) ? body : null;
  } catch (_) {
    return null;
  }
}

function createLiveCalls({ key, now, answers, fail }) {
  const nonces = createNonceBook(now);

  function outcome(answer, raw) {
    const body = readBody(raw);
    if (!body) return [400, { error: "bad_request" }];
    try {
      return answer(body);
    } catch (error) {
      fail(error);
      return [500, { error: "failed" }];
    }
  }

  function reply(req, res, raw) {
    const call = { method: req.method, path: req.url, headers: req.headers, body: raw };
    if (!verifyRequest(key, nonces, call, now())) {
      refuse(res, 403);
      return;
    }
    const [status, payload] = outcome(answers.get(req.url), raw);
    const body = JSON.stringify(payload);
    res.writeHead(status, {
      "Content-Type": "application/json; charset=utf-8",
      "Cache-Control": "no-store",
      "X-Live-Signature": signReply(key, { status, nonce: req.headers["x-live-nonce"], body }),
    });
    res.end(body);
  }

  return function handle(req, res) {
    if (!answers.has(req.url)) return false;
    req.on("error", ignore);
    res.on("error", ignore);
    if (req.method !== "POST" || !isDirect(req)) {
      refuse(res, 403);
      return true;
    }

    const chunks = [];
    let size = 0;
    const timer = setTimeout(() => res.destroy(), BODY_TIMEOUT_MS);
    req.on("close", () => clearTimeout(timer));
    req.on("data", (chunk) => {
      if (size > MAX_BODY) return;
      size += chunk.length;
      if (size > MAX_BODY) refuse(res, 413);
      else chunks.push(chunk);
    });
    req.on("end", () => {
      clearTimeout(timer);
      if (size > MAX_BODY) return;
      try {
        reply(req, res, Buffer.concat(chunks));
      } catch (error) {
        fail(error);
        res.destroy();
      }
    });
    return true;
  };
}

module.exports = { createLiveCalls };
