"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { openMatch, started, withServer, rightIndex, savedResults } = require("./room.cjs");

async function level(harness, options = {}) {
  const match = await started(harness, options);
  await match.answer("host", true);
  await match.answer("guest", true);
  harness.elapse(match.state().endsAt - harness.clock.now + 250);
  assert.equal(match.state().phase, "tiebreak");
  return match;
}

const open = (harness) => harness.elapse(2000);

test("6: both get the same question after two seconds, the first right answer wins by one (G-06)", withServer(async (harness) => {
  const match = await level(harness);
  const startsAt = harness.clock.now + 2000;
  assert.deepEqual(match.toRoom("match:countdown").at(-1), { matchId: match.state().matchId, startsAt, why: "tiebreak" });
  assert.deepEqual([match.state().startsAt, match.state().endsAt, match.state().remainingSec], [startsAt, startsAt + 20000, 20]);
  const before = match.sent("host", "game:question").length;
  harness.elapse(1999);
  assert.equal(match.sent("host", "game:question").length, before);
  assert.equal((await match.press("host")).error_code, "match_not_active");
  harness.elapse(1);
  const host = match.question("host");
  const guest = match.question("guest");
  assert.deepEqual([host.question, host.options], [guest.question, guest.options]);
  assert.deepEqual([host.seq, guest.seq], [3, 3]);
  await match.answer("guest", true);
  await harness.settle();
  assert.deepEqual(
    [match.state().finishReason, match.state().winner, match.state().players.guest.score, match.state().ropePosition],
    ["tiebreak", "guest", 2, 50],
  );
  assert.equal(savedResults(harness).length, 1);
}));

test("6: one attempt each, the right option is kept back, both wrong is a draw (G-06)", withServer(async (harness) => {
  const match = await level(harness);
  open(harness);
  await match.answer("host", false);
  assert.deepEqual([match.result("host").isCorrect, match.result("host").correctIndex, match.result("host").nextAt], [false, -1, null]);
  assert.equal((await match.press("host")).error_code, "question_answered");
  assert.equal(match.state().status, "active");
  assert.equal(match.state().players.host.wrong, 0);
  await match.answer("guest", false);
  assert.deepEqual([match.state().finishReason, match.state().winner], ["tiebreak", "draw"]);
  assert.equal(match.sent("host", "game:ended")[0].mistakes.length, 1);
  assert.equal(match.sent("host", "game:ended")[0].mistakes[0].deciding, true);
}));

test("6: twenty seconds without a right answer is a draw, and later presses are over time (G-06)", withServer(async (harness) => {
  const match = await level(harness);
  open(harness);
  harness.elapse(20249);
  assert.equal(match.state().status, "active");
  harness.elapse(1);
  assert.deepEqual([match.state().finishReason, match.state().winner, match.state().remainingSec], ["tiebreak", "draw", 0]);
  assert.equal((await match.press("host")).error_code, "time_over");
}));

test("6: a drop pauses it, and the new question is not for the player who used the attempt (G-06)", withServer(async (harness) => {
  const match = await level(harness);
  open(harness);
  const first = match.question("guest");
  await match.answer("host", false);
  match.drop("guest");
  assert.equal(match.state().status, "paused");
  const toHost = match.sent("host", "game:question").length;
  match.back("guest");
  assert.equal(match.toRoom("match:countdown").at(-1).why, "tiebreak");
  open(harness);
  assert.equal(match.sent("host", "game:question").length, toHost);
  assert.notEqual(match.question("guest").question, first.question);
  await match.answer("guest", true);
  assert.equal(match.state().winner, "guest");
}));

test("6: the player who used the attempt may leave at no cost (G-06, G-07)", withServer(async (harness) => {
  const match = await level(harness);
  open(harness);
  await match.answer("host", false);
  match.drop("host");
  assert.equal(match.state().status, "active");
  await match.answer("guest", true);
  assert.deepEqual([match.state().finishReason, match.state().winner], ["tiebreak", "guest"]);
}));

test("6: a set gives a question neither side has seen (G-06)", withServer(async (harness) => {
  const match = await level(harness, { set: true });
  const seen = new Set(["host", "guest"].flatMap((side) => match.sent(side, "game:question").map((entry) => entry.question)));
  open(harness);
  assert.equal(seen.has(match.question("host").question), false);
  const reply = await match.press("host", { optionIndex: rightIndex(match.question("host")) });
  assert.equal(reply.ok, true);
}));

test("6: none at 0 : 0 without an answer (G-05)", withServer(async (harness) => {
  const match = await openMatch(harness);
  await match.join();
  await match.start();
  harness.elapse(60250);
  assert.deepEqual([match.state().finishReason, match.state().winner], ["time", "draw"]);
}));

test("6: when nobody with an attempt is left it is a draw (G-06)", withServer(async (harness) => {
  const match = await level(harness);
  open(harness);
  await match.answer("host", false);
  match.drop("host");
  assert.equal(match.state().status, "active");
  await match.answer("guest", false);
  assert.deepEqual([match.state().finishReason, match.state().winner], ["tiebreak", "draw"]);
}));

test("6: score, wrong and answered count ordinary questions only", withServer(async (harness) => {
  const match = await level(harness);
  open(harness);
  await match.answer("host", false);
  await match.answer("guest", true);
  const { host, guest } = match.state().players;
  for (const [player, won] of [[host, 0], [guest, 1]]) {
    assert.equal(player.score - won + player.wrong, player.answered);
    assert.ok(player.answered <= player.total);
  }
}));

test("6: only the player who has used the attempt is told so, also after a return and after a second drop (G-06)", withServer(async (harness) => {
  const match = await level(harness);
  const viewer = harness.connect({ uid: 11 });
  const { token } = await match.clients.host.call("room:watch:create", {});
  assert.equal((await viewer.call("room:watch:join", { token })).state.attemptUsed, null);
  const reached = (id) => harness.emitted.filter((entry) =>
    entry.event === "room:state" && (entry.to === id || (entry.to === match.code && !(entry.except || []).includes(id))));
  const told = (side) => reached(match.clients[side].id).at(-1).payload.attemptUsed;
  const seen = () => [told("host"), told("guest"), reached(viewer.id).at(-1).payload.attemptUsed];

  open(harness);
  assert.deepEqual(seen(), [false, false, null]);
  await match.answer("host", false);
  assert.deepEqual(seen(), [true, false, null]);

  match.drop("host");
  match.back("host");
  assert.equal((await match.clients.host.call("room:sync", {})).state.attemptUsed, true);
  assert.deepEqual(seen(), [true, false, null]);

  match.drop("guest");
  assert.deepEqual([match.state().status, told("host")], ["paused", true]);
  match.back("guest");
  assert.deepEqual(seen(), [true, false, null]);
  assert.ok(reached(match.clients.guest.id).every((entry) => entry.payload.attemptUsed === false));
}));

test("6: a side that lost its attempt by a second drop reads it from its own state (G-06)", withServer(async (harness) => {
  const match = await level(harness);
  open(harness);
  match.drop("guest");
  match.back("guest");
  open(harness);
  assert.equal((await match.clients.guest.call("room:sync", {})).state.attemptUsed, false);
  match.drop("guest");
  match.back("guest");
  assert.equal((await match.clients.guest.call("room:sync", {})).state.attemptUsed, true);
  assert.equal((await match.clients.host.call("room:sync", {})).state.attemptUsed, false);
}));
