"use strict";

const { buildMathExpression, mathDifficultyRange } = require("../lib/math-questions.cjs");
const { buildBotConfig, chooseBotAnswer, computeBotDelayMs } = require("../lib/bot.cjs");
const { resolveWinner } = require("../lib/winner.cjs");

const LIMIT_SEC = 60;
const ROPE_LIMIT = 300;
const ROPE_STEP = 50;
const WRONG_STEP = ROPE_STEP / 3;
const FEEDBACK_MS = 1000;
const OPTIONS = 4;
const DEAL_ATTEMPTS = 12;
const ALIASES =
  "fox owl bear wolf hare lynx deer hawk crane otter panda tiger lion eagle falcon dolphin turtle penguin koala camel horse swan beaver squirrel".split(
    " ",
  );
const PLANS = [
  { operations: ["+", "-"], difficulty: 1 },
  { operations: ["*"], difficulty: 1 },
  { operations: ["+", "-"], difficulty: 2 },
  { operations: ["*", "/"], difficulty: 1 },
  { operations: ["+", "-", "*"], difficulty: 1 },
];
const WINNER_SIDES = { host: "left", guest: "right", draw: "draw" };

function createDemoMatch(options) {
  const random = options.random || Math.random;
  const between = (low, high) => Math.min(low, high) + Math.floor(random() * (Math.abs(high - low) + 1));
  const plan = PLANS[options.index % PLANS.length];
  const range = mathDifficultyRange(plan.difficulty);
  const startedAt = options.at;
  const endsAt = startedAt + LIMIT_SEC * 1000;
  const id = "m-" + between(0x1000, 0xffff).toString(16);
  let position = 0;
  let finishedAt = null;
  let winner = null;

  function shuffled(list) {
    const items = list.slice();
    for (let index = items.length - 1; index > 0; index -= 1) {
      const other = between(0, index);
      [items[index], items[other]] = [items[other], items[index]];
    }
    return items;
  }

  function optionsFor(answer) {
    const values = new Set([answer]);
    const spread = Math.max(OPTIONS, Math.ceil(answer * 0.2));
    const nearby = [];
    for (let delta = 1; delta <= spread; delta += 1) {
      nearby.push(answer + delta);
      if (answer - delta >= 0) nearby.push(answer - delta);
    }
    shuffled(nearby).forEach((value) => {
      if (values.size < OPTIONS) values.add(value);
    });
    return shuffled(Array.from(values));
  }

  function deal(side, at) {
    let expression = null;
    for (let attempt = 0; attempt < DEAL_ATTEMPTS; attempt += 1) {
      const operation = plan.operations[between(0, plan.operations.length - 1)];
      expression = buildMathExpression(operation, range.min, range.max, between);
      if (!side.question || side.question.text !== expression.text) break;
    }
    const choices = optionsFor(expression.answer);
    side.question = {
      seq: side.question ? side.question.seq + 1 : 1,
      text: expression.text,
      options: choices.map(String),
      correctIndex: choices.indexOf(expression.answer),
      isCorrect: null,
      picked: null,
    };
    side.nextAt = at + computeBotDelayMs(side.bot, random);
  }

  function createSide(key, direction) {
    const side = {
      alias: { key, n: between(10, 99) },
      bot: buildBotConfig({
        difficulty: "medium",
        minDelayMs: 1400,
        maxDelayMs: 3000,
        accuracy: 0.75,
        jitterMs: 650,
        hesitationChance: 0.2,
        streakRecovery: 0.06,
      }),
      direction,
      score: 0,
      wrongStreak: 0,
      question: null,
      nextAt: startedAt,
    };
    deal(side, startedAt);
    return side;
  }

  function finish(reason, at) {
    finishedAt = at;
    winner =
      WINNER_SIDES[
        resolveWinner({ reason, ropePosition: position, hostScore: left.score, guestScore: right.score })
      ];
  }

  function act(side, at) {
    if (side.question.isCorrect !== null) {
      deal(side, at);
      return;
    }
    const answer = chooseBotAnswer(side.bot, side.question, side.wrongStreak, random);
    side.wrongStreak = answer.wrongStreak;
    side.question.isCorrect = answer.isCorrect;
    side.question.picked = answer.optionIndex;
    side.nextAt = at + FEEDBACK_MS;
    if (answer.isCorrect) side.score += 1;
    position += side.direction * (answer.isCorrect ? ROPE_STEP : -WRONG_STEP);
    position = Math.max(-ROPE_LIMIT, Math.min(ROPE_LIMIT, position));
    if (Math.abs(position) >= ROPE_LIMIT) finish("rope", at);
  }

  function publicSide(side) {
    const question = side.question;
    return {
      alias: { key: side.alias.key, n: side.alias.n },
      bot: true,
      score: side.score,
      question:
        finishedAt !== null
          ? null
          : {
              seq: question.seq,
              text: question.text,
              options: question.options.slice(),
              answered: question.isCorrect !== null,
              isCorrect: question.isCorrect,
              ...(question.isCorrect === null ? {} : { picked: question.picked }),
            },
    };
  }

  const names = shuffled(ALIASES);
  const left = createSide(names[0], -1);
  const right = createSide(names[1], 1);

  return {
    advance(at) {
      while (finishedAt === null) {
        const side = left.nextAt <= right.nextAt ? left : right;
        if (Math.min(side.nextAt, endsAt) > at) return;
        if (side.nextAt >= endsAt) finish("time", endsAt);
        else act(side, side.nextAt);
      }
    },
    finishedAt: () => finishedAt,
    view(at) {
      return {
        id,
        operations: plan.operations.slice(),
        difficulty: plan.difficulty,
        limitSec: LIMIT_SEC,
        remainingMs: Math.max(0, Math.round(endsAt - (finishedAt === null ? at : finishedAt))),
        rope: { position: Math.round(position), limit: ROPE_LIMIT },
        sides: { left: publicSide(left), right: publicSide(right) },
        winner,
      };
    },
  };
}

module.exports = { ALIASES, LIMIT_SEC, ROPE_LIMIT, createDemoMatch };
