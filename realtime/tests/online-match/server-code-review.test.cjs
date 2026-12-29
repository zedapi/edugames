"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { openMatch, started, withServer } = require("./room.cjs");

const GUEST = { uid: 9, sid: "guest-session" };
const codeOf = async (client, event, payload = {}) => (await client.call(event, payload)).error_code;
const newTab = (harness, identity) => harness.connect({ ...identity, roomCodeHint: "" });

async function finishedByLeaving(harness, match) {
  await match.answer("host", true);
  await match.clients.guest.call("room:leave", {});
  await harness.settle();
  match.back("guest");
}

async function rematch(harness, match) {
  await match.rematch();
  harness.elapse(3000);
  await harness.settle();
}

test("CR-03: a watch link opens the finished room and the rematch after it", withServer(async (harness) => {
  const match = await started(harness);
  const { token } = await match.clients.host.call("room:watch:create", {});
  const viewer = harness.connect({ uid: 11 });
  assert.equal((await viewer.call("room:watch:join", { token })).ok, true);
  await finishedByLeaving(harness, match);

  viewer.drop();
  const back = harness.connect({ uid: 11 });
  const finished = await back.call("room:watch:join", { token });
  assert.deepEqual([finished.ok, finished.youSide, finished.state.status], [true, "spectator", "finished"]);
  assert.equal(match.state().spectatorCount, 1);
  assert.equal(await codeOf(newTab(harness, GUEST), "room:watch:join", { token }), "watch_own_match");

  await rematch(harness, match);
  assert.equal(match.state().spectatorCount, 1);
  const late = harness.connect({ uid: 12 });
  assert.equal((await late.call("room:watch:join", { token })).state.status, "active");
  assert.equal(match.state().spectatorCount, 2);
  assert.equal(await codeOf(newTab(harness, GUEST), "room:watch:join", { token }), "watch_own_match");
}));

test("CR-03: the link ends with its own time and with the room", withServer(async (harness) => {
  const match = await started(harness);
  const { token } = await match.clients.host.call("room:watch:create", {});
  await finishedByLeaving(harness, match);
  harness.elapse(300000);
  await harness.settle();
  assert.equal(await codeOf(harness.connect({ uid: 11 }), "room:watch:join", { token }), "watch_invalid");

  const second = await started(harness);
  const link = await second.clients.host.call("room:watch:create", {});
  harness.advance(link.ttlSec * 1000);
  assert.equal(await codeOf(harness.connect({ uid: 11 }), "room:watch:join", { token: link.token }), "watch_invalid");
}));
