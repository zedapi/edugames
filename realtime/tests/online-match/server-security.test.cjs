"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { openMatch, started, withServer } = require("./room.cjs");
const { withHarness, finished, pass } = require("./server-finished.cjs");

const HOST = { uid: 7, sid: "host-session" };
const MATH = { mode: "math", visibility: "private", teamName: "Host", timeLimitSec: 60, math: { operations: ["+"], difficulty: "1" } };
const codeOf = async (client, event, payload) => (await client.call(event, payload)).error_code;

const MUTED_GUEST = (match) => ({ uid: 9, sid: "guest-session", roomCodeHint: match.code, muted: true });

async function swapForever(harness, match, forMs) {
  for (let spent = 0; spent < forMs && match.state().status === "paused"; spent += 1000) {
    harness.connect(MUTED_GUEST(match));
    await pass(harness, 1000);
  }
}

test("SEC-01: a player who swaps sockets during the question is charged until the pause ends", withServer(async (harness) => {
  const match = await started(harness, { timeLimitSec: 0 });
  match.drop("guest");
  await swapForever(harness, match, 46000);
  assert.equal(match.state().status, "paused");
  await swapForever(harness, match, 100000);
  assert.deepEqual([match.state().status, match.state().finishReason, match.state().winner], ["finished", "disconnect", "host"]);
}));

test("SEC-01: a socket that never answers and reconnects spends the budget of its own side only", withServer(async (harness) => {
  const match = await started(harness, { timeLimitSec: 0 });
  match.drop("guest");
  let rounds = 0;
  while (match.state().status === "paused" && rounds < 200) {
    harness.connect(MUTED_GUEST(match));
    await pass(harness, 2000);
    rounds += 1;
  }
  assert.deepEqual([match.state().status, match.state().winner], ["finished", "host"]);
  assert.ok(rounds > 40 && rounds < 80, String(rounds));
}));

test("SEC-01: the side that waits and answers is never charged, an honest return costs at most the question", withServer(async (harness) => {
  const match = await started(harness, { timeLimitSec: 0 });
  for (let turn = 0; turn < 20; turn += 1) {
    match.drop("guest");
    harness.elapse(1000);
    match.clients.host.mute();
    match.back("guest");
    harness.elapse(2000);
    await harness.settle();
    match.back("host");
    harness.elapse(5000);
    if (match.state().status === "finished") break;
  }
  assert.notEqual(match.state().winner, "guest");
}));

test("SEC-01: the socket that was asked is the one that is dropped", withServer(async (harness) => {
  const match = await started(harness);
  match.drop("host");
  match.clients.guest.mute();
  const asked = match.clients.guest;
  match.back("host");
  const second = harness.connect({ uid: 9, sid: "guest-session", roomCodeHint: match.code });
  harness.elapse(2000);
  await harness.settle();
  assert.deepEqual([asked.connected(), second.connected()], [false, true]);
}));

test("SEC-02: one account makes 20 rooms in 10 minutes and no more, a repeated request does not count", () =>
  withHarness({}, async (harness) => {
    const make = async (sid, extra = {}) => {
      const tab = harness.connect({ uid: 7, sid, roomCodeHint: "" });
      return tab.call("room:create", { ...MATH, ...extra });
    };
    for (let made = 0; made < 19; made += 1) assert.equal((await make("s" + made)).ok, true, String(made));
    const last = await make("last", { requestId: "r" });
    assert.equal(last.ok, true);
    for (let again = 0; again < 5; again += 1) assert.equal((await make("last", { requestId: "r" })).recovered, true);
    assert.equal((await make("other")).error_code, "rate_limited");
    harness.advance(600000);
    assert.equal((await make("later")).ok, true);
  }));

test("SEC-02: an address makes 300 rooms in 10 minutes, an IPv6 address counts as its /64 (SEC-05)", () =>
  withHarness({}, async (harness) => {
    let uid = 1000;
    const make = async (ip) => (await harness.connect({ uid: (uid += 1), ip }).call("room:create", MATH));
    for (let made = 0; made < 300; made += 1) assert.equal((await make("2001:db8:1:2::" + (made + 1).toString(16))).ok, true, String(made));
    assert.equal((await make("2001:db8:1:2:ffff::1")).error_code, "rate_limited");
    assert.equal((await make("2001:db8:1:3::1")).ok, true);
  }));

test("SEC-02: five taken codes raise one alert a minute", () => {
  const db = async (sql) => (sql.startsWith("SELECT 1 FROM online_game_rooms ") ? [[{ 1: 1 }]] : undefined);
  return withHarness({ db }, async (harness) => {
    const alerts = () => harness.logs.filter((line) => line.startsWith("[online-game:alert]")).length;
    for (const uid of [1, 2]) assert.equal(await codeOf(harness.connect({ uid }), "room:create", MATH), "server_error");
    assert.equal(alerts(), 1);
    harness.advance(60000);
    assert.equal(await codeOf(harness.connect({ uid: 3 }), "room:create", MATH), "server_error");
    assert.equal(alerts(), 2);
  });
});

test("SEC-03: a repeated requestId during another match gives no second seat", withServer(async (harness) => {
  const first = harness.connect({ ...HOST, roomCodeHint: "" });
  const created = await first.call("room:create", { ...MATH, requestId: "r-1" });
  assert.equal(created.ok, true);
  const friend = harness.connect({ uid: 11 });
  const theirs = await friend.call("room:create", MATH);
  const tab = harness.connect({ ...HOST, roomCodeHint: "" });
  assert.equal((await tab.call("room:join", { code: theirs.code, teamName: "Host", leaveOpenRoom: true })).ok, true);
  await friend.call("room:start", {});
  const again = await tab.call("room:create", { ...MATH, requestId: "r-1" });
  assert.equal(again.ok, false);
}));

test("SEC-03: a repeated requestId while the same person plays elsewhere is refused", withServer(async (harness) => {
  const match = await openMatch(harness);
  const first = harness.connect({ ...HOST, roomCodeHint: "" });
  await match.clients.host.call("room:leave", {});
  const created = await first.call("room:create", { ...MATH, requestId: "r-2" });
  const friend = harness.connect({ uid: 11 });
  const theirs = await friend.call("room:create", MATH);
  const tab = harness.connect({ ...HOST, roomCodeHint: "" });
  await tab.call("room:join", { code: theirs.code, teamName: "Host", leaveOpenRoom: true });
  await friend.call("room:start", {});
  assert.equal((await first.call("room:create", { ...MATH, requestId: "r-2" })).ok, false);
  assert.notEqual(created.code, theirs.code);
}));

test("SEC-03: a finished room is not offered for a requestId", withServer(async (harness) => {
  const host = harness.connect({ ...HOST, roomCodeHint: "" });
  const created = await host.call("room:create", { ...MATH, requestId: "r-3" });
  await harness.connect({ uid: 9 }).call("room:join", { code: created.code, teamName: "Guest" });
  await host.call("room:start", {});
  harness.elapse(3000);
  await host.call("room:leave", {});
  await harness.settle();
  const tab = harness.connect({ ...HOST, roomCodeHint: "" });
  const again = await tab.call("room:create", { ...MATH, requestId: "r-3" });
  assert.deepEqual([again.ok, again.recovered, again.code === created.code], [true, undefined, false]);
}));

test("SEC-03: a hint does not seat a second tab while the person sits in another room", withServer(async (harness) => {
  const match = await openMatch(harness);
  await match.join();
  match.drop("host");
  const elsewhere = harness.connect({ ...HOST, roomCodeHint: "" });
  assert.equal((await elsewhere.call("room:create", { ...MATH, leaveOpenRoom: true })).ok, true);
  const old = harness.connect({ ...HOST, roomCodeHint: match.code });
  assert.equal(await codeOf(old, "room:start", {}), "host_only");
}));

test("SEC-03: an opponent back beside a seat without a socket starts no loop, the seat is away", withServer(async (harness) => {
  const match = await started(harness, { timeLimitSec: 0 });
  match.drop("guest");
  match.clients.host.vanish();
  const asked = () => harness.emitted.filter((entry) => entry.event === "room:alive").length;
  const before = asked();
  match.back("guest");
  await harness.settle();
  assert.deepEqual([match.state().status, match.state().players.host.connected], ["paused", false]);
  assert.equal(asked(), before + 1);
  await pass(harness, 45000);
  assert.equal(asked(), before + 1);
  assert.deepEqual([match.state().status, match.state().winner], ["finished", "guest"]);
}));

test("SEC-04: hidden characters do not pass the filter and a name needs two letters or digits", withServer(async (harness) => {
  const host = harness.connect({ uid: 7 });
  const create = async (teamName) => {
    harness.clock.now += 20000;
    return host.call("room:create", { ...MATH, teamName });
  };
  for (const name of ["\u200B\u200B\u200B", "\u3164\u3164", "\u2800\u2800", "a\u3164", "..", "o'", "\u{E0041}\u{E0042}"]) {
    assert.equal((await create(name)).error_code, "name_too_short", JSON.stringify(name));
  }
  for (const name of ["Ja\u200Blab", "Ja\u00ADlab", "Ja\u034Flab", "\uFF26\uFF55\uFF43\uFF4B"]) {
    assert.equal((await create(name)).error_code, "name_not_allowed", JSON.stringify(name));
  }
  const kept = "O\u00B4g\u02BBil O\u2019ktam";
  assert.equal((await create(kept)).state.players.host.name, kept);
}));

test("SEC-05: codes are looked up from one address 200 times a minute, whichever way", () =>
  withHarness({}, async (harness) => {
    const events = ["room:resolve", "room:join", "room:return"];
    for (let sent = 0; sent < 200; sent += 1) {
      const client = harness.connect({ uid: 100 + sent, ip: "2001:db8:9:9::" + (sent + 1).toString(16) });
      assert.notEqual(await codeOf(client, events[sent % 3], { code: "000000" }), "rate_limited", String(sent));
    }
    for (const event of events) assert.equal(await codeOf(harness.connect({ ip: "2001:db8:9:9::abcd" }), event, { code: "000000" }), "rate_limited", event);
    assert.notEqual(await codeOf(harness.connect({ ip: "2001:db8:9:a::1" }), "room:resolve", { code: "000000" }), "rate_limited");
  }));

test("SEC-06: a player never gets the spectator fields, also after the end; a viewer does", () =>
  withHarness({}, async (harness) => {
    const match = await openMatch(harness);
    await match.join();
    await match.start();
    const { token } = await match.clients.host.call("room:watch:create", {});
    const viewer = harness.connect({ uid: 11 });
    assert.equal((await viewer.call("room:watch:join", { token })).ok, true);
    await match.turn("host", true);
    harness.elapse(61000);
    await harness.settle();
    const toRoom = match.toRoom("room:state");
    assert.ok(toRoom.length > 0);
    for (const state of [...toRoom, (await match.clients.guest.call("room:sync", {})).state]) {
      assert.deepEqual([state.spectatorQuestion, state.spectatorQuestions], [null, null]);
    }
    assert.ok((await viewer.call("room:sync", {})).state.spectatorQuestions);
  }));

test("SEC-01: a side that never dropped and swaps during the question is charged too", withServer(async (harness) => {
  const match = await started(harness, { timeLimitSec: 0 });
  match.drop("host");
  match.clients.guest.mute();
  match.back("host");
  await swapForever(harness, match, 150000);
  assert.deepEqual([match.state().status, match.state().winner], ["finished", "host"]);
}));

test("SEC-01: the side that answered stops being charged while the other one stalls", withServer(async (harness) => {
  const match = await started(harness, { timeLimitSec: 0 });
  match.drop("guest");
  match.clients.host.mute();
  match.back("guest");
  for (let round = 0; round < 100 && match.state().status === "paused"; round += 1) {
    harness.connect({ ...HOST, roomCodeHint: match.code, muted: true });
    await pass(harness, 2000);
  }
  assert.deepEqual([match.state().status, match.state().winner], ["finished", "guest"]);
}));

test("SEC-03: a hint of a finished room seats nobody while the person holds an open one", withServer(async (harness) => {
  const match = await started(harness);
  await match.clients.guest.call("room:leave", {});
  await harness.settle();
  const tab = harness.connect({ ...HOST, roomCodeHint: "" });
  assert.equal((await tab.call("room:create", MATH)).ok, true);
  const old = harness.connect({ ...HOST, roomCodeHint: match.code });
  assert.equal(await codeOf(old, "room:sync", {}), "not_in_room");
}));

test("SEC-03: a tab that still sits in a finished room is not moved by a repeated requestId", withServer(async (harness) => {
  const match = await started(harness);
  await match.clients.guest.call("room:leave", {});
  await harness.settle();
  const tab = harness.connect({ ...HOST, roomCodeHint: "" });
  assert.equal((await tab.call("room:create", { ...MATH, requestId: "r-9" })).ok, true);
  assert.equal(await codeOf(match.clients.host, "room:create", { ...MATH, requestId: "r-9" }), "already_in_room");
}));
