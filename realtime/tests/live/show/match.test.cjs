"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { answerQuestion } = require("../../../live/show/bots.cjs");
const { KINDS, makeCalculation } = require("../../../live/show/calculations.cjs");
const { createDealer } = require("../../../live/show/questions.cjs");
const { createRandom } = require("../../../live/show/random.cjs");
const { characters, oneMatch, seedOf, uzbek } = require("./support/measure.cjs");
const { readingOf } = require("./support/walk.cjs");

const [sage, counter, steady, watcher, stubborn, lucky, swift] = characters;
const CALM = { form: 0, behind: 0 };
const pickWrong = (question) => (question.correct + 1) % question.options.length;
const rightAfter = (...times) => (player, question) => ({ thinking: times[player === sage ? 0 : 1], pick: question.correct });

function solve(text) {
  const [, a, sign, b] = text.match(/^(\d+) ([+−×÷]) (\d+) = \?$/);
  return { "+": +a + +b, "−": a - b, "×": a * b, "÷": a / b }[sign];
}

test("the kinds of rounds stand where the specification puts them", () => {
  const { rounds } = oneMatch({ players: [sage, steady], seed: 3, answer: (_, question) => ({ thinking: 1000, pick: pickWrong(question) }) });
  const ready = rounds.filter(({ question }) => question.skill === "ready");
  assert.deepEqual(ready.map(({ number }) => number), [2, 5, 7, 10, 12, 15]);
});

test("a right answer gives two points and the faster of two right ones a third", () => {
  const { rounds } = oneMatch({ players: [sage, steady], seed: 1, answer: rightAfter(900, 901) });
  assert.deepEqual(rounds[0].answers.map(({ gained, faster }) => [gained, faster]), [[3, true], [2, false]]);
  const even = oneMatch({ players: [sage, steady], seed: 1, answer: rightAfter(900, 900) });
  assert.deepEqual(even.rounds[0].answers.map(({ gained, faster }) => [gained, faster]), [[2, false], [2, false]]);
  const alone = oneMatch({
    players: [sage, steady],
    seed: 1,
    answer: (player, question) => ({ thinking: player === sage ? 5000 : 700, pick: player === sage ? question.correct : pickWrong(question) }),
  });
  assert.deepEqual(alone.rounds.map(({ scores }) => scores), [[2, 0], [4, 0], [6, 0], [8, 0], [10, 0], [12, 0], [14, 0]]);
  assert.deepEqual([alone.side, alone.scores], [0, [14, 0]]);
});

test("a draw stands in a group and is played out in a knockout, by time and then by rating", () => {
  const drawn = (options) => oneMatch({ players: [steady, sage], seed: 5, rounds: 9, ...options });
  const wrongAfter = (own, other) => (player, question) => ({ thinking: player === steady ? own : other, pick: pickWrong(question) });
  assert.deepEqual([drawn({ answer: wrongAfter(900, 900) }).rounds.length, drawn({ answer: wrongAfter(900, 900) }).side], [9, null]);
  const byTime = drawn({ knockout: true, answer: wrongAfter(900, 901) });
  assert.deepEqual([byTime.rounds.length, byTime.side, byTime.scores], [14, 0, [0, 0]]);
  assert.ok(byTime.rounds.slice(9).every(({ extra, question }) => extra && question.skill !== "ready"));
  assert.equal(drawn({ knockout: true, answer: wrongAfter(900, 900) }).side, 1);
  let asked = 0;
  const lateRight = (player, question) => {
    asked += 1;
    return { thinking: 900, pick: asked > 20 && player === steady ? question.correct : pickWrong(question) };
  };
  const decided = drawn({ knockout: true, answer: lateRight });
  assert.deepEqual([decided.rounds.length, decided.side, decided.scores], [11, 0, [2, 0]]);
});

test("a bot thinks between 0.6 and 6 seconds after 3 to 6 seconds of reading, or 10 for four calculations", () => {
  const times = new Set();
  for (let seed = 1; seed <= 200; seed += 1) {
    oneMatch({ players: [lucky, swift], seed }).rounds.forEach(({ reading, question, answers }) => {
      assert.equal(reading, readingOf(question));
      times.add(reading);
      assert.ok(answers.every(({ thinking }) => Number.isInteger(thinking) && thinking >= 600 && thinking <= 6000));
    });
  }
  assert.ok(times.has(10000) && Array.from(times).some((time) => time < 3500) && Array.from(times).some((time) => time > 5000 && time <= 6000));
});

test("the form of the day is drawn anew before each match and stays until its end", () => {
  const forms = [];
  for (let seed = 1; seed <= 2000; seed += 1) {
    const own = new Set();
    const note = (player, question, { form }) => {
      if (player === lucky) own.add(form);
      return { thinking: 900, pick: pickWrong(question) };
    };
    oneMatch({ players: [lucky, steady], seed, rounds: 3, answer: note });
    assert.equal(own.size, 1);
    forms.push(...own);
  }
  const middle = forms.reduce((sum, form) => sum + form, 0) / forms.length;
  const spread = Math.sqrt(forms.reduce((sum, form) => sum + (form - middle) ** 2, 0) / forms.length);
  assert.ok(Math.abs(middle) < 0.07 && Math.abs(spread - 1) < 0.05, middle + " " + spread);
});

function shareRight(player, question, situation = CALM) {
  const random = createRandom(seedOf(1), player.key);
  let right = 0;
  for (let count = 0; count < 20000; count += 1) right += Number(answerQuestion(player, question, situation, random).pick === question.correct);
  return right / 20000;
}

test("the chance of a right answer follows rating, special and difficulty", () => {
  const question = (skill, difficulty) => ({ skill, difficulty, options: ["1", "2", "3", "4"], correct: 2, typical: [] });
  const expected = (rating, difficulty) => 0.1 + 0.9 / (1 + 10 ** ((difficulty - rating) / 400));
  [
    [sage, question("sum", 10), CALM, 130],
    [counter, question("table", 0), CALM, 190],
    [counter, question("sum", 10), CALM, 20],
    [watcher, question("ready", 50), CALM, 180],
    [stubborn, question("sum", 10), { form: 0, behind: 3 }, 35],
    [stubborn, question("sum", 10), { form: 0, behind: 4 }, 95],
    [lucky, question("sum", 10), { form: -2, behind: 0 }, -145],
    [swift, question("ready", -100), CALM, 110],
    [swift, question("sum", -50), CALM, 0],
    [steady, question("ready", 50), CALM, 70],
  ].forEach(([player, asked, situation, rating]) => {
    const share = shareRight(player, asked, situation);
    assert.ok(Math.abs(share - expected(rating, asked.difficulty)) < 0.015, player.key + " " + share);
  });
});

test("a mistake is a typical one in about 70 of 100 cases beyond chance", () => {
  const random = createRandom(seedOf(2), "mistakes");
  const question = { skill: "table", difficulty: 2000, options: ["1", "2", "3", "4"], correct: 0, typical: [3] };
  const wrong = Array.from({ length: 20000 }, () => answerQuestion(steady, question, CALM, random).pick).filter((pick) => pick !== 0);
  const share = wrong.filter((pick) => pick === 3).length / wrong.length;
  assert.ok(Math.abs(share - 0.8) < 0.015, String(share));
});

test("every kind of calculation is right, inside its difficulty, and has four answers", () => {
  const inside = {
    "-300": ({ a, b, sign }) => a <= 9 && b <= 9 && "+−".includes(sign),
    "-50": ({ a, b, sign }) => a > 9 && b > 9 && (sign === "+" ? (a % 10) + (b % 10) < 10 && a + b < 100 : a % 10 >= b % 10),
    10: ({ a, b, sign }) => a > 9 && b > 9 && (sign === "+" ? (a % 10) + (b % 10) > 9 || a + b > 99 : a % 10 < b % 10),
    "-150": ({ a, b, sign }) => sign === "×" && a <= 9 && b <= 9 && Math.min(a, b) <= 5,
    0: ({ a, b, sign }) => (sign === "×" ? a > 5 && b > 5 && a <= 9 && b <= 9 : sign === "÷" && b <= 9 && a / b <= 9),
    150: ({ a, b, sign }) => sign === "÷" && a > 9 && a < 100 && b <= 9 && a / b > 10,
    250: ({ a, b, sign }) => sign === "×" && a > 9 && a < 100 && b <= 9,
  };
  assert.deepEqual(KINDS.map(({ difficulty }) => String(difficulty)).sort(), Object.keys(inside).sort());
  KINDS.forEach((kind) => {
    const random = createRandom(seedOf(4), String(kind.difficulty));
    for (let count = 0; count < 500; count += 1) {
      const question = makeCalculation(kind, new Set(), random);
      const answer = solve(question.text);
      const [, a, sign, b] = question.text.match(/^(\d+) (.) (\d+)/);
      assert.ok(inside[kind.difficulty]({ a: Number(a), b: Number(b), sign }), question.text);
      assert.equal(question.options[question.correct], String(answer));
      assert.equal(new Set(question.options).size, 4);
      assert.ok(question.options.every((option) => /^\d+$/.test(option)));
      assert.equal(question.typical.length, 2);
      assert.ok(question.typical.every((index) => index !== question.correct));
    }
  });
});

test("a used up kind of calculation gives way to another instead of repeating", () => {
  const dealer = createDealer({ ...uzbek, cursor: { easy: 0, medium: 0 } });
  const random = createRandom(seedOf(6), "many");
  const asked = Array.from({ length: 600 }, () => dealer.calculation("middle", random).id);
  assert.equal(new Set(asked).size, 600);
});

test("the place in the question file moves on and begins again after the last one", () => {
  const last = uzbek.easy.length - 2;
  const dealer = createDealer({ ...uzbek, cursor: { easy: last + 3 * uzbek.easy.length, medium: 5 } });
  const random = createRandom(seedOf(7), "ready");
  const dealt = { "-100": [], 50: [] };
  while (dealt["-100"].length < 4 || dealt[50].length < 4) {
    const question = dealer.ready("middle", random);
    dealt[question.difficulty].push(question.id);
    const source = uzbek[question.difficulty === 50 ? "medium" : "easy"].find(({ id }) => id === question.id);
    assert.equal(question.options[question.correct], source.options[source.correct]);
    assert.deepEqual(question.options.toSorted(), source.options.toSorted());
  }
  assert.deepEqual(dealt["-100"].slice(0, 4), [last, last + 1, 0, 1].map((index) => uzbek.easy[index].id));
  assert.deepEqual(dealt[50].slice(0, 4), [5, 6, 7, 8].map((index) => uzbek.medium[index].id));
  assert.deepEqual(dealer.used(), [dealt["-100"].length, dealt[50].length]);
});
