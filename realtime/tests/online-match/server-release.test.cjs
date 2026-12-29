"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const crypto = require("node:crypto");
const { loadGameServer } = require("../support/game-server-harness.cjs");
const { openMatch, started, withServer } = require("./room.cjs");
const { createDemoMatch } = require("../../live/demo-source.cjs");

const HOST = { uid: 7, sid: "host-session" };
const MATH = { mode: "math", visibility: "private", teamName: "Host", timeLimitSec: 600, math: { operations: ["+"], difficulty: "1" } };
const codeOf = async (client, event, payload = {}) => (await client.call(event, payload)).error_code;
const newTab = (harness, identity) => harness.connect({ ...identity, roomCodeHint: "" });
const own = (match, side) => match.sent(side, "room:state").at(-1);
const absence = async (match, side) => (await match.clients[side].call("room:sync", {})).state.absenceMs;
const countdown = (match) => match.toRoom("match:countdown").at(-1);
const printed = (harness, tag) =>
  harness.prints.filter((line) => line.startsWith(tag + " ")).map((line) => JSON.parse(line.slice(tag.length + 1)));

function away(harness, match, side, ms) {
  match.drop(side);
  harness.elapse(ms);
  match.back(side);
}

test("SR-05: a bot match whose creator changes pages starts, not resumes, with a whole budget", withServer(async (harness) => {
  const match = await openMatch(harness, { bot: { difficulty: "2" }, timeLimitSec: 600 });
  match.drop("host");
  harness.elapse(1000);
  match.back("host");
  assert.equal(countdown(match).why, "start");
  harness.elapse(2999);
  assert.equal(match.sent("host", "game:question").length, 0);
  harness.elapse(1);
  assert.equal(match.sent("host", "game:question").length, 1);
  for (const ms of [44000, 44000, 37000]) {
    away(harness, match, "host", ms);
    harness.elapse(3000);
  }
  assert.equal(match.state().status, "active");
}));

test("SR-05: a rematch before its first question starts again with why start", withServer(async (harness) => {
  const match = await started(harness);
  await match.answer("host", true);
  await match.clients.guest.call("room:leave", {});
  await harness.settle();
  match.back("guest");
  await match.rematch();
  away(harness, match, "guest", 1000);
  assert.equal(countdown(match).why, "start");
}));
