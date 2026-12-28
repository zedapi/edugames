"use strict";

const { buildMathExpression } = require("../../lib/math-questions.cjs");

const TRIES = 60;
const OPTIONS = 4;
const TYPICAL_OPTIONS = 2;
const WRITTEN_SIGNS = { "+": "+", "−": "-", "×": "*", "·": "*", "÷": "/", ":": "/" };
const BARE_SUM = /^\D*(\d+) ([+−×·÷:]) (\d+)\?$/;
const SIGNS = { "+": "+", "-": "−", "*": "×", "/": "÷" };

const carries = ({ op, a, b }) => (op === "+" ? (a % 10) + (b % 10) > 9 || a + b > 99 : a % 10 < b % 10);

const builds = (operations, low, high) => operations.map((operation) => ({ operation, low, high }));

const KINDS = [
  { skill: "sum", difficulty: -300, builds: builds(["+", "-"], 1, 9), fits: () => true },
  { skill: "sum", difficulty: -50, builds: builds(["+", "-"], 10, 99), fits: (expression) => !carries(expression) },
  { skill: "sum", difficulty: 10, builds: builds(["+", "-"], 10, 99), fits: carries },
  { skill: "table", difficulty: -150, builds: builds(["*"], 2, 9), fits: ({ a, b }) => Math.min(a, b) <= 5 },
  {
    skill: "table",
    difficulty: 0,
    builds: builds(["*"], 6, 9).concat(builds(["/"], 4, 81)),
    fits: ({ op, b, answer }) => (op === "*" ? b >= 6 : answer <= 9),
  },
  { skill: "table", difficulty: 150, builds: builds(["/"], 20, 99), fits: ({ answer }) => answer > 10 && answer % 10 > 0 },
  { skill: "table", difficulty: 250, builds: builds(["*"], 11, 99), fits: ({ a }) => a % 10 > 0 },
];

function sumOf(text) {
  const [, a, sign, b] = text.match(BARE_SUM) || [];
  return sign ? a + WRITTEN_SIGNS[sign] + b : null;
}

function mistakes({ op, a, b, answer }) {
  const values = [answer - 1, answer + 1, answer - 10, answer + 10];
  if (op === "+") values.push(Math.abs(a - b));
  if (op === "-" || op === "*") values.push(a + b);
  if (op === "*") values.push(answer - a, answer + a, answer - b, answer + b);
  return Array.from(new Set(values)).filter((value) => value >= 0 && value !== answer);
}

function optionsFor(expression, random) {
  const typical = mistakes(expression);
  const near = [];
  for (let distance = 2; distance <= 9; distance += 1) near.push(expression.answer - distance, expression.answer + distance);
  const plain = near.filter((value) => value >= 0 && !typical.includes(value));
  const chosen = random.shuffled(typical).slice(0, TYPICAL_OPTIONS);
  const values = random.shuffled([
    expression.answer,
    ...chosen,
    ...random.shuffled(plain).slice(0, OPTIONS - 1 - chosen.length),
  ]);
  return {
    options: values.map(String),
    correct: values.indexOf(expression.answer),
    typical: chosen.map((value) => values.indexOf(value)),
  };
}

function makeCalculation(kind, used, random) {
  for (let attempt = 0; attempt < TRIES; attempt += 1) {
    const { operation, low, high } = random.pick(kind.builds);
    const expression = buildMathExpression(operation, low, high, random.between);
    const id = expression.a + expression.op + expression.b;
    if (kind.fits(expression) && !used.has(id)) {
      used.add(id);
      return {
        id,
        text: expression.a + " " + SIGNS[expression.op] + " " + expression.b + " = ?",
        skill: kind.skill,
        difficulty: kind.difficulty,
        ...optionsFor(expression, random),
      };
    }
  }
  return null;
}

module.exports = { KINDS, makeCalculation, sumOf };
