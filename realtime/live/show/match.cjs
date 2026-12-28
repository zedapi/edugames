"use strict";

const { MIX_NAMES } = require("./questions.cjs");

const READY_ROUNDS = [2, 5, 7, 10, 12, 15];
const LEAD = 14;
const EXTRA_ROUNDS = 5;
const RIGHT_POINTS = 2;
const FASTER_POINT = 1;
const COMPARING_MS = 10000;
const CALCULATION = /^\d+ [+−×÷] \d+$/;

const lengthOf = (text) => Array.from(text).length;

function readingTime({ text, options }) {
  if (options.every((option) => CALCULATION.test(option))) return COMPARING_MS;
  const characters = options.reduce((sum, option) => sum + lengthOf(option), lengthOf(text));
  return Math.min(6000, Math.max(3000, 2500 + 45 * characters));
}

function grade(answers, correct) {
  const right = answers.map(({ pick }) => pick === correct);
  return answers.map((answer, side) => {
    const faster = right[0] && right[1] && answer.thinking < answers[1 - side].thinking;
    return { ...answer, right: right[side], faster, gained: right[side] ? RIGHT_POINTS + (faster ? FASTER_POINT : 0) : 0 };
  });
}

function decideTie(players, times) {
  if (times[0] !== times[1]) return times[0] < times[1] ? 0 : 1;
  return players[0].rating >= players[1].rating ? 0 : 1;
}

function playMatch({ players, rounds, mix, knockout, dealer, random, answer }) {
  const forms = players.map(() => random.normal());
  const scores = [0, 0];
  const times = [0, 0];
  const played = [];
  let lead = 0;
  while (played.length < rounds || (knockout && lead === 0 && played.length < rounds + EXTRA_ROUNDS)) {
    const number = played.length + 1;
    const extra = number > rounds;
    const own = mix === "mixed" ? random.pick(MIX_NAMES) : mix;
    const question = !extra && READY_ROUNDS.includes(number) ? dealer.ready(own, random) : dealer.calculation(own, random);
    const answers = grade(
      players.map((player, side) =>
        answer(player, question, { form: forms[side], behind: scores[1 - side] - scores[side] }, random),
      ),
      question.correct,
    );
    answers.forEach((given, side) => {
      scores[side] += given.gained;
      times[side] += given.thinking;
    });
    played.push({ number, extra, question, reading: readingTime(question), answers, scores: scores.slice() });
    lead = scores[0] - scores[1];
    if (!extra && Math.abs(lead) >= LEAD) break;
  }
  const side = lead === 0 ? (knockout ? decideTie(players, times) : null) : lead > 0 ? 0 : 1;
  return { rounds: played, scores, side };
}

module.exports = { playMatch };
