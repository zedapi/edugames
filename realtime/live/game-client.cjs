"use strict";

const crypto = require("node:crypto");
const { liveKey, sameSignature, signReply, signRequest } = require("../lib/live-signing.cjs");

const TIMEOUT_MS = 1500;
const PING_MS = 500;
const MAX_ANSWER_BYTES = 65536;
const BASE = "/internal/live/v2";
const NO_ROOM = "0".repeat(32);
const REFUSALS = ["room_gone", "people_changed", "too_long", "stale"];
const TICKET = /^[A-Za-z0-9_-]{43}$/;

function createGameClient(options) {
  const { now, port, secret } = options;
  const request = options.fetch || fetch;
  const key = liveKey(secret, "live-game:v2");
  let queue = Promise.resolve();

  async function send(name, fields, timeout) {
    const path = BASE + name;
    const body = JSON.stringify(fields);
    const time = now();
    const nonce = crypto.randomBytes(16).toString("hex");
    try {
      if (!port) throw new Error("no port");
      const response = await request("http://127.0.0.1:" + port + path, {
        method: "POST",
        headers: {
          "Content-Type": "application/json",
          "X-Live-Time": String(time),
          "X-Live-Nonce": nonce,
          "X-Live-Signature": signRequest(key, { method: "POST", path, time, nonce, body }),
        },
        body,
        redirect: "error",
        signal: AbortSignal.timeout(timeout),
      });
      const answer = Buffer.from(await response.arrayBuffer());
      const expected = signReply(key, { status: response.status, nonce, body: answer });
      if (answer.length > MAX_ANSWER_BYTES || !sameSignature(response.headers.get("x-live-signature"), expected)) throw new Error("unsigned");
      return { status: response.status, body: JSON.parse(answer.toString("utf8")) };
    } catch (_) {
      throw new Error("unreachable");
    }
  }

  function inOrder(work) {
    const mine = queue.then(work);
    queue = mine.catch(() => {});
    return mine;
  }

  return {
    ticket: (fields) =>
      inOrder(async () => {
        const { status, body } = await send("/ticket", fields, TIMEOUT_MS);
        if (status === 200 && body && TICKET.test(body.ticket)) return { ticket: body.ticket };
        if (body && REFUSALS.includes(body.error)) return { refused: body.error };
        throw new Error("unreachable");
      }),
    revoke: (sessionId) =>
      inOrder(async () => {
        if ((await send("/revoke", { session_id: sessionId }, TIMEOUT_MS)).status !== 200) throw new Error("unreachable");
      }),
    answers: () =>
      send("/room", { room: NO_ROOM }, PING_MS).then(
        ({ status }) => status === 404,
        () => false,
      ),
  };
}

module.exports = { createGameClient };
