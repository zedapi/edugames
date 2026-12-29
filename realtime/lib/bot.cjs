"use strict";

var { textOf } = require("./client-text.cjs");

// Virtual-bot decision logic for the online tug-of-war match. Extracted from the
// authoritative realtime server so bot tuning, answer selection, and reaction
// timing can be unit-tested and kept internally consistent (mirrors the
// winner.cjs / spectator-mask.cjs pattern).
//
// The bot only ever sees the guest seat's own current question — the same data
// the server already holds for that side. It never reads the host question, so
// it cannot gain hidden information beyond a real guest player.

// Absolute safety rails for reaction timing so a manual override can never make
// the bot answer instantly or hang the match forever.
var MIN_ABS_DELAY_MS = 400;
var MAX_ABS_DELAY_MS = 20000;

var READ_FREE_CHARS = 20;
var READ_MS_PER_CHAR = 40;
var READ_PICTURE_MS = 1000;
var READ_MAX_MS = 4000;

var DIFFICULTY_ORDER = ["easy", "medium", "hard"];

// Preset behaviour: easy is slower + less accurate + hesitates more; hard is
// faster + more accurate but intentionally still imperfect (never a robotic 100%
// unless an explicit override raises accuracy).
var DIFFICULTY_PRESETS = {
  easy: {
    minDelayMs: 4000,
    maxDelayMs: 7000,
    accuracy: 0.65,
    jitterMs: 1000,
    hesitationChance: 0.35,
    streakRecovery: 0.08,
  },
  medium: {
    minDelayMs: 2600,
    maxDelayMs: 4600,
    accuracy: 0.78,
    jitterMs: 700,
    hesitationChance: 0.2,
    streakRecovery: 0.06,
  },
  hard: {
    minDelayMs: 1700,
    maxDelayMs: 3100,
    accuracy: 0.9,
    jitterMs: 500,
    hesitationChance: 0.1,
    streakRecovery: 0.04,
  },
};

var DIFFICULTY_LABELS = {
  easy: "Oson",
  medium: "O'rta",
  hard: "Qiyin",
};

function clampNumber(value, fallback, min, max) {
  var num = typeof value === "number" ? value : parseFloat(textOf(value));
  if (!Number.isFinite(num)) num = fallback;
  if (typeof min === "number" && num < min) num = min;
  if (typeof max === "number" && num > max) num = max;
  return num;
}

function normalizeBotDifficulty(value) {
  var text = textOf(value)
    .toLowerCase()
    .trim();
  return DIFFICULTY_ORDER.indexOf(text) >= 0 ? text : "medium";
}

// Builds a fully clamped bot tuning config from a client payload. Preset values
// are the default; any provided manual override is clamped to a safe range so an
// untrusted client can never produce an instant, perfect, or stuck bot.
function buildBotConfig(payload) {
  var raw = payload && typeof payload === "object" ? payload : {};
  var difficulty = normalizeBotDifficulty(raw.difficulty);
  var preset = DIFFICULTY_PRESETS[difficulty];

  var minDelayMs = clampNumber(
    raw.minDelayMs,
    preset.minDelayMs,
    MIN_ABS_DELAY_MS,
    MAX_ABS_DELAY_MS,
  );
  var maxDelayMs = clampNumber(
    raw.maxDelayMs,
    preset.maxDelayMs,
    MIN_ABS_DELAY_MS,
    MAX_ABS_DELAY_MS,
  );
  if (maxDelayMs < minDelayMs) maxDelayMs = minDelayMs;

  return {
    difficulty: difficulty,
    difficultyLabel: DIFFICULTY_LABELS[difficulty],
    minDelayMs: Math.round(minDelayMs),
    maxDelayMs: Math.round(maxDelayMs),
    accuracy: clampNumber(raw.accuracy, preset.accuracy, 0.2, 1),
    jitterMs: Math.round(clampNumber(raw.jitterMs, preset.jitterMs, 0, 5000)),
    hesitationChance: clampNumber(
      raw.hesitationChance,
      preset.hesitationChance,
      0,
      1,
    ),
    streakRecovery: clampNumber(
      raw.streakRecovery,
      preset.streakRecovery,
      0,
      0.3,
    ),
  };
}

// Reaction delay in ms before the bot commits its answer. `rng` is injectable
// for deterministic tests and defaults to Math.random.
function computeBotDelayMs(bot, rng) {
  var random = typeof rng === "function" ? rng : Math.random;
  var cfg = bot && typeof bot === "object" ? bot : {};

  var minDelay = clampNumber(cfg.minDelayMs, 1500, MIN_ABS_DELAY_MS, MAX_ABS_DELAY_MS);
  var maxDelay = clampNumber(cfg.maxDelayMs, 3000, MIN_ABS_DELAY_MS, MAX_ABS_DELAY_MS);
  if (maxDelay < minDelay) maxDelay = minDelay;

  var delay = minDelay + Math.floor(random() * (maxDelay - minDelay + 1));

  var jitter = clampNumber(cfg.jitterMs, 0, 0, 5000);
  if (jitter > 0) {
    delay += Math.floor(random() * (jitter + 1));
  }

  var hesitationChance = clampNumber(cfg.hesitationChance, 0, 0, 1);
  if (hesitationChance > 0 && random() < hesitationChance) {
    var extraMax = jitter * 2 + 400;
    delay += Math.floor(random() * (extraMax + 1));
  }

  if (delay < MIN_ABS_DELAY_MS) delay = MIN_ABS_DELAY_MS;
  if (delay > MAX_ABS_DELAY_MS) delay = MAX_ABS_DELAY_MS;
  return delay;
}

function readingTimeMs(question) {
  var source = question || {};
  var text = textOf(source.question || source.text);
  var ms = Math.max(0, Array.from(text).length - READ_FREE_CHARS) * READ_MS_PER_CHAR;
  if (source.imageUrl) ms += READ_PICTURE_MS;
  return Math.min(READ_MAX_MS, ms);
}

// Decides which option index the bot picks for the guest's current question.
// Returns { optionIndex, isCorrect, wrongStreak } where wrongStreak is the new
// consecutive-mistake counter (fed back in on the next call to drive optional
// streak-recovery). `rng` is injectable for deterministic tests.
function chooseBotAnswer(bot, question, wrongStreak, rng) {
  var random = typeof rng === "function" ? rng : Math.random;
  var cfg = bot && typeof bot === "object" ? bot : {};
  var options =
    question && Array.isArray(question.options) ? question.options : [];
  var correctIndex = question ? Number(question.correctIndex) : -1;
  var streak =
    Number.isFinite(wrongStreak) && wrongStreak > 0 ? Math.floor(wrongStreak) : 0;
  var validCorrect =
    Number.isInteger(correctIndex) &&
    correctIndex >= 0 &&
    correctIndex < options.length;

  var accuracy = clampNumber(cfg.accuracy, 1, 0, 1);
  var streakRecovery = clampNumber(cfg.streakRecovery, 0, 0, 0.3);
  if (streakRecovery > 0 && streak > 0) {
    accuracy = Math.min(0.99, accuracy + streakRecovery * streak);
  }

  if (validCorrect && random() < accuracy) {
    return { optionIndex: correctIndex, isCorrect: true, wrongStreak: 0 };
  }

  var wrongIndexes = [];
  var i;
  for (i = 0; i < options.length; i += 1) {
    if (i !== correctIndex) wrongIndexes.push(i);
  }

  if (!wrongIndexes.length) {
    // Degenerate question with no distinct wrong option: answer the only choice.
    return {
      optionIndex: validCorrect ? correctIndex : 0,
      isCorrect: validCorrect,
      wrongStreak: streak,
    };
  }

  var pick = wrongIndexes[
    Math.min(wrongIndexes.length - 1, Math.floor(random() * wrongIndexes.length))
  ];
  return { optionIndex: pick, isCorrect: false, wrongStreak: streak + 1 };
}

module.exports = {
  MIN_ABS_DELAY_MS: MIN_ABS_DELAY_MS,
  MAX_ABS_DELAY_MS: MAX_ABS_DELAY_MS,
  DIFFICULTY_PRESETS: DIFFICULTY_PRESETS,
  DIFFICULTY_LABELS: DIFFICULTY_LABELS,
  normalizeBotDifficulty: normalizeBotDifficulty,
  buildBotConfig: buildBotConfig,
  computeBotDelayMs: computeBotDelayMs,
  readingTimeMs: readingTimeMs,
  chooseBotAnswer: chooseBotAnswer,
};
