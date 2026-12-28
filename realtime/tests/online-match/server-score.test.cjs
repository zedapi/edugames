"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { started, withServer, savedResults, rightIndex } = require("./room.cjs");
const { seeded } = require("./seeded.cjs");

test("1: in the server a wrong answer changes neither score nor rope, and the rope is -lead x 50 (G-01, G-03)", withServer(async (harness) => {
  const match = await started(harness, { timeLimitSec: 0 });
  const random = seeded(40);
  let matches = 1;
  for (let turn = 0; turn < 1000; turn += 1) {
    if (match.state().status === "finished") {
      assert.equal((await match.clients.host.call("room:rematch", {})).ok, true);
      await harness.settle();
      harness.elapse(3000);
      matches += 1;
    }
    const side = random() < 0.5 ? "host" : "guest";
    const right = random() < 0.6;
    match.next(side);
    const before = match.state();
    await match.answer(side, right);
    const after = match.state();
    if (!right) {
      assert.equal(after.ropePosition, before.ropePosition);
      assert.equal(after.players[side].score, before.players[side].score);
    }
    const lead = after.players.host.score - after.players.guest.score;
    assert.equal(after.lead, lead);
    assert.equal(after.ropePosition, 0 - lead * 50);
  }
  assert.ok(matches > 3, String(matches));
}));

test("4: an early answer is refused with the moment of the next question (G-02, G-04)", withServer(async (harness) => {
  const match = await started(harness);
  await match.answer("host", false);
  const nextAt = harness.clock.now + 1000;
  assert.deepEqual(
    [match.result("host").nextAt, match.result("host").waitMs, match.state().players.host.nextAt],
    [nextAt, 1000, nextAt],
  );
  harness.elapse(999);
  const early = await match.press("host");
  assert.deepEqual([early.error_code, early.params], ["answer_too_early", { nextAt }]);
  assert.equal(match.sent("host", "game:question").length, 1);
  await match.answer("guest", true);
  harness.elapse(1);
  assert.equal(match.sent("host", "game:question").length, 2);
  await match.answer("host", true);
  assert.equal(match.result("host").waitMs, 700);
}));

for (const [label, right, most] of [["all wrong", false, 6], ["all right", true, 12]]) {
  test("4: ten presses a second for 8 s, " + label + ": at most " + most + " answers (G-02, G-04)", withServer(async (harness) => {
    const match = await started(harness);
    let accepted = 0;
    for (let press = 0; press < 80; press += 1) {
      const question = match.question("host");
      const correct = rightIndex(question);
      const reply = await match.press("host", { optionIndex: right ? correct : (correct + 1) % 4 });
      if (reply.ok) accepted += 1;
      harness.elapse(100);
    }
    assert.ok(accepted >= 4 && accepted <= most, String(accepted));
  }));
}

async function finishSet(match, side, rights) {
  for (const right of rights) await match.turn(side, right);
}

const TWO_OF_EIGHT = [true, true, false, false, false, false, false, false];

test("5: a finished side may drop and the other plays on without a pause (G-07)", withServer(async (harness) => {
  const match = await started(harness, { set: true, timeLimitSec: 600 });
  await finishSet(match, "host", TWO_OF_EIGHT);
  match.drop("host");
  assert.deepEqual([match.state().status, match.state().phase, match.state().pausedUntil], ["active", "play", null]);
  harness.elapse(46000);
  await match.turn("guest", false);
  assert.equal(match.state().status, "active");
  match.back("host");
  assert.equal(match.state().players.host.connected, true);
}, { size: 8 }));

for (const [label, finale, expected] of [
  ["the other side leaves by the button: forfeit", async (match) => match.clients.guest.call("room:leave", {}), ["forfeit", "host", 1]],
  ["the finished side comes back and the other does not: disconnect", async (match, harness) => {
    match.drop("guest");
    harness.elapse(10000);
    match.back("host");
    assert.equal(match.state().status, "paused");
    harness.elapse(35000);
  }, ["disconnect", "host", 1]],
  ["neither comes back: unfinished, no result row", async (match, harness) => {
    match.drop("guest");
    harness.elapse(45000);
  }, ["unfinished", "", 0]],
]) {
  test("5: a finished side has dropped and " + label + " (G-07)", withServer(async (harness) => {
    const match = await started(harness, { set: true, timeLimitSec: 600 });
    await finishSet(match, "host", TWO_OF_EIGHT);
    match.drop("host");
    await finale(match, harness);
    await harness.settle();
    const state = match.state();
    assert.deepEqual([state.finishReason, state.winner, savedResults(harness).length], expected);
    assert.equal(match.toRoom("game:ended").length, 1);
  }, { size: 8 }));
}

for (const [label, gone] of [["leaves", async (match) => match.clients.guest.call("room:leave", {})], ["spends its time", async (match, harness) => {
  match.drop("guest");
  harness.elapse(45000);
}]]) {
  test("5: a side that finished and left by the button is out: when the other " + label + ", the score decides (G-07, O-588)", withServer(async (harness) => {
    const match = await started(harness, { set: true, timeLimitSec: 600 });
    await finishSet(match, "host", TWO_OF_EIGHT);
    assert.equal((await match.clients.host.call("room:leave", {})).ok, true);
    assert.equal(match.state().status, "active");
    await match.turn("guest", false);
    await gone(match, harness);
    await harness.settle();
    assert.deepEqual([match.state().finishReason, match.state().winner], ["questions", "host"]);
    assert.equal(savedResults(harness).length, 1);
  }, { size: 8 }));
}

test("5: with an equal score and one side gone it is a draw without a deciding question (G-05, G-07)", withServer(async (harness) => {
  const match = await started(harness, { set: true, timeLimitSec: 600 });
  await finishSet(match, "host", TWO_OF_EIGHT);
  match.drop("host");
  await finishSet(match, "guest", TWO_OF_EIGHT);
  assert.deepEqual([match.state().status, match.state().finishReason, match.state().winner], ["finished", "questions", "draw"]);
  assert.equal(match.toRoom("match:countdown").length, 1);
}, { size: 8 }));

test("5: decided ends at the first answer after which the side behind cannot draw level (G-05)", withServer(async (harness) => {
  const match = await started(harness, { set: true, timeLimitSec: 600 });
  await finishSet(match, "host", [true, true, true]);
  await match.turn("guest", false);
  assert.equal(match.state().status, "active");
  await match.turn("guest", false);
  assert.deepEqual([match.state().finishReason, match.state().winner], ["decided", "host"]);
}, { size: 4 }));

for (const side of ["host", "guest"]) {
  test("5: the finished " + side + " that left by the button gets no seat back (G-07, O-588)", withServer(async (harness) => {
    const match = await started(harness, { set: true, timeLimitSec: 600 });
    await finishSet(match, side, TWO_OF_EIGHT);
    assert.equal((await match.clients[side].call("room:leave", {})).ok, true);
    const identity = side === "host" ? { uid: 7, sid: "host-session" } : { uid: 9, sid: "guest-session" };
    const again = harness.connect({ ...identity, roomCodeHint: match.code });
    await harness.settle();
    assert.equal((await again.call("room:sync", {})).ok, false);
    assert.equal((await again.call("room:join", { code: match.code, teamName: "Again" })).ok, false);
    assert.equal(match.state().players[side].connected, false);
    assert.equal(match.state().status, "active");
  }, { size: 8 }));
}

test("5: an equal score with a finished side that left is a draw without a deciding question (G-06)", withServer(async (harness) => {
  const match = await started(harness, { set: true, timeLimitSec: 600 });
  await finishSet(match, "host", TWO_OF_EIGHT);
  assert.equal((await match.clients.host.call("room:leave", {})).ok, true);
  await finishSet(match, "guest", TWO_OF_EIGHT);
  assert.deepEqual([match.state().finishReason, match.state().winner], ["questions", "draw"]);
  assert.equal(match.toRoom("match:countdown").length, 1);
}, { size: 8 }));
