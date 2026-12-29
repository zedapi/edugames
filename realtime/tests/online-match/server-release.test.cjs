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

test("SR-05: the time away before the first question adds up to 45 seconds at most", withServer(async (harness) => {
  const match = await openMatch(harness, { timeLimitSec: 600 });
  await match.join();
  await match.clients.host.call("room:start", {});
  away(harness, match, "guest", 30000);
  assert.equal(await absence(match, "guest"), 15000);
  match.drop("guest");
  assert.equal(match.state().pausedUntil, harness.clock.now + 15000);
  harness.elapse(14999);
  assert.equal(match.state().status, "paused");
  harness.elapse(1);
  assert.deepEqual([match.state().status, match.state().finishReason, match.state().winner], ["finished", "disconnect", "host"]);
}));

test("SR-05: a guest who drops and returns at once cannot hold the countdown for ever", withServer(async (harness) => {
  const match = await openMatch(harness, { timeLimitSec: 600 });
  await match.join();
  await match.clients.host.call("room:start", {});
  const startedAt = harness.clock.now;
  let drops = 0;
  while (drops < 20 && match.state().status !== "finished") {
    harness.elapse(2900);
    match.drop("guest");
    harness.elapse(1);
    drops += 1;
    if (match.state().status !== "finished") match.back("guest");
  }
  assert.ok(drops < 20, String(drops));
  assert.deepEqual([match.state().finishReason, match.state().winner], ["disconnect", "host"]);
  assert.ok(harness.clock.now - startedAt <= 17 * 2901, String(harness.clock.now - startedAt));
  assert.equal(match.sent("host", "game:question").length, 0);
}));

test("SEC-12: an offer survives a replaced silent socket only until its twenty seconds", withServer(async (harness) => {
  const match = await started(harness);
  await match.answer("host", true);
  await match.clients.guest.call("room:leave", {});
  await harness.settle();
  match.back("guest");
  await match.clients.host.call("room:rematch:offer", {});
  match.clients.host.mute();
  const reply = match.clients.guest.call("room:rematch:accept", {});
  match.back("host");
  harness.elapse(2000);
  assert.equal((await reply).error_code, "opponent_offline");
  assert.notEqual(match.state().rematch, null);
  harness.elapse(18000);
  assert.equal(match.state().rematch, null);
  harness.elapse(300000);
  await harness.settle();
  assert.equal(await codeOf(match.clients.host, "room:sync"), "not_in_room");
}));

test("SEC-13: a socket that dropped while its requestId waited takes no seat", async () => {
  let release;
  const held = new Promise((resolve) => (release = resolve));
  const harness = loadGameServer({
    async db(sql) {
      if (sql.includes("online_game_rooms")) await held;
      return undefined;
    },
  });
  try {
    const first = newTab(harness, HOST);
    const pending = first.call("room:create", { ...MATH, requestId: "r" });
    await harness.settle();
    const second = newTab(harness, HOST);
    second.call("room:create", { ...MATH, requestId: "r" });
    await harness.settle();
    second.drop();
    release();
    const created = await pending;
    await harness.settle();
    assert.equal(harness.emitted.some((entry) => entry.event === "seat:replaced"), false);
    assert.equal((await first.call("room:sync", {})).code, created.code);
  } finally {
    harness.dispose();
  }
});

test("SR-09: each seat is told how long it may be away, a viewer and a waiting room nothing", withServer(async (harness) => {
  const match = await openMatch(harness, { timeLimitSec: 600 });
  assert.equal(match.created.state.absenceMs, null);
  await match.join();
  const reply = await match.clients.host.call("room:start", {});
  assert.equal(reply.state.absenceMs, 45000);
  harness.elapse(3000);
  assert.deepEqual([own(match, "host").absenceMs, own(match, "guest").absenceMs, match.state().absenceMs], [45000, 45000, null]);
  const { token } = await match.clients.host.call("room:watch:create", {});
  const viewer = harness.connect({ uid: 11 });
  assert.equal((await viewer.call("room:watch:join", { token })).state.absenceMs, null);
  for (let drop = 0; drop < 3; drop += 1) {
    away(harness, match, "guest", 40000);
    harness.elapse(3000);
  }
  assert.equal(await absence(match, "guest"), 135000 - 3 * 43000);
  assert.equal(await absence(match, "host"), 45000);
}));

test("SR-09: nothing once a drop cannot lose the match", withServer(async (harness) => {
  const match = await started(harness, { set: true, timeLimitSec: 600 });
  for (let question = 0; question < 5; question += 1) await match.turn("host", true);
  assert.equal(await absence(match, "host"), null);
  assert.equal(await absence(match, "guest"), 45000);
  await match.clients.host.call("room:leave", {});
  assert.equal(await absence(match, "guest"), null);
}, { size: 5 }));

test("SR-09: nothing in the deciding question after the attempt", withServer(async (harness) => {
  const match = await started(harness);
  await match.answer("host", true);
  await match.answer("guest", true);
  harness.elapse(match.state().endsAt - harness.clock.now + 250);
  harness.elapse(2000);
  await match.answer("host", false);
  assert.equal(await absence(match, "host"), null);
  assert.equal(await absence(match, "guest"), 45000);
}));

function signed(secret) {
  const now = Math.floor(Date.now() / 1000);
  const claims = { uid: 7, uname: "a", role: "user", support_admin: false, sid: "s".repeat(64), gid: "", iat: now, exp: now + 300, nonce: "n".repeat(16), aud: "online-game", purpose: "socket-auth" };
  const part = Buffer.from(JSON.stringify(claims)).toString("base64url");
  return part + "." + crypto.createHmac("sha256", secret).update(part).digest("hex");
}

test("SR-08: a failed query at the identity check is server_error and the sweep keeps everybody", async () => {
  const secret = "k".repeat(40);
  let broken = true;
  const harness = loadGameServer({
    env: { GAME_ONLINE_TOKEN_SECRET: secret },
    async db(sql) {
      if (broken && sql.includes("FROM sessions")) throw new Error("database gone");
      return undefined;
    },
  });
  try {
    assert.equal((await harness.handshake({ token: signed(secret) })).message, "server_error");
    const client = harness.connect({ uid: 7, sid: "s".repeat(64) });
    harness.tick(30000);
    await harness.settle();
    assert.equal(client.connected(), true);
    assert.equal(await codeOf(client, "session:refresh", { token: signed(secret) }), "server_error");
    broken = false;
    harness.tick(30000);
    await harness.settle();
    assert.equal(client.connected(), false);
  } finally {
    harness.dispose();
  }
});

test("SR-06: a finished match leaves one line without names, ids or codes", withServer(async (harness) => {
  const match = await started(harness, { timeLimitSec: 600 });
  await match.answer("host", false);
  assert.equal(await codeOf(match.clients.host, "game:answer", { matchId: match.state().matchId, seq: 1, optionIndex: 0 }), "answer_too_early");
  match.clients.guest.drop("ping timeout");
  harness.elapse(2000);
  match.back("guest");
  harness.elapse(3000);
  match.clients.guest.drop("transport close");
  harness.elapse(10000);
  match.back("guest");
  harness.elapse(3000);
  await match.clients.guest.call("room:leave", {});
  await harness.settle();
  match.back("guest");
  await match.rematch();
  await match.clients.guest.call("room:leave", {});
  const lines = printed(harness, "[online-game:match]");
  assert.equal(lines.length, 2);
  assert.deepEqual(lines[0], {
    ending: "forfeit",
    kind: "friend",
    seconds: 18,
    answered: { host: 1, guest: 0 },
    drops: { host: {}, guest: { ping_timeout: 1, transport_close: 1 } },
    short_drops: { host: 0, guest: 1 },
    pause_ms: { host: 0, guest: 12000 },
    too_early: { host: 1, guest: 0 },
  });
  assert.equal(lines[1].kind, "rematch");
  assert.equal(harness.prints.join("").includes(match.code), false);
  assert.equal(harness.prints.join("").includes("Guest"), false);
}));

test("SR-06: bot and public matches are told apart", withServer(async (harness) => {
  const match = await openMatch(harness, { bot: { difficulty: "2" } });
  harness.elapse(3000);
  await match.clients.host.call("room:leave", {});
  assert.equal(printed(harness, "[online-game:match]")[0].kind, "bot");
}));

test("SR-06: a room that ends without a match leaves its reason", withServer(async (harness) => {
  const match = await openMatch(harness);
  await match.join();
  harness.elapse(5000);
  await match.clients.host.call("room:leave", {});
  assert.deepEqual(printed(harness, "[online-game:room]"), [{ reason: "host_left", seconds: 5, had_guest: true }]);
  assert.equal(printed(harness, "[online-game:match]").length, 0);
}));

test("SR-06: /healthz counts matches finished and pages turned away", async () => {
  let serve;
  const harness = loadGameServer({
    stubs: { http: { createServer: (handler) => ((serve = handler), { listen() {}, close() {}, on() {} }) } },
  });
  const health = () => {
    let body = "";
    serve({ url: "/healthz", headers: {} }, { setHeader() {}, end: (text) => (body = text) });
    return JSON.parse(body);
  };
  try {
    assert.deepEqual([health().client_outdated, health().matches_finished], [0, 0]);
    const old = harness.connect({ uid: 8, proto: 0 });
    for (const event of ["room:ready", "room:close", "watch:resolve", "room:resume"]) {
      old.send(event, [{}]);
    }
    assert.deepEqual([health().client_outdated, health().matches_finished], [1, 0]);
    const told = harness.emitted.filter((entry) => entry.to === old.id && entry.event === "room:closed");
    assert.equal(told.length, 4);
    assert.equal(told[0].payload.redirectToMain, true);
    const host = harness.connect({ uid: 7 });
    await host.call("room:create", { ...MATH, opponentType: "bot", bot: { difficulty: "2" } });
    await host.call("room:leave", {});
    assert.equal(health().matches_finished, 1);
  } finally {
    harness.dispose();
  }
});

test("SR-11: a created room carries no notice beside its visibility", withServer(async (harness) => {
  const match = await openMatch(harness);
  assert.equal("visibilityNotice" in match.created, false);
}));

test("SR-13: the events nobody sends are gone", withServer(async (harness) => {
  const events = harness.connect({ uid: 7 }).events();
  for (const name of ["room:ready", "room:close", "watch:resolve"]) assert.equal(events.includes(name), false, name);
}));

test("SR-14: joining by code refuses in the order of joining by link", withServer(async (harness) => {
  const match = await openMatch(harness);
  const { token } = await match.clients.host.call("room:invite:create", {});
  await match.join();
  const third = harness.connect({ uid: 12 });
  assert.equal(await codeOf(third, "room:join", { code: match.code, teamName: "x" }), "room_full");
  assert.equal(await codeOf(third, "room:joinByInvite", { token, teamName: "x" }), "room_full");
  assert.equal(await codeOf(third, "room:join", { code: "000000", teamName: "x" }), "room_not_found");
  assert.equal(await codeOf(third, "room:join", { code: "ab", teamName: "x" }), "room_code_invalid");
}));

test("SR-16: the rope of the show never goes back", () => {
  let wrong = 0;
  for (let index = 0; index < 6; index += 1) {
    let seed = index + 1;
    const random = () => ((seed = (Math.imul(seed, 1664525) + 1013904223) >>> 0) / 2 ** 32);
    const demo = createDemoMatch({ index, at: 0, random });
    for (let at = 500; at < 200000 && demo.finishedAt() === null; at += 500) {
      demo.advance(at);
      const { rope, sides } = demo.view(at);
      const { left, right } = sides;
      if (left.question?.isCorrect === false || right.question?.isCorrect === false) wrong += 1;
      const lead = right.score - left.score;
      assert.equal(Math.sign(rope.position), Math.sign(lead));
      if (!lead) assert.equal(rope.position, 0);
    }
  }
  assert.ok(wrong > 0);
});
