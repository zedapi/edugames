"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { loadGameServer } = require("../support/game-server-harness.cjs");
const { openMatch, started, withServer } = require("./room.cjs");

const HOST = { uid: 7, sid: "host-session" };
const QUESTION_KEYS = ["side", "matchId", "total", "seq", "question", "options", "imageUrl", "imageUnavailable"];
const codeOf = async (client, event, payload = {}) => (await client.call(event, payload)).error_code;
const newTab = (harness, identity) => harness.connect({ ...identity, roomCodeHint: "" });

async function toTheDecidingQuestion(harness, match) {
  await match.turn("host", true);
  await match.turn("guest", true);
  harness.elapse(match.state().endsAt - harness.clock.now + 250);
  assert.equal(match.state().phase, "tiebreak");
  harness.elapse(2000);
}

test("QA-02: a player's question carries exactly its keys, normal, deciding and after a reconnect", withServer(async (harness) => {
  const match = await started(harness, { set: true, timeLimitSec: 600 });
  const sent = () => harness.emitted.filter((entry) => entry.event === "game:question");
  const clean = (value) => assert.equal(/"correct|"answer"/i.test(JSON.stringify(value)), false, JSON.stringify(value));
  const check = () => {
    for (const { payload } of sent()) {
      assert.deepEqual(Object.keys(payload), QUESTION_KEYS);
      clean(payload);
    }
  };
  match.drop("host");
  match.back("host");
  match.drop("guest");
  match.back("guest");
  const synced = await match.clients.guest.call("room:sync", {});
  assert.deepEqual([synced.state.spectatorQuestion, synced.state.spectatorQuestions], [null, null]);
  clean(synced.state);
  harness.elapse(3000);
  await match.clients.guest.call("room:sync", {});
  for (const side of ["host", "guest"]) assert.ok(match.sent(side, "game:question").length > 0, side);
  check();

  await toTheDecidingQuestion(harness, match);
  match.drop("host");
  match.back("host");
  harness.elapse(2000);
  await match.clients.host.call("room:sync", {});
  assert.equal(match.state().phase, "tiebreak");
  assert.ok(match.sent("host", "game:question").length > 0);
  check();
  for (const { payload } of harness.emitted.filter((entry) => entry.event === "room:state")) clean(payload);
}));

test("QA-03: waits grow over wrong answers with right ones between, and a rematch begins again", withServer(async (harness) => {
  const match = await started(harness, { timeLimitSec: 600 });
  const waits = [];
  for (let turn = 0; turn < 7; turn += 1) {
    await match.turn("host", false);
    waits.push(match.result("host").waitMs);
    if (turn < 6) {
      await match.turn("host", true);
      await match.turn("guest", true);
    }
  }
  assert.deepEqual(waits, [1000, 1000, 1000, 2000, 2000, 5000, 5000]);
  await match.clients.guest.call("room:leave", {});
  await harness.settle();
  match.back("guest");
  await match.rematch();
  harness.elapse(3000);
  await match.turn("host", false);
  assert.equal(match.result("host").waitMs, 1000);
}));

test("QA-03: a rematch gives back the attempt of the deciding question", withServer(async (harness) => {
  const match = await started(harness, { timeLimitSec: 60 });
  await toTheDecidingQuestion(harness, match);
  await match.answer("host", false);
  await match.answer("guest", false);
  assert.equal(match.state().status, "finished");
  await match.rematch();
  harness.elapse(3000);
  await toTheDecidingQuestion(harness, match);
  await match.answer("host", true);
  assert.deepEqual([match.state().finishReason, match.state().winner], ["tiebreak", "host"]);
}));

test("QA-04: an invitation is used by the first seat only, not by looking or a refusal", withServer(async (harness) => {
  const match = await openMatch(harness);
  const { token } = await match.clients.host.call("room:invite:create", {});
  const looks = async (identity) => (await harness.connect(identity).call("invite:resolve", { token })).ok;
  assert.deepEqual([await looks({ uid: 12 }), await looks({ uid: 12 })], [true, true]);

  await match.join();
  const third = harness.connect({ uid: 12 });
  assert.equal(await codeOf(third, "room:joinByInvite", { token, teamName: "Third" }), "room_full");
  await match.clients.host.call("room:kick", {});
  assert.equal(await codeOf(third, "room:joinByInvite", { token, teamName: "x" }), "name_too_short");
  assert.equal((await third.call("room:joinByInvite", { token, teamName: "Third" })).ok, true);

  await third.call("room:leave", {});
  const fourth = harness.connect({ uid: 13 });
  assert.equal(await codeOf(fourth, "room:joinByInvite", { token, teamName: "Fourth" }), "invite_invalid");
  assert.equal(await codeOf(fourth, "invite:resolve", { token }), "invite_invalid");
}));

test("QA-05: nobody watches his own match", withServer(async (harness) => {
  const match = await started(harness);
  const { token } = await match.clients.host.call("room:watch:create", {});
  for (const identity of [HOST, { uid: 7, sid: "other-device" }, { uid: 9, sid: "other-device" }]) {
    assert.equal(await codeOf(newTab(harness, identity), "room:watch:join", { token }), "watch_own_match");
  }
  for (const side of ["host", "guest"]) {
    assert.equal(await codeOf(match.clients[side], "room:watch:join", { token }), "watch_own_match");
  }
  assert.equal(match.state().spectatorCount, 0);
}));

const PUBLIC = { mode: "math", visibility: "public", teamName: "Host", timeLimitSec: 60, math: { operations: ["+"], difficulty: "1" } };

async function withLobby(options, body) {
  const harness = loadGameServer({
    env: { GAME_ONLINE_PUBLIC_ROOMS_ENABLED: "true", GAME_ONLINE_PUBLIC_LOBBY_MAX: "1", ...options.env },
    db: options.db,
  });
  try {
    await body(harness);
  } finally {
    harness.dispose();
  }
}

test("QA-06: a public room made private by a full list says so, a repeated create too", () =>
  withLobby({}, async (harness) => {
    const first = await harness.connect({ uid: 7 }).call("room:create", PUBLIC);
    assert.deepEqual([first.visibility, "visibilityChanged" in first], ["public", false]);
    const second = harness.connect({ uid: 8 });
    const reply = await second.call("room:create", { ...PUBLIC, requestId: "r" });
    assert.deepEqual([reply.ok, reply.visibility, reply.visibilityChanged], [true, "private", true]);
    const again = await second.call("room:create", { ...PUBLIC, requestId: "r" });
    assert.deepEqual([again.recovered, again.visibilityChanged], [true, true]);
    const wished = await harness.connect({ uid: 9 }).call("room:create", { ...PUBLIC, visibility: "private" });
    assert.equal("visibilityChanged" in wished, false);
  }));

test("QA-06: a list that fills while the room is being made says so too", async () => {
  const held = [];
  const db = (sql) => (sql.startsWith("SELECT 1 FROM online_game_rooms ") ? new Promise((resolve) => held.push(resolve)) : undefined);
  await withLobby({ db }, async (harness) => {
    const replies = [7, 8].map((uid) => harness.connect({ uid }).call("room:create", PUBLIC));
    await harness.settle();
    assert.equal(held.length, 2);
    held.forEach((resolve) => resolve([[]]));
    const [first, second] = await Promise.all(replies);
    assert.deepEqual([first.visibility, "visibilityChanged" in first], ["public", false]);
    assert.deepEqual([second.visibility, second.visibilityChanged], ["private", true]);
  });
});
