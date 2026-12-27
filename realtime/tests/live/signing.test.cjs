"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { createNonceBook, liveKey, signReply, signRequest, verifyRequest } = require("../../lib/live-signing.cjs");

const key = liveKey("0123456789abcdef0123456789abcdef", "live-game:v2");
const time = 1798400000000;
const nonce = "00112233445566778899aabbccddeeff";
const call = { method: "POST", path: "/internal/live/v2/rooms", body: '{"user_id":7}' };

test("the signatures are the ones of the contract", () => {
  assert.equal(signRequest(key, { ...call, time, nonce }), "2829ab456acc53ed517ac5c1f048bf53f14b41b5c546be75c14fce286f39d47a");
  const reply = signReply(key, { status: 200, nonce, body: '{"rooms":[]}' });
  assert.equal(reply, "19d44254fcda90290b00fd7ec17f53d5a393d00ad2ece000ceab54f4a22be8e9");
});

test("a request is good once, for its own text, near its time", () => {
  const headers = {
    "x-live-time": String(time),
    "x-live-nonce": nonce,
    "x-live-signature": signRequest(key, { ...call, time, nonce }),
  };
  const check = (changes = {}, now = time) => verifyRequest(key, createNonceBook(() => now), { ...call, headers, ...changes }, now);
  assert.equal(check(), true);
  assert.deepEqual([check({}, time + 10000), check({}, time + 10001), check({}, time - 10001)], [true, false, false]);
  assert.deepEqual([check({ body: "{}" }), check({ path: "/other" }), check({ method: "PUT" })], [false, false, false]);
  assert.equal(check({ headers: { ...headers, "x-live-signature": "\u00e9".repeat(64) } }), false);
  assert.equal(check({ headers: {} }), false);
  const book = createNonceBook(() => time);
  assert.deepEqual([verifyRequest(key, book, { ...call, headers }, time), verifyRequest(key, book, { ...call, headers }, time)], [true, false]);
});
