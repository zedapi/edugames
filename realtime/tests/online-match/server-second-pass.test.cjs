"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { openMatch, started, withServer } = require("./room.cjs");

const HOST = { uid: 7, sid: "host-session" };
const GUEST = { uid: 9, sid: "guest-session" };
const MATH = { mode: "math", visibility: "private", teamName: "Host", timeLimitSec: 60, math: { operations: ["+"], difficulty: "1" } };
const codeOf = async (client, event, payload = {}) => (await client.call(event, payload)).error_code;
const newTab = (harness, identity) => harness.connect({ ...identity, roomCodeHint: "" });

async function finishedMatch(harness) {
  const match = await started(harness);
  await match.answer("host", true);
  await match.clients.guest.call("room:leave", {});
  await harness.settle();
  match.back("guest");
  return match;
}

async function rematched(harness, match) {
  await match.rematch();
  harness.elapse(3000);
  await harness.settle();
  assert.equal(match.state().phase, "play");
}

test("SEC-R1: after a refused new room and a rematch another room still needs the seat given up", withServer(async (harness) => {
  const match = await finishedMatch(harness);
  assert.equal(await codeOf(match.clients.host, "room:create", { ...MATH, teamName: "x", leaveOpenRoom: true }), "name_too_short");
  const other = newTab(harness, HOST);
  assert.equal((await other.call("room:create", MATH)).ok, true);
  await other.call("room:leave", {});
  await rematched(harness, match);
  const second = newTab(harness, HOST);
  assert.equal(await codeOf(second, "room:create", { ...MATH, leaveOpenRoom: true }), "already_in_room");
}));

test("SEC-R1: the socket that plays is refused another room", withServer(async (harness) => {
  const match = await finishedMatch(harness);
  const other = newTab(harness, HOST);
  assert.equal((await other.call("room:create", MATH)).ok, true);
  await other.call("room:leave", {});
  await rematched(harness, match);
  assert.equal(await codeOf(match.clients.host, "room:create", { ...MATH, leaveOpenRoom: true }), "already_in_room");
  assert.equal(match.state().status, "active");
}));

test("SEC-R1: with a new room in another tab the rematch is refused and no seat is doubled", withServer(async (harness) => {
  const match = await finishedMatch(harness);
  const other = newTab(harness, HOST);
  const created = await other.call("room:create", MATH);
  assert.equal(created.ok, true);
  assert.equal(await codeOf(match.clients.guest, "room:rematch:offer"), "opponent_offline");
  assert.equal(await codeOf(match.clients.host, "room:rematch:offer"), "already_in_room");
  match.back("host");
  assert.equal((await other.call("room:sync", {})).code, created.code);
  assert.equal(match.state().status, "finished");
}));

test("SEC-R1: an offer made before the other room was opened cannot be accepted", withServer(async (harness) => {
  const match = await finishedMatch(harness);
  assert.equal((await match.clients.guest.call("room:rematch:offer", {})).ok, true);
  const other = newTab(harness, GUEST);
  assert.equal((await other.call("room:create", MATH)).ok, true);
  assert.equal(await codeOf(match.clients.host, "room:rematch:accept"), "guest_left");
  assert.equal(match.state().status, "finished");
}));

test("SEC-R1: a new room closed in the second tab leaves the first tab its rematch and reload", withServer(async (harness) => {
  const match = await finishedMatch(harness);
  const other = newTab(harness, HOST);
  await other.call("room:create", MATH);
  await other.call("room:leave", {});
  await rematched(harness, match);
  match.drop("host");
  match.back("host");
  assert.equal((await match.clients.host.call("room:sync", {})).code, match.code);
  assert.equal(await codeOf(newTab(harness, HOST), "room:create", MATH), "already_in_room");
}));

const dealt = (match, side) => {
  const { question, options, seq } = match.question(side);
  return { question, options, seq };
};

test("SEC-R2: a pause takes the question of the side that dropped only", withServer(async (harness) => {
  const match = await started(harness, { set: true });
  const host = dealt(match, "host");
  const guest = dealt(match, "guest");
  match.drop("guest");
  assert.equal(match.state().spectatorQuestion, null);
  match.back("guest");
  harness.elapse(3000);
  assert.deepEqual(dealt(match, "host"), { ...host, seq: host.seq + 1 });
  assert.notEqual(dealt(match, "guest").question, guest.question);
}));

test("SEC-R2: when both drop both get another question", withServer(async (harness) => {
  const match = await started(harness, { set: true });
  const before = [dealt(match, "host").question, dealt(match, "guest").question];
  match.drop("guest");
  match.drop("host");
  match.back("guest");
  match.back("host");
  harness.elapse(3000);
  assert.notEqual(dealt(match, "host").question, before[0]);
  assert.notEqual(dealt(match, "guest").question, before[1]);
}));

test("SEC-R2: a drop during the countdown takes the question that was kept", withServer(async (harness) => {
  const match = await started(harness, { set: true });
  const host = dealt(match, "host");
  match.drop("guest");
  match.back("guest");
  match.drop("host");
  match.back("host");
  harness.elapse(3000);
  assert.notEqual(dealt(match, "host").question, host.question);
}));

async function deciding(harness) {
  const match = await started(harness);
  await match.answer("host", true);
  await match.answer("guest", true);
  harness.elapse(match.state().endsAt - harness.clock.now + 250);
  harness.elapse(2000);
  assert.equal(match.state().phase, "tiebreak");
  return match;
}

test("SEC-R2: the second drop of one side in the deciding question spends its attempt", withServer(async (harness) => {
  const match = await deciding(harness);
  const first = dealt(match, "guest");
  match.drop("guest");
  match.back("guest");
  harness.elapse(2000);
  assert.ok(dealt(match, "guest").seq > first.seq);
  match.drop("guest");
  assert.equal(match.state().status, "active");
  match.back("guest");
  harness.elapse(2000);
  assert.equal(match.sent("guest", "game:question").length, 0);
  await match.answer("host", false);
  assert.deepEqual([match.state().finishReason, match.state().winner], ["tiebreak", "draw"]);
}));

test("SEC-R2: when both have spent the attempt the match is a draw", withServer(async (harness) => {
  const match = await deciding(harness);
  await match.answer("host", false);
  for (let drop = 0; drop < 2; drop += 1) {
    match.drop("guest");
    if (match.state().status === "finished") break;
    match.back("guest");
    harness.elapse(2000);
  }
  assert.deepEqual([match.state().finishReason, match.state().winner], ["tiebreak", "draw"]);
}));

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
