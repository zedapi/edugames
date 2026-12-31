"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const crypto = require("node:crypto");
const { started, withServer } = require("./room.cjs");
const { seeded } = require("./seeded.cjs");
const { REPEAT_DISTANCE } = require("../../lib/online-match/rules.cjs");

const MATCHES = 20;

function seededCrypto(seed) {
  const random = seeded(seed);
  const pick = (bound) => Math.floor(random() * bound);
  return Object.create(crypto, {
    randomInt: { value: (min, max) => (max === undefined ? pick(min) : min + pick(max - min)) },
  });
}

const dealt = (match, side) => match.sent(side, "game:question").map((payload) => payload.question);

function tightestGap(questions) {
  const seenAt = new Map();
  let tightest = Infinity;
  questions.forEach((question, index) => {
    if (seenAt.has(question)) tightest = Math.min(tightest, index - seenAt.get(question));
    seenAt.set(question, index);
  });
  return tightest;
}

async function runOutTheClock(harness, match) {
  harness.elapse(61000);
  await harness.settle();
  assert.equal(match.state().status, "finished");
}

test("G-11: twenty one-question rematches never bring back either side's last ten questions", withServer(
  async (harness) => {
    const match = await started(harness, { set: true });
    for (let round = 1; round < MATCHES; round += 1) {
      await runOutTheClock(harness, match);
      await match.rematch();
      harness.elapse(3000);
    }
    await runOutTheClock(harness, match);

    for (const side of ["host", "guest"]) {
      const questions = dealt(match, side);
      assert.equal(questions.length, MATCHES, side);
      assert.ok(tightestGap(questions) > REPEAT_DISTANCE, side + ": " + questions.join(", "));
    }
  },
  { size: 24, stubs: { crypto: seededCrypto(23) } },
));
