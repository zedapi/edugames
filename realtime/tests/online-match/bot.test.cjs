"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const {
  DIFFICULTY_PRESETS,
  buildBotConfig,
  computeBotDelayMs,
  chooseBotAnswer,
  readingTimeMs,
} = require("../../lib/bot.cjs");
const { holdFor } = require("../../lib/online-match/wait.cjs");
const { leadOf, ropeEnding, winnerFor } = require("../../lib/online-match/endings.cjs");
const { seeded } = require("./seeded.cjs");

const MATCHES = 2000;
const TIME_MS = 180000;

function logNormal(mean, random) {
  const sigma = Math.sqrt(Math.log(1 + 0.45 * 0.45));
  const normal = Math.sqrt(-2 * Math.log(1 - random())) * Math.cos(2 * Math.PI * random());
  return Math.exp(Math.log(mean) - (sigma * sigma) / 2 + sigma * normal);
}

function play(bot, pupil, random) {
  const question = { options: ["a", "b", "c", "d"], correctIndex: 0 };
  const sides = {
    host: { score: 0, wrong: 0, at: logNormal(pupil.meanMs, random) },
    guest: { score: 0, wrong: 0, at: computeBotDelayMs(bot, random), streak: 0 },
  };
  for (;;) {
    const key = sides.host.at <= sides.guest.at ? "host" : "guest";
    const side = sides[key];
    const now = side.at;
    if (now > TIME_MS) break;
    let right;
    if (key === "host") {
      right = random() < pupil.accuracy;
    } else {
      const answer = chooseBotAnswer(bot, question, side.streak, random);
      side.streak = answer.wrongStreak;
      right = answer.isCorrect;
    }
    if (right) side.score += 1;
    else side.wrong += 1;
    if (ropeEnding(leadOf(sides.host.score, sides.guest.score))) break;
    side.at = now + holdFor(right, side.wrong) +
      (key === "host" ? logNormal(pupil.meanMs, random) : computeBotDelayMs(bot, random));
  }
  return winnerFor({ reason: "time", hostScore: sides.host.score, guestScore: sides.guest.score });
}

function pupilShare(difficulty, pupil) {
  const random = seeded(30);
  const bot = buildBotConfig({ difficulty });
  let wins = 0;
  for (let match = 0; match < MATCHES; match += 1) {
    if (play(bot, pupil, random) === "host") wins += 1;
  }
  return (wins * 100) / MATCHES;
}

test("11: a 5 s, 80 % pupil wins 20 to 40 % against medium (G-12)", () => {
  const share = pupilShare("medium", { meanMs: 5000, accuracy: 0.8 });
  assert.ok(share >= 20 && share <= 40, String(share));
});

test("11: a 2.5 s, 92 % pupil wins 60 to 90 % against hard (G-12)", () => {
  const share = pupilShare("hard", { meanMs: 2500, accuracy: 0.92 });
  assert.ok(share >= 60 && share <= 90, String(share));
});

test("the presets are those of G-12", () => {
  const row = ({ minDelayMs, maxDelayMs, accuracy, jitterMs, hesitationChance, streakRecovery }) => [
    minDelayMs,
    maxDelayMs,
    accuracy,
    jitterMs,
    hesitationChance,
    streakRecovery,
  ];
  assert.deepEqual(row(DIFFICULTY_PRESETS.easy), [4000, 7000, 0.65, 1000, 0.35, 0.08]);
  assert.deepEqual(row(DIFFICULTY_PRESETS.medium), [2600, 4600, 0.78, 700, 0.2, 0.06]);
  assert.deepEqual(row(DIFFICULTY_PRESETS.hard), [1700, 3100, 0.9, 500, 0.1, 0.04]);
});

test("reading time: 40 ms a character over 20, 1 s for a picture, 4 s at most (G-12)", () => {
  assert.equal(readingTimeMs({ question: "x".repeat(20) }), 0);
  assert.equal(readingTimeMs({ question: "x".repeat(45) }), 1000);
  assert.equal(readingTimeMs({ text: "x".repeat(45) }), 1000);
  assert.equal(readingTimeMs({ question: "2 + 2", imageUrl: "/a.png" }), 1000);
  assert.equal(readingTimeMs({ question: "x".repeat(45), imageUrl: "/a.png" }), 2000);
  assert.equal(readingTimeMs({ question: "x".repeat(500), imageUrl: "/a.png" }), 4000);
  assert.equal(readingTimeMs(null), 0);
});
