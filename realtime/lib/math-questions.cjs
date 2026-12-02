"use strict";

const crypto = require("crypto");

/*
 * Expression rules for the generated maths rounds, shared by the online game
 * and mirrored by the offline tug-of-war client:
 *
 *   +  both operands inside the chosen digit level
 *   -  b < a, so the answer is positive and never zero
 *   *  a inside the level, b a single digit in [2, 9]
 *   /  exact division, b a single digit in [2, min(9, max/2)], quotient >= 2
 *
 * Keeping the second operand of * and / single-digit is the mental-arithmetic
 * convention this project already follows in
 * resources/free-games/mental-arithmetic/generator.js. Without it a 3-digit
 * round multiplies two 3-digit numbers and asks things like 512925 / 525.
 */

const DIFFICULTY_RANGES = {
    1: { min: 1, max: 9 },
    2: { min: 10, max: 99 },
    3: { min: 100, max: 999 },
};

const UNIQUE_ATTEMPTS = 24;

function defaultRandomInt(min, max) {
    const low = Math.min(min, max);
    const high = Math.max(min, max);

    return crypto.randomInt(low, high + 1);
}

function mathDifficultyRange(difficulty) {
    return DIFFICULTY_RANGES[String(difficulty)] || DIFFICULTY_RANGES[1];
}

function buildMathExpression(op, rangeMin, rangeMax, randomInt) {
    const rand = typeof randomInt === "function" ? randomInt : defaultRandomInt;
    let a = 0;
    let b = 0;

    switch (op) {
        case "-":
            a = rand(Math.max(rangeMin + 1, 2), rangeMax);
            b = rand(rangeMin, a - 1);

            return { op: op, a: a, b: b, answer: a - b, text: a + " - " + b + " = ?" };
        case "*":
            a = rand(Math.max(rangeMin, 2), rangeMax);
            b = rand(2, Math.min(9, rangeMax));

            return { op: op, a: a, b: b, answer: a * b, text: a + " x " + b + " = ?" };
        case "/": {
            b = rand(2, Math.min(9, Math.floor(rangeMax / 2)));
            const quotientMax = Math.floor(rangeMax / b);
            const quotientMin = Math.max(2, Math.ceil(rangeMin / b));
            const quotient = rand(quotientMin, quotientMax);
            a = quotient * b;

            return { op: op, a: a, b: b, answer: quotient, text: a + " / " + b + " = ?" };
        }
        case "compare":
            a = rand(rangeMin, rangeMax);
            b = rand(rangeMin, rangeMax);

            return {
                op: op,
                a: a,
                b: b,
                answer: a === b ? "=" : a > b ? ">" : "<",
                text: a + " ? " + b,
            };
        default:
            a = rand(rangeMin, rangeMax);
            b = rand(rangeMin, rangeMax);

            return { op: "+", a: a, b: b, answer: a + b, text: a + " + " + b + " = ?" };
    }
}

/*
 * A player works straight through the bank, so the same expression coming up
 * again reads as a broken quiz. Small ranges genuinely run out of distinct
 * expressions (1-digit division has a handful), and there the retry budget
 * simply lapses rather than looping forever.
 */
function buildMathExpressionBank(count, operations, difficulty, options) {
    const opts = options || {};
    const rand = typeof opts.randomInt === "function" ? opts.randomInt : defaultRandomInt;
    const ops = Array.isArray(operations) && operations.length ? operations : ["+"];
    const pickOperation =
        typeof opts.pickOperation === "function"
            ? opts.pickOperation
            : () => ops[rand(0, ops.length - 1)];
    const range = mathDifficultyRange(difficulty);
    const total = Math.max(0, Math.floor(Number(count) || 0));

    const seen = Object.create(null);
    const out = [];

    for (let i = 0; i < total; i += 1) {
        let expression = null;

        for (let attempt = 0; attempt < UNIQUE_ATTEMPTS; attempt += 1) {
            expression = buildMathExpression(pickOperation(), range.min, range.max, rand);

            if (!seen[expression.text]) {
                break;
            }
        }

        seen[expression.text] = true;
        out.push(expression);
    }

    return out;
}

module.exports = {
    buildMathExpression,
    buildMathExpressionBank,
    mathDifficultyRange,
};
