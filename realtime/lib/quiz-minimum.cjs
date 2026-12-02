"use strict";

const DEFAULT_MIN_QUESTIONS = 5;

function minQuestionsFromClaim(value) {
  const text = String(value == null ? "" : value).trim();
  if (!/^[0-9]+$/.test(text)) return DEFAULT_MIN_QUESTIONS;

  const minimum = Number(text);
  return minimum >= 1 ? minimum : DEFAULT_MIN_QUESTIONS;
}

function hasEnoughQuestions(playableCount, minimum) {
  return Number(playableCount) >= minQuestionsFromClaim(minimum);
}

module.exports = {
  DEFAULT_MIN_QUESTIONS,
  minQuestionsFromClaim,
  hasEnoughQuestions,
};
