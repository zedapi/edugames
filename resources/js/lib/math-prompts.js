/*
 * Expression rules for the generated maths rounds:
 *
 *   +  both operands inside the chosen digit level
 *   -  b < a, so the answer is positive and never zero
 *   *  a inside the level, b a single digit in [2, 9]
 *   /  exact division, b a single digit in [2, min(9, max/2)], quotient >= 2
 *
 * Keeping the second operand of * and / single-digit is the mental-arithmetic
 * convention this project already follows in
 * resources/free-games/mental-arithmetic/generator.js. Without it a 3-digit
 * round multiplies two 3-digit numbers and asks things like 512925 ÷ 525.
 *
 * realtime/lib/math-questions.cjs applies the same rules to the online game.
 */

const DIGIT_RANGES = {
    1: { min: 1, max: 9 },
    2: { min: 10, max: 99 },
    3: { min: 100, max: 999 },
};

export const digitRange = (level) => DIGIT_RANGES[String(level)] || DIGIT_RANGES[1];

export const randomInt = (min, max) => {
    const low = Math.min(min, max);
    const high = Math.max(min, max);

    return Math.floor(Math.random() * (high - low + 1)) + low;
};

export const buildArithmeticPrompt = (operator, range, rand = randomInt) => {
    const { min, max } = range;
    let a = min;
    let b = min;
    let answer = 0;
    let symbol = '+';

    switch (operator) {
        case '-':
            a = rand(Math.max(min + 1, 2), max);
            b = rand(min, a - 1);
            answer = a - b;
            symbol = '−';
            break;
        case '*':
            a = rand(Math.max(min, 2), max);
            b = rand(2, Math.min(9, max));
            answer = a * b;
            symbol = '×';
            break;
        case '/': {
            b = rand(2, Math.min(9, Math.floor(max / 2)));
            const quotientMax = Math.floor(max / b);
            const quotientMin = Math.max(2, Math.ceil(min / b));
            answer = rand(quotientMin, quotientMax);
            a = answer * b;
            symbol = '÷';
            break;
        }
        default:
            a = rand(min, max);
            b = rand(min, max);
            answer = a + b;
            symbol = '+';
            break;
    }

    return { kind: 'math', prompt: `${a} ${symbol} ${b} = ?`, answer: String(answer) };
};

export const buildComparePrompt = (range, rand = randomInt) => {
    const { min, max } = range;
    const left = rand(min, max);
    const forceEqual = Math.random() < 0.2;
    const right = forceEqual ? left : rand(min, max);

    return {
        kind: 'compare',
        prompt: `${left} ? ${right}`,
        answer: left === right ? '=' : left > right ? '>' : '<',
    };
};

/*
 * A round is only interesting while nobody is asked the same thing twice in a
 * row, so a short window of already shown prompts is resampled against before
 * one is accepted. Small ranges genuinely run out of distinct expressions, and
 * there the retry budget simply lapses instead of looping.
 */
export const createPromptHistory = (capacity = 8) => {
    const seen = [];

    return {
        pick(build) {
            for (let attempt = 0; attempt < 24; attempt += 1) {
                const prompt = build();

                if (!seen.includes(prompt.prompt)) {
                    this.remember(prompt.prompt);

                    return prompt;
                }
            }

            const fallback = build();
            this.remember(fallback.prompt);

            return fallback;
        },
        remember(prompt) {
            seen.push(prompt);

            while (seen.length > capacity) {
                seen.shift();
            }
        },
        reset() {
            seen.length = 0;
        },
    };
};
