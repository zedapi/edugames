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

const watch = (harness, identity, token) => newTab(harness, identity).call("room:watch:join", { token });
const linkOf = async (match) => (await match.clients.host.call("room:watch:create", {})).token;

test("CR-03/SEC-14: a newcomer with the old link is refused in the finished room and in the rematch", withServer(async (harness) => {
  const match = await started(harness);
  const token = await linkOf(match);
  assert.equal((await watch(harness, { uid: 11 }, token)).ok, true);
  await finishedByLeaving(harness, match);

  assert.equal((await watch(harness, { uid: 12 }, token)).error_code, "watch_invalid");
  assert.equal((await watch(harness, { gid: "stranger" }, token)).error_code, "watch_invalid");
  assert.equal((await watch(harness, GUEST, token)).error_code, "watch_own_match");
  await rematch(harness, match);
  assert.equal((await watch(harness, { uid: 12 }, token)).error_code, "watch_invalid");
  assert.equal((await watch(harness, GUEST, token)).error_code, "watch_own_match");
}));

test("SEC-14: a viewer it admitted comes back into the finished room and the rematch", withServer(async (harness) => {
  const match = await started(harness);
  const token = await linkOf(match);
  const account = newTab(harness, { uid: 11, sid: "one" });
  const guest = newTab(harness, { gid: "parent" });
  for (const viewer of [account, guest]) assert.equal((await viewer.call("room:watch:join", { token })).ok, true);
  await finishedByLeaving(harness, match);

  account.drop();
  guest.drop();
  const back = await watch(harness, { uid: 11, sid: "two" }, token);
  assert.deepEqual([back.ok, back.youSide, back.state.status], [true, "spectator", "finished"]);
  assert.equal((await watch(harness, { gid: "parent" }, token)).ok, true);
  assert.equal(match.state().spectatorCount, 2);

  await rematch(harness, match);
  const again = await watch(harness, { gid: "parent" }, token);
  assert.deepEqual([again.ok, again.state.status], [true, "active"]);
  assert.equal((await watch(harness, { uid: 11 }, token)).ok, true);
  assert.equal(match.state().spectatorCount, 2);
}));

test("SEC-14/REG-08: a viewer without an account who signs in after the end keeps the place", withServer(async (harness) => {
  const match = await started(harness);
  const token = await linkOf(match);
  for (const gid of ["early", "later"]) assert.equal((await watch(harness, { gid }, token)).ok, true);
  await finishedByLeaving(harness, match);

  const finished = await watch(harness, { uid: 11, gid: "early" }, token);
  assert.deepEqual([finished.ok, finished.state?.status], [true, "finished"]);
  await rematch(harness, match);
  const active = await watch(harness, { uid: 12, gid: "later" }, token);
  assert.deepEqual([active.ok, active.state?.status], [true, "active"]);
}));

test("SEC-14: every way a match ends closes its link", withServer(async (harness) => {
  const endings = {
    time: async (match) => {
      await match.answer("host", true);
      harness.elapse(61000);
    },
    idle: async () => harness.elapse(121000),
    "both gone": async (match) => {
      match.drop("host");
      match.drop("guest");
      harness.elapse(46000);
    },
  };
  for (const [name, end] of Object.entries(endings)) {
    const match = await started(harness, { timeLimitSec: name === "idle" ? 0 : 60 });
    const token = await linkOf(match);
    await end(match);
    await harness.settle();
    assert.equal((await watch(harness, GUEST, token)).error_code, "watch_own_match", name);
    assert.equal((await watch(harness, { uid: 12 }, token)).error_code, "watch_invalid", name);
    for (const side of ["host", "guest"]) await match.clients[side].call("room:leave", {});
  }
}));

test("SEC-14: a rematch has a link of its own, the same one while its match runs", withServer(async (harness) => {
  const match = await started(harness);
  const first = await linkOf(match);
  assert.equal(await linkOf(match), first);
  const viewer = newTab(harness, { uid: 11 });
  await viewer.call("room:watch:join", { token: first });
  await finishedByLeaving(harness, match);
  await rematch(harness, match);

  const second = await linkOf(match);
  assert.notEqual(second, first);
  assert.equal(await linkOf(match), second);
  assert.equal((await viewer.call("room:watch:join", { token: second })).ok, true);
  assert.equal((await watch(harness, { uid: 11 }, second)).ok, true);
  assert.equal((await watch(harness, { uid: 12 }, second)).ok, true);
  assert.equal(match.state().spectatorCount, 2);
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
