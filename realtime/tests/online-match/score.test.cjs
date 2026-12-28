"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { leadOf, ropeOf, ropeEnding, isDecided, winnerFor } = require("../../lib/online-match/endings.cjs");
const { waitAfterWrong, holdFor } = require("../../lib/online-match/wait.cjs");
const { seeded } = require("./seeded.cjs");

test("1: a wrong answer changes nothing and the rope is always -lead x 50 (G-01, G-03)", () => {
  const random = seeded(1);
  const score = { host: 0, guest: 0 };
  for (let turn = 0; turn < 1000; turn += 1) {
    const side = random() < 0.5 ? "host" : "guest";
    const right = random() < 0.5;
    const before = ropeOf(leadOf(score.host, score.guest));
    if (right) score[side] += 1;
    const lead = leadOf(score.host, score.guest);
    const rope = ropeOf(lead);
    if (!right) assert.equal(rope, before);
    assert.equal(rope, Math.max(-300, Math.min(300, 0 - lead * 50)));
    if (ropeEnding(lead)) Object.assign(score, { host: 0, guest: 0 });
  }
  assert.ok(Object.is(ropeOf(0), 0));
  assert.equal(ropeOf(9), -300);
  assert.equal(ropeOf(-9), 300);
  assert.equal(ropeEnding(5), false);
  assert.equal(ropeEnding(6), true);
  assert.equal(ropeEnding(-6), true);
});

test("2: every reason but forfeit and disconnect gives the win to the higher score (G-05)", () => {
  for (const reason of ["rope", "time", "questions", "decided", "tiebreak", "idle"]) {
    assert.equal(winnerFor({ reason, hostScore: 3, guestScore: 1, stayed: "guest" }), "host", reason);
    assert.equal(winnerFor({ reason, hostScore: 1, guestScore: 3, stayed: "host" }), "guest", reason);
    assert.equal(winnerFor({ reason, hostScore: 2, guestScore: 2 }), "draw", reason);
  }
  for (const reason of ["forfeit", "disconnect"]) {
    assert.equal(winnerFor({ reason, hostScore: 5, guestScore: 0, stayed: "guest" }), "guest", reason);
  }
  assert.equal(winnerFor({ reason: "unfinished", hostScore: 5, guestScore: 0 }), "");
});

test("decided: only when the side behind cannot even draw level (G-05)", () => {
  const at = (hostScore, guestScore, hostLeft, guestLeft) =>
    isDecided({ hostScore, guestScore, hostLeft, guestLeft });
  assert.equal(at(4, 1, 0, 3), false);
  assert.equal(at(4, 1, 9, 2), true);
  assert.equal(at(1, 4, 2, 9), true);
  assert.equal(at(1, 4, 3, 0), false);
  assert.equal(at(2, 2, 0, 0), false);
  assert.equal(at(1, 0, 0, 0), false);
  assert.equal(at(4, 1, 0, 0), false);
});

test("3: waits grow with the number of wrong answers of the match (G-03)", () => {
  let wrong = 0;
  const waits = [];
  for (const right of [false, true, false, false, true, false, false, false, true, false]) {
    if (!right) wrong += 1;
    const hold = holdFor(right, wrong);
    if (right) assert.equal(hold, 700);
    else waits.push(hold);
  }
  assert.deepEqual(waits, [1000, 1000, 1000, 2000, 2000, 5000, 5000]);
  assert.equal(waitAfterWrong(1), 1000);
  assert.equal(waitAfterWrong(40), 5000);
});
