"use strict";

const { REPEAT_DISTANCE } = require("./rules.cjs");
const { questionKey } = require("../question-queue.cjs");

const GENERATE_ATTEMPTS = 24;

function lastKeys(hostAsked, guestAsked, count) {
  return new Set(hostAsked.slice(-count).concat(guestAsked.slice(-count)).map(questionKey));
}

function pickFrom(pool, random) {
  return pool[Math.floor(random() * pool.length)];
}

function pickQuestion({ bank, hostAsked, guestAsked, generate, random = Math.random }) {
  if (generate) {
    const recent = lastKeys(hostAsked, guestAsked, REPEAT_DISTANCE);
    let question = generate();
    for (let attempt = 1; attempt < GENERATE_ATTEMPTS && recent.has(questionKey(question)); attempt += 1) {
      question = generate();
    }
    return question;
  }

  const seen = new Set(hostAsked.concat(guestAsked).map(questionKey));
  const unseen = bank.filter((question) => !seen.has(questionKey(question)));
  if (unseen.length) return pickFrom(unseen, random);

  for (let count = REPEAT_DISTANCE; count > 0; count -= 1) {
    const recent = lastKeys(hostAsked, guestAsked, count);
    const older = bank.filter((question) => !recent.has(questionKey(question)));
    if (older.length) return pickFrom(older, random);
  }
  return pickFrom(bank, random);
}

function needsTiebreak({ reason, hostScore, guestScore, hostAnswered, guestAnswered, hostGone, guestGone }) {
  return (
    (reason === "time" || reason === "questions") &&
    hostScore === guestScore &&
    hostAnswered + guestAnswered > 0 &&
    !hostGone &&
    !guestGone
  );
}

function mayAnswer(player) {
  return !player.tiebreakUsed && !player.gone;
}

function tiebreakResult({ rightSide, host, guest, timedOut }) {
  if (rightSide) return rightSide;
  if (timedOut || (!mayAnswer(host) && !mayAnswer(guest))) return "draw";
  return "";
}

module.exports = { pickQuestion, needsTiebreak, mayAnswer, tiebreakResult };
