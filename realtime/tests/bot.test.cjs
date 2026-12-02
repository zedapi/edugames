"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const {
  MIN_ABS_DELAY_MS,
  DIFFICULTY_PRESETS,
  buildBotConfig,
  computeBotDelayMs,
  chooseBotAnswer,
  normalizeBotDifficulty,
} = require("../lib/bot.cjs");

// A deterministic RNG so timing/accuracy branches are testable. Returns each
// value in `sequence` in turn, then repeats the last one.
function seededRng(sequence) {
  let i = 0;
  return function () {
    const value = sequence[Math.min(i, sequence.length - 1)];
    i += 1;
    return value;
  };
}

test("normalizeBotDifficulty: known presets pass through, anything else -> medium", () => {
  assert.equal(normalizeBotDifficulty("easy"), "easy");
  assert.equal(normalizeBotDifficulty("HARD"), "hard");
  assert.equal(normalizeBotDifficulty("impossible"), "medium");
  assert.equal(normalizeBotDifficulty(null), "medium");
});

test("buildBotConfig: applies the difficulty preset and a localizable label", () => {
  const easy = buildBotConfig({ difficulty: "easy" });
  assert.equal(easy.difficulty, "easy");
  assert.equal(easy.accuracy, DIFFICULTY_PRESETS.easy.accuracy);
  assert.equal(easy.minDelayMs, DIFFICULTY_PRESETS.easy.minDelayMs);
  assert.equal(typeof easy.difficultyLabel, "string");
  assert.ok(easy.difficultyLabel.length > 0);
});

test("buildBotConfig: an untrusted client cannot produce an instant or perfect bot", () => {
  const cfg = buildBotConfig({
    difficulty: "hard",
    accuracy: 5, // clamped to 1
    minDelayMs: 0, // clamped up to the absolute floor
    maxDelayMs: 999999, // clamped down to the absolute ceiling
    jitterMs: -50, // clamped to 0
    hesitationChance: 9, // clamped to 1
    streakRecovery: 9, // clamped to 0.3
  });
  assert.equal(cfg.accuracy, 1);
  assert.ok(cfg.minDelayMs >= MIN_ABS_DELAY_MS);
  assert.ok(cfg.maxDelayMs <= 20000);
  assert.ok(cfg.maxDelayMs >= cfg.minDelayMs);
  assert.equal(cfg.jitterMs, 0);
  assert.equal(cfg.hesitationChance, 1);
  assert.equal(cfg.streakRecovery, 0.3);
});

test("buildBotConfig: max delay below min delay is normalized up to min", () => {
  const cfg = buildBotConfig({ minDelayMs: 3000, maxDelayMs: 1000 });
  assert.ok(cfg.maxDelayMs >= cfg.minDelayMs);
});

test("computeBotDelayMs: stays inside the [min, max+jitter] window and above the floor", () => {
  const bot = {
    minDelayMs: 1000,
    maxDelayMs: 2000,
    jitterMs: 500,
    hesitationChance: 0,
  };
  // rng at 0 -> minimum base + minimum jitter.
  assert.equal(computeBotDelayMs(bot, seededRng([0, 0, 1])), 1000);
  // rng at ~1 -> maximum base + maximum jitter (2000 + 500).
  assert.equal(computeBotDelayMs(bot, seededRng([0.9999, 0.9999, 1])), 2500);
});

test("computeBotDelayMs: hesitation only adds delay when the roll is under the chance", () => {
  const bot = {
    minDelayMs: 1000,
    maxDelayMs: 1000,
    jitterMs: 0,
    hesitationChance: 0.5,
  };
  // Hesitation roll 0.9 (>= 0.5) -> no extra delay.
  assert.equal(computeBotDelayMs(bot, seededRng([0, 0.9, 0])), 1000);
  // Hesitation roll 0.1 (< 0.5) -> extra delay added (base + extra).
  assert.ok(computeBotDelayMs(bot, seededRng([0, 0.1, 1])) > 1000);
});

test("chooseBotAnswer: answers correctly when the accuracy roll passes", () => {
  const bot = { accuracy: 0.8, streakRecovery: 0 };
  const question = { options: ["a", "b", "c", "d"], correctIndex: 2 };
  const result = chooseBotAnswer(bot, question, 0, seededRng([0.1, 0]));
  assert.equal(result.optionIndex, 2);
  assert.equal(result.isCorrect, true);
  assert.equal(result.wrongStreak, 0);
});

test("chooseBotAnswer: picks a wrong option when the accuracy roll fails and tracks the streak", () => {
  const bot = { accuracy: 0.8, streakRecovery: 0 };
  const question = { options: ["a", "b", "c", "d"], correctIndex: 2 };
  // First roll 0.95 (>= accuracy) -> wrong; second roll selects the wrong index.
  const result = chooseBotAnswer(bot, question, 0, seededRng([0.95, 0]));
  assert.equal(result.isCorrect, false);
  assert.notEqual(result.optionIndex, 2);
  assert.ok(result.optionIndex >= 0 && result.optionIndex < 4);
  assert.equal(result.wrongStreak, 1);
});

test("chooseBotAnswer: streak recovery raises accuracy after consecutive mistakes", () => {
  const bot = { accuracy: 0.5, streakRecovery: 0.2 };
  const question = { options: ["a", "b"], correctIndex: 0 };
  // Base accuracy 0.5; after 2 wrong answers effective accuracy = 0.5 + 0.2*2 = 0.9.
  // A roll of 0.8 would MISS at base accuracy but HITS with streak recovery.
  const result = chooseBotAnswer(bot, question, 2, seededRng([0.8]));
  assert.equal(result.isCorrect, true);
  assert.equal(result.optionIndex, 0);
});

test("chooseBotAnswer: a degenerate single-option question is answered, not skipped", () => {
  const bot = { accuracy: 0.1, streakRecovery: 0 };
  const question = { options: ["only"], correctIndex: 0 };
  const result = chooseBotAnswer(bot, question, 0, seededRng([0.99, 0.99]));
  assert.equal(result.optionIndex, 0);
  assert.equal(result.isCorrect, true);
});
