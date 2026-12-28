"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const bot = require("../../lib/bot.cjs");

const built = [];
const original = bot.buildBotConfig;
bot.buildBotConfig = (payload) => {
  const config = original(payload);
  built.push(config);
  return config;
};
const { createDemoMatch } = require("../../live/demo-source.cjs");

test("the bot show keeps the old medium bot while the presets change", () => {
  createDemoMatch({ index: 0, at: 1_800_000_000_000, random: () => 0.5 });

  assert.equal(built.length, 2);
  for (const config of built) {
    assert.deepEqual(config, {
      difficulty: "medium",
      difficultyLabel: "O'rta",
      minDelayMs: 1400,
      maxDelayMs: 3000,
      accuracy: 0.75,
      jitterMs: 650,
      hesitationChance: 0.2,
      streakRecovery: 0.06,
    });
  }
});
