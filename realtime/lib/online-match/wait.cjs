"use strict";

const { RIGHT_HOLD_MS, WRONG_WAITS } = require("./rules.cjs");

function waitAfterWrong(wrongCount) {
  return WRONG_WAITS.find((step) => wrongCount <= step.upTo).ms;
}

function holdFor(isCorrect, wrongCount) {
  return isCorrect ? RIGHT_HOLD_MS : waitAfterWrong(wrongCount);
}

module.exports = { waitAfterWrong, holdFor };
