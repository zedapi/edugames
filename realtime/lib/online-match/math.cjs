"use strict";

const crypto = require("crypto");
const { buildMathExpression, mathDifficultyRange } = require("../math-questions.cjs");
const { MIN_DISTINCT_QUESTIONS } = require("./rules.cjs");

const LEVELS = [1, 2, 3];
const EQUAL_PERCENT = 33;
const UNIQUE_ATTEMPTS = 24;
const COMPARE_OPTIONS = Object.freeze(["<", "=", ">"]);

function defaultRandomInt(min, max) {
  return crypto.randomInt(Math.min(min, max), Math.max(min, max) + 1);
}

function distinctCount(operation, range, enough) {
  const seen = new Set();
  const path = [];
  while (seen.size < enough) {
    let depth = 0;
    const expression = buildMathExpression(operation, range.min, range.max, (min, max) => {
      if (depth === path.length) path.push({ value: Math.min(min, max), last: Math.max(min, max) });
      depth += 1;
      return path[depth - 1].value;
    });
    seen.add(expression.text);
    while (path.length && path[path.length - 1].value >= path[path.length - 1].last) path.pop();
    if (!path.length) break;
    path[path.length - 1].value += 1;
  }
  return seen.size;
}

function hasEnough(operation, range) {
  return distinctCount(operation, range, MIN_DISTINCT_QUESTIONS) >= MIN_DISTINCT_QUESTIONS;
}

function rangeFor(operation, difficulty) {
  const chosen = mathDifficultyRange(difficulty);
  if (hasEnough(operation, chosen)) return { min: chosen.min, max: chosen.max, widened: false };

  const wider = LEVELS.map(mathDifficultyRange).find(
    (range) => range.min > chosen.min && hasEnough(operation, range),
  );
  if (wider) return { min: wider.min, max: wider.max, widened: true };

  return {
    min: mathDifficultyRange(LEVELS[0]).min,
    max: mathDifficultyRange(LEVELS[LEVELS.length - 1]).max,
    widened: true,
  };
}

function buildQuestion(operation, range, randomInt = defaultRandomInt) {
  if (operation !== "compare") {
    return buildMathExpression(operation, range.min, range.max, randomInt);
  }

  if (randomInt(1, 100) <= EQUAL_PERCENT) {
    const value = randomInt(range.min, range.max);
    return buildMathExpression(operation, value, value, randomInt);
  }

  let expression = buildMathExpression(operation, range.min, range.max, randomInt);
  while (expression.answer === "=") {
    expression = buildMathExpression(operation, range.min, range.max, randomInt);
  }
  return expression;
}

function neighbouringRows({ op, a, b }) {
  if (op === "*") return [(a - 1) * b, (a + 1) * b, a * (b - 1), a * (b + 1)];
  if (op === "/") return [b - 1, b + 1].filter((row) => row > 1).map((row) => Math.round(a / row));
  return [];
}

function wrongOptions(expression, randomInt = defaultRandomInt) {
  const { answer } = expression;
  const sameLastDigit = [answer - 10, answer + 10].filter((value) => value >= 0);
  const picked = new Set([sameLastDigit[randomInt(0, sameLastDigit.length - 1)]]);
  const pool = Array.from(
    new Set([answer - 1, answer + 1, ...sameLastDigit, ...neighbouringRows(expression)]),
  ).filter((value) => value >= 0 && value !== answer && !picked.has(value));

  while (picked.size < 3 && pool.length) {
    picked.add(pool.splice(randomInt(0, pool.length - 1), 1)[0]);
  }
  for (let off = 2; picked.size < 3; off += 1) {
    picked.add(answer + off);
  }
  return Array.from(picked);
}

function optionsFor(expression, randomInt = defaultRandomInt) {
  if (expression.op === "compare") return COMPARE_OPTIONS.slice();
  return [expression.answer, ...wrongOptions(expression, randomInt)].map(String);
}

function toQuestion(expression, number, randomInt) {
  return {
    id: -number,
    text: expression.text,
    correct: String(expression.answer),
    options: optionsFor(expression, randomInt),
  };
}

function buildBank(count, operations, difficulty, options = {}) {
  const randomInt = options.randomInt || defaultRandomInt;
  const chosen = Array.isArray(operations) && operations.length ? operations : ["+"];
  const ranges = new Map(chosen.map((operation) => [operation, rangeFor(operation, difficulty)]));
  const used = new Map();
  const timesUsed = (expression) => used.get(expression.text) || 0;
  const questions = [];

  for (let index = 0; index < count; index += 1) {
    const operation = chosen[randomInt(0, chosen.length - 1)];
    const range = ranges.get(operation);
    let expression = buildQuestion(operation, range, randomInt);
    const equal = expression.answer === "=";
    for (let attempt = 1; attempt < UNIQUE_ATTEMPTS && timesUsed(expression) > 0; attempt += 1) {
      const next = buildQuestion(operation, range, randomInt);
      if ((next.answer === "=") === equal && timesUsed(next) < timesUsed(expression)) expression = next;
    }
    used.set(expression.text, timesUsed(expression) + 1);
    questions.push(toQuestion(expression, index + 1, randomInt));
  }

  return {
    questions,
    widened: Array.from(ranges.values()).some((range) => range.widened),
  };
}

module.exports = {
  distinctCount,
  rangeFor,
  buildQuestion,
  wrongOptions,
  optionsFor,
  buildBank,
};
