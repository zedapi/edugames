"use strict";

const EASY = -100;
const BEHIND = 4;
const THINK_MS = 2400;
const SHORTEST_MS = 600;
const LONGEST_MS = 6000;
const TYPICAL_SHARE = 0.7;

function skillFor({ rating, special }, question, { form, behind }) {
  if (!special) return rating;
  const extra = {
    table: question.skill === "table",
    ready: question.skill === "ready",
    easy: question.difficulty <= EASY,
    behind: behind >= BEHIND,
  };
  if (special.when === "form") return rating + form * special.bonus;
  return rating + (extra[special.when] ? special.bonus : 0);
}

function answerQuestion(character, question, situation, random) {
  const known = 1 / (1 + 10 ** ((question.difficulty - skillFor(character, question, situation)) / 400));
  const pause = THINK_MS * character.pace * (1.5 - 0.9 * known) * Math.exp(character.spread * random.normal());
  const thinking = Math.round(Math.min(LONGEST_MS, Math.max(SHORTEST_MS, pause)));
  if (random.next() < 0.1 + 0.9 * known) return { thinking, pick: question.correct };
  const wrong = question.options.map((_, index) => index).filter((index) => index !== question.correct);
  const typical = question.typical.length > 0 && random.next() < TYPICAL_SHARE;
  return { thinking, pick: random.pick(typical ? question.typical : wrong) };
}

module.exports = { answerQuestion };
