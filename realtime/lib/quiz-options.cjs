"use strict";

const MIN_PLAYABLE_OPTIONS = 2;
const MAX_OPTIONS = 4;

function playableOptions(texts, correctIndex) {
  const source = Array.isArray(texts) ? texts : [];
  const correct = Number(correctIndex);
  const items = [];
  let hasCorrect = false;

  for (let index = 0; index < MAX_OPTIONS; index += 1) {
    const text = String(source[index] == null ? "" : source[index]).trim();
    if (text === "") continue;

    const isCorrect = index === correct;
    if (isCorrect) hasCorrect = true;
    items.push({ text, isCorrect });
  }

  if (items.length < MIN_PLAYABLE_OPTIONS || !hasCorrect) return null;

  return items;
}

function correctOptionIndex(value) {
  const index = parseInt(String(value == null ? "" : value), 10);
  if (!Number.isFinite(index) || index < 0) return 0;

  return Math.min(MAX_OPTIONS - 1, index);
}

function playableRowOptions(row) {
  const source = row || {};

  return playableOptions(
    [source.option_a, source.option_b, source.option_c, source.option_d],
    correctOptionIndex(source.correct_option),
  );
}

function isSelectableOption(question, optionIndex) {
  const options = question && Array.isArray(question.options) ? question.options : [];
  const index = Number(optionIndex);

  return Number.isInteger(index) && index >= 0 && index < options.length;
}

function emptyOptionCounts(question) {
  const options = question && Array.isArray(question.options) ? question.options : [];
  const size = Math.min(MAX_OPTIONS, Math.max(MIN_PLAYABLE_OPTIONS, options.length));

  return new Array(size).fill(0);
}

module.exports = {
  MIN_PLAYABLE_OPTIONS,
  MAX_OPTIONS,
  playableOptions,
  correctOptionIndex,
  playableRowOptions,
  isSelectableOption,
  emptyOptionCounts,
};
