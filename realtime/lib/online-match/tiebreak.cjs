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

function pickQuestion({
  bank,
  hostAsked,
  guestAsked,
  hostRecent = hostAsked,
  guestRecent = guestAsked,
  generate,
  random = Math.random,
}) {
  if (generate) {
    const recent = lastKeys(hostRecent, guestRecent, REPEAT_DISTANCE);
    let question = generate();
    for (let attempt = 1; attempt < GENERATE_ATTEMPTS && recent.has(questionKey(question)); attempt += 1) {
      question = generate();
    }
    return question;
  }

  const host = new Set(hostAsked.map(questionKey));
  const guest = new Set(guestAsked.map(questionKey));
  const seenBy = (question) => Number(host.has(questionKey(question))) + Number(guest.has(questionKey(question)));
  const group = [0, 2, 1]
    .map((times) => bank.filter((question) => seenBy(question) === times))
    .find((questions) => questions.length);

  for (let count = REPEAT_DISTANCE; count > 0; count -= 1) {
    const recent = lastKeys(hostRecent, guestRecent, count);
    const older = group.filter((question) => !recent.has(questionKey(question)));
    if (older.length) return pickFrom(older, random);
  }
  return pickFrom(group, random);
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

function tiebreakResult({ rightSide, host, guest }) {
  if (rightSide) return rightSide;
  if (!mayAnswer(host) && !mayAnswer(guest)) return "draw";
  return "";
}

module.exports = { pickQuestion, needsTiebreak, mayAnswer, tiebreakResult };
