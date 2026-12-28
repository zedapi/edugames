"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { started, withServer } = require("./room.cjs");

for (const size of [2, 4]) {
  test("17: the match goes on by itself and the hidden question goes to the end of a set of " + size + " (S-08)", withServer(async (harness) => {
    const match = await started(harness, { set: true, timeLimitSec: 600 });
    const hidden = match.question("guest");
    match.drop("guest");
    assert.equal(match.state().spectatorQuestion, null);
    const sent = harness.emitted.length;
    await match.clients.host.call("room:sync", {});
    assert.equal(harness.emitted.slice(sent).some((entry) => entry.event === "game:question"), false);
    match.back("guest");
    harness.elapse(3000);
    const next = match.question("guest");
    assert.notEqual(next.question, hidden.question);
    assert.equal(next.seq, hidden.seq + 1);
    assert.deepEqual([match.state().players.guest.total, match.state().players.guest.answered], [size, 0]);
    const order = [next.question];
    for (let turn = 1; turn < size; turn += 1) {
      await match.turn("guest", false);
      match.next("guest");
      order.push(match.question("guest").question);
    }
    assert.equal(order.at(-1), hidden.question);
    assert.equal(new Set(order).size, size);
  }, { size }));
}

test("17: with no other question left the same one is asked again (S-08)", withServer(async (harness) => {
  const match = await started(harness, { set: true, timeLimitSec: 600 });
  await match.turn("guest", false);
  match.next("guest");
  const last = match.question("guest");
  match.drop("guest");
  match.back("guest");
  harness.elapse(3000);
  assert.deepEqual([match.question("guest").question, match.question("guest").seq], [last.question, last.seq + 1]);
}, { size: 2 }));

test("17: a reload shortens nothing of a 5 s wait (S-08)", withServer(async (harness) => {
  const match = await started(harness, { timeLimitSec: 600 });
  for (let turn = 0; turn < 6; turn += 1) await match.turn("guest", false);
  assert.equal(match.result("guest").waitMs, 5000);
  harness.elapse(1500);
  match.drop("guest");
  harness.elapse(10000);
  match.back("guest");
  const before = match.sent("guest", "game:question").length;
  harness.elapse(3000);
  assert.equal(match.state().players.guest.nextAt, harness.clock.now + 3500);
  assert.equal((await match.press("guest")).error_code, "answer_too_early");
  harness.elapse(3499);
  assert.equal(match.sent("guest", "game:question").length, before);
  harness.elapse(1);
  assert.equal(match.sent("guest", "game:question").length, before + 1);
}));
