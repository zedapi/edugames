"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const {
  buildMathExpression,
  buildMathExpressionBank,
  mathDifficultyRange,
} = require("../lib/math-questions.cjs");

// A 3-digit round used to multiply and divide two 3-digit numbers, which put
// "512925 / 525 = ?" in front of a child who picked the 3-digit level. These
// tests lock the operand rules so that cannot come back.

const OPS = ["+", "-", "*", "/", "compare"];
const LEVELS = ["1", "2", "3"];

function sample(op, difficulty, times) {
  const range = mathDifficultyRange(difficulty);

  return Array.from({ length: times }, () =>
    buildMathExpression(op, range.min, range.max),
  );
}

test("every operand stays inside the chosen digit level", () => {
  LEVELS.forEach((level) => {
    const { min, max } = mathDifficultyRange(level);

    ["+", "-", "compare"].forEach((op) => {
      sample(op, level, 300).forEach((expression) => {
        assert.ok(
          expression.a >= min && expression.a <= max,
          `${op} level ${level}: a=${expression.a} outside ${min}..${max}`,
        );
        assert.ok(
          expression.b >= min && expression.b <= max,
          `${op} level ${level}: b=${expression.b} outside ${min}..${max}`,
        );
      });
    });
  });
});

test("multiplication keeps the first operand in level and the second single digit", () => {
  LEVELS.forEach((level) => {
    const { min, max } = mathDifficultyRange(level);

    sample("*", level, 300).forEach((expression) => {
      assert.ok(expression.a >= Math.max(min, 2) && expression.a <= max);
      assert.ok(expression.b >= 2 && expression.b <= 9);
      assert.equal(expression.answer, expression.a * expression.b);
    });
  });
});

test("division is exact, never by one, and the dividend stays in level", () => {
  LEVELS.forEach((level) => {
    const { min, max } = mathDifficultyRange(level);

    sample("/", level, 400).forEach((expression) => {
      assert.equal(expression.op, "/", `level ${level}: ${expression.text} is not a division`);
      assert.ok(expression.b >= 2 && expression.b <= 9, `divisor ${expression.b}`);
      assert.ok(
        expression.a >= min && expression.a <= max,
        `level ${level}: dividend ${expression.a} outside ${min}..${max}`,
      );
      assert.equal(expression.a % expression.b, 0, `${expression.text} is not exact`);
      assert.equal(expression.answer, expression.a / expression.b);
      assert.ok(expression.answer >= 2, `${expression.text} has a trivial answer`);
    });
  });
});

test("subtraction never asks for a negative or a zero answer", () => {
  LEVELS.forEach((level) => {
    sample("-", level, 400).forEach((expression) => {
      assert.ok(expression.a > expression.b, `${expression.text} is not positive`);
      assert.ok(expression.answer >= 1, `${expression.text} answers zero`);
    });
  });
});

test("addition answers its own operands", () => {
  sample("+", "3", 200).forEach((expression) => {
    assert.equal(expression.answer, expression.a + expression.b);
  });
});

test("compare answers the relation it printed", () => {
  sample("compare", "2", 300).forEach((expression) => {
    const expected =
      expression.a === expression.b ? "=" : expression.a > expression.b ? ">" : "<";
    assert.equal(expression.answer, expected);
  });
});

test("a bank of questions does not repeat an expression while the range allows it", () => {
  const bank = buildMathExpressionBank(200, OPS, "3");
  const texts = new Set(bank.map((expression) => expression.text));

  assert.equal(bank.length, 200);
  assert.equal(texts.size, 200);
});

test("a tiny range stops repeating rather than looping forever", () => {
  // 1-digit division has only a handful of legal expressions, so the bank is
  // allowed to repeat here — it just has to terminate and stay well formed.
  const bank = buildMathExpressionBank(60, ["/"], "1");

  assert.equal(bank.length, 60);
  bank.forEach((expression) => {
    assert.ok(expression.text.length > 0);
    assert.ok(Number.isFinite(Number(expression.answer)));
  });
});

test("an unknown difficulty falls back to the single digit range", () => {
  assert.deepEqual(mathDifficultyRange("9"), { min: 1, max: 9 });
  assert.deepEqual(mathDifficultyRange(undefined), { min: 1, max: 9 });
});

test("an injected rng makes the expression reproducible", () => {
  const lowest = (min) => min;

  assert.equal(buildMathExpression("*", 100, 999, lowest).text, "100 x 2 = ?");
  assert.equal(buildMathExpression("-", 10, 99, lowest).text, "11 - 10 = ?");
});
