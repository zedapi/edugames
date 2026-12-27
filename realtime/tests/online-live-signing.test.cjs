"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const { createNonceBook, liveKey, sameSignature, signReply, signRequest, verifyRequest } = require("../lib/live-signing.cjs");

const TIME = 1798400000000;
const NONCE = "00112233445566778899aabbccddeeff";
const KEY = liveKey("0123456789abcdef0123456789abcdef", "live-game:v2");
const PATH = "/internal/live/v2/rooms";
const BODY = '{"user_id":7}';
const SIGNATURE = "2829ab456acc53ed517ac5c1f048bf53f14b41b5c546be75c14fce286f39d47a";

function verdict(change = {}, book = createNonceBook(() => TIME), now = TIME) {
  const { headers, ...call } = change;
  return verifyRequest(
    KEY,
    book,
    {
      method: "POST",
      path: PATH,
      body: BODY,
      ...call,
      headers: { "x-live-time": String(TIME), "x-live-nonce": NONCE, "x-live-signature": SIGNATURE, ...headers },
    },
    now,
  );
}

test("the vectors of the contract hold", () => {
  assert.equal(signRequest(KEY, { method: "POST", path: PATH, time: TIME, nonce: NONCE, body: BODY }), SIGNATURE);
  assert.equal(
    signReply(KEY, { status: 200, nonce: NONCE, body: '{"rooms":[]}' }),
    "19d44254fcda90290b00fd7ec17f53d5a393d00ad2ece000ceab54f4a22be8e9",
  );
  assert.equal(verdict(), true);
  assert.equal(verdict({ body: Buffer.from(BODY) }), true);
});

test("a changed part, a foreign key and a broken header are refused without an error", () => {
  const changes = [
    { method: "GET" },
    { path: "/internal/live/v2/room" },
    { body: '{"user_id":8}' },
    { headers: { "x-live-time": String(TIME + 1) } },
    { headers: { "x-live-time": undefined } },
    { headers: { "x-live-nonce": NONCE.toUpperCase() } },
    { headers: { "x-live-nonce": undefined } },
    { headers: { "x-live-signature": undefined } },
    { headers: { "x-live-signature": SIGNATURE.slice(0, 63) + "\u00e9" } },
    { headers: { "x-live-signature": SIGNATURE.toUpperCase() } },
  ];
  changes.forEach((change) => assert.equal(verdict(change), false, JSON.stringify(change)));
  assert.equal(sameSignature("\u00e9".repeat(64), SIGNATURE), false);
});

test("a nonce works once, and a time outside ten seconds not at all", () => {
  const book = createNonceBook(() => TIME);
  assert.equal(verdict({}, book), true);
  assert.equal(verdict({}, book), false);
  assert.equal(verdict({}, undefined, TIME + 10000), true);
  assert.equal(verdict({}, undefined, TIME + 10001), false);
  assert.equal(verdict({}, undefined, TIME - 10001), false);
});

test("a refused signature leaves its nonce free", () => {
  const book = createNonceBook(() => TIME);
  assert.equal(verdict({ body: "{}" }, book), false);
  assert.equal(verdict({}, book), true);
});
