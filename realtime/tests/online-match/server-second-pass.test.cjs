"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { openMatch, started, withServer } = require("./room.cjs");

const HOST = { uid: 7, sid: "host-session" };
const GUEST = { uid: 9, sid: "guest-session" };
const MATH = { mode: "math", visibility: "private", teamName: "Host", timeLimitSec: 60, math: { operations: ["+"], difficulty: "1" } };
const codeOf = async (client, event, payload = {}) => (await client.call(event, payload)).error_code;
const newTab = (harness, identity) => harness.connect({ ...identity, roomCodeHint: "" });

test("SEC-R3: a watch link is made only while the match runs or pauses", withServer(async (harness) => {
  const match = await openMatch(harness);
  assert.equal(await codeOf(match.clients.host, "room:watch:create"), "match_not_active");
  await match.join();
  assert.equal(await codeOf(match.clients.host, "room:watch:create"), "match_not_active");
  await match.start();
  assert.equal((await match.clients.host.call("room:watch:create", {})).ok, true);
  match.drop("guest");
  assert.equal((await match.clients.host.call("room:watch:create", {})).ok, true);
}));

test("SEC-R3: a removed guest cannot watch, another viewer can", withServer(async (harness) => {
  const match = await openMatch(harness);
  await match.join();
  await match.clients.host.call("room:kick", {});
  const next = harness.connect({ uid: 12 });
  await next.call("room:join", { code: match.code, teamName: "Next" });
  await match.start();
  const { token } = await match.clients.host.call("room:watch:create", {});
  for (const identity of [GUEST, { uid: 9, sid: "another" }]) {
    assert.equal(await codeOf(newTab(harness, identity), "room:watch:join", { token }), "kicked");
  }
  assert.equal((await harness.connect({ uid: 11 }).call("room:watch:join", { token })).ok, true);
}));
