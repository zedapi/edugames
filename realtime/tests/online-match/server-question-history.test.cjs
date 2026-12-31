"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const crypto = require("node:crypto");
const { started, withServer } = require("./room.cjs");
const { seeded } = require("./seeded.cjs");
const { REPEAT_DISTANCE, TIEBREAK_INTRO_MS } = require("../../lib/online-match/rules.cjs");

const MATCHES = 20;
const BANK = 24;
const ANSWERS = 9;
const TIEBREAKS = 3;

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

function seededTiebreak(seed) {
  const real = require("../../lib/online-match/tiebreak.cjs");
  const random = seeded(seed);
  return { ...real, pickQuestion: (options) => real.pickQuestion({ ...options, random }) };
}

async function fillHistory(match) {
  for (let round = 0; round < ANSWERS; round += 1) {
    await match.turn("host", true);
    await match.turn("guest", round > 0);
  }
}

async function decideByTiebreak(harness, match) {
  harness.elapse(match.state().endsAt - harness.clock.now + 250);
  assert.equal(match.state().phase, "tiebreak");
  harness.elapse(TIEBREAK_INTRO_MS);
  await match.answer("host", true);
  await harness.settle();
  assert.equal(match.state().status, "finished");
}

test("G-11: a deciding question after a rematch is not one of the last ten the earlier match dealt", withServer(
  async (harness) => {
    const match = await started(harness, { set: true });
    await fillHistory(match);
    await runOutTheClock(harness, match);

    for (let round = 0; round < TIEBREAKS; round += 1) {
      await match.rematch();
      harness.elapse(3000);
      await match.turn("host", true);
      await match.turn("guest", true);
      await decideByTiebreak(harness, match);
    }

    for (const side of ["host", "guest"]) {
      const questions = dealt(match, side);
      assert.ok(new Set(questions).size < BANK, side + ": " + questions.join(", "));
      assert.ok(tightestGap(questions) > REPEAT_DISTANCE, side + ": " + questions.join(", "));
    }
  },
  { size: BANK, stubs: { crypto: seededCrypto(11), "./lib/online-match/tiebreak.cjs": seededTiebreak(5) } },
));
