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

async function atTheIntro(harness) {
  const match = await started(harness);
  await match.answer("host", true);
  await match.answer("guest", true);
  match.next("host");
  const { seq } = match.question("host");
  harness.elapse(match.state().endsAt - harness.clock.now + 250);
  assert.equal(match.state().phase, "tiebreak");
  const late = () => codeOf(match.clients.host, "game:answer", { matchId: match.state().matchId, seq, optionIndex: 0 });
  return { match, late };
}

test("CR-08: an answer after the time is time_over in the intro of the deciding question, paused or not", withServer(async (harness) => {
  const { match, late } = await atTheIntro(harness);
  assert.equal(await late(), "time_over");
  match.drop("guest");
  assert.equal(await late(), "time_over");
  match.back("guest");
  assert.equal(await late(), "time_over");
}));

test("CR-08: the deciding question keeps its own refusals", withServer(async (harness) => {
  const { match, late } = await atTheIntro(harness);
  harness.elapse(2000);
  assert.equal(await late(), "question_stale");
  const { seq } = match.question("host");
  match.drop("guest");
  match.back("guest");
  assert.equal(await codeOf(match.clients.host, "game:answer", { matchId: match.state().matchId, seq, optionIndex: 0 }), "match_not_active");
}));

test("CR-15: the codes nothing sends are gone", () => {
  const { tiebreakResult } = require("../../lib/online-match/tiebreak.cjs");
  const fs = require("node:fs");
  const path = require("node:path");
  const root = path.resolve(__dirname, "../../..");
  const files = ["realtime/lib/online-match/codes.cjs", ...["en", "uz", "ru", "de", "es"].map((locale) => "lang/" + locale + "/online-game.php")];
  for (const file of files) {
    assert.equal(/public_full|public_not_listed/.test(fs.readFileSync(path.join(root, file), "utf8")), false, file);
  }
  const fresh = { tiebreakUsed: false, gone: false };
  assert.equal(tiebreakResult({ host: fresh, guest: fresh, timedOut: true }), "");
});
