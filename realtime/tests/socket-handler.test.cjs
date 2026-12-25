"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const { createSocketHandler } = require("../lib/socket-handler.cjs");
const { textOf } = require("../lib/client-text.cjs");
const { buildBotConfig } = require("../lib/bot.cjs");
const { normalizeReasonCode } = require("../lib/room-report-store.cjs");

const FAILURE = { ok: false, error: "failed" };

function registered(handler, log) {
  const lines = [];
  const handlers = new Map();
  const on = createSocketHandler({ log: log || ((event, message) => lines.push([event, message])), failure: FAILURE });
  on({ on: (event, listener) => handlers.set(event, listener) }, "room:event", handler);
  return { lines, send: (...args) => handlers.get("room:event")(...args) };
}

function answers() {
  const received = [];
  return { received, ack: (value) => received.push(value) };
}

test("a thrown failure is logged by event and message and answered with the generic failure", async () => {
  const { lines, send } = registered(() => { throw new Error("broken"); });
  const { received, ack } = answers();
  await send({ note: "private text" }, ack);
  assert.deepEqual(lines, [["room:event", "broken"]]);
  assert.deepEqual(received, [{ ok: false, error: "failed" }]);
});

test("a rejected handler is logged and answered the same way", async () => {
  const { lines, send } = registered(async () => { throw new Error("later"); });
  const { received, ack } = answers();
  await send({}, ack);
  assert.deepEqual(lines, [["room:event", "later"]]);
  assert.deepEqual(received, [{ ok: false, error: "failed" }]);
});

test("an event that already answered is not answered again", async () => {
  const { lines, send } = registered((payload, reply) => {
    reply({ ok: true });
    reply({ ok: true, again: true });
    throw new Error("after the answer");
  });
  const { received, ack } = answers();
  await send({}, ack);
  assert.deepEqual(received, [{ ok: true }]);
  assert.equal(lines.length, 1);
});

test("the acknowledgement is found when the payload is left out", async () => {
  const seen = [];
  const { send } = registered((payload, reply) => {
    seen.push(payload);
    reply({ ok: true });
  });
  const { received, ack } = answers();
  await send(ack);
  await send();
  assert.deepEqual(seen, [undefined, undefined]);
  assert.deepEqual(received, [{ ok: true }]);
});

test("a log or an acknowledgement that fails does not leave the handler", async () => {
  const { send } = registered(() => { throw new Error("broken"); }, () => { throw new Error("no log"); });
  const { received, ack } = answers();
  await send({}, ack);
  assert.deepEqual(received, [{ ok: false, error: "failed" }]);
  await send({}, () => { throw new Error("no acknowledgement"); });
});

test("text is read from strings and finite numbers only", () => {
  assert.equal(textOf(" 12 "), " 12 ");
  assert.equal(textOf(12), "12");
  assert.equal(textOf(0), "0");
  for (const value of [undefined, null, true, NaN, Infinity, {}, [], ["12"], Object.create(null)]) assert.equal(textOf(value), "");
});

test("bot settings and report reasons that are not text fall back to their defaults", () => {
  const standard = buildBotConfig({});
  const nested = Object.create(null);
  assert.deepEqual(buildBotConfig({ difficulty: nested, accuracy: nested, minDelayMs: [nested], jitterMs: [] }), standard);
  assert.equal(buildBotConfig({ accuracy: "0.5" }).accuracy, 0.5);
  assert.equal(normalizeReasonCode(nested), "");
  assert.equal(normalizeReasonCode("harassment"), "harassment");
});
