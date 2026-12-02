import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import {
    buildArithmeticPrompt,
    buildComparePrompt,
    createPromptHistory,
    digitRange,
} from '../../resources/js/lib/math-prompts.js';

/*
 * A 3-digit tug-of-war round used to multiply and divide two 3-digit numbers,
 * which put "512925 ÷ 525 = ?" in front of a child who picked the 3-digit
 * level. These tests lock the operand rules so that cannot come back.
 */

const LEVELS = [1, 2, 3];

const parse = (prompt) => {
    const [, a, symbol, b] = prompt.match(/^(\d+) (.) (\d+) = \?$/);

    return { a: Number(a), symbol, b: Number(b) };
};

const sample = (operator, level, times) =>
    Array.from({ length: times }, () => buildArithmeticPrompt(operator, digitRange(level)));

describe('digitRange', () => {
    it('maps each level and falls back to a single digit', () => {
        assert.deepEqual(digitRange(1), { min: 1, max: 9 });
        assert.deepEqual(digitRange(2), { min: 10, max: 99 });
        assert.deepEqual(digitRange(3), { min: 100, max: 999 });
        assert.deepEqual(digitRange(7), { min: 1, max: 9 });
        assert.deepEqual(digitRange(undefined), { min: 1, max: 9 });
    });
});

describe('buildArithmeticPrompt', () => {
    it('keeps addition operands inside the chosen level', () => {
        LEVELS.forEach((level) => {
            const { min, max } = digitRange(level);

            sample('+', level, 300).forEach(({ prompt, answer }) => {
                const { a, b } = parse(prompt);

                assert.ok(a >= min && a <= max, `${prompt} left outside ${min}..${max}`);
                assert.ok(b >= min && b <= max, `${prompt} right outside ${min}..${max}`);
                assert.equal(Number(answer), a + b);
            });
        });
    });

    it('never subtracts down to zero or below', () => {
        LEVELS.forEach((level) => {
            const { min, max } = digitRange(level);

            sample('-', level, 400).forEach(({ prompt, answer }) => {
                const { a, b } = parse(prompt);

                assert.ok(a > b, `${prompt} is not positive`);
                assert.ok(a >= min && a <= max, `${prompt} left outside ${min}..${max}`);
                assert.ok(b >= min && b <= max, `${prompt} right outside ${min}..${max}`);
                assert.equal(Number(answer), a - b);
            });
        });
    });

    it('multiplies a level-sized number by a single digit', () => {
        LEVELS.forEach((level) => {
            const { min, max } = digitRange(level);

            sample('*', level, 400).forEach(({ prompt, answer }) => {
                const { a, b } = parse(prompt);

                assert.ok(a >= Math.max(min, 2) && a <= max, `${prompt} left outside level`);
                assert.ok(b >= 2 && b <= 9, `${prompt} multiplier is not a single digit`);
                assert.equal(Number(answer), a * b);
            });
        });
    });

    it('divides exactly, never by one, and keeps the dividend in level', () => {
        LEVELS.forEach((level) => {
            const { min, max } = digitRange(level);

            sample('/', level, 500).forEach(({ prompt, answer }) => {
                const { a, symbol, b } = parse(prompt);

                assert.equal(symbol, '÷', `${prompt} is not a division`);
                assert.ok(b >= 2 && b <= 9, `${prompt} divisor is not a single digit`);
                assert.ok(a >= min && a <= max, `${prompt} dividend outside ${min}..${max}`);
                assert.equal(a % b, 0, `${prompt} is not exact`);
                assert.equal(Number(answer), a / b);
                assert.ok(Number(answer) >= 2, `${prompt} has a trivial answer`);
            });
        });
    });

    it('is reproducible under an injected rng', () => {
        const lowest = (min) => min;

        assert.equal(buildArithmeticPrompt('*', digitRange(3), lowest).prompt, '100 × 2 = ?');
        assert.equal(buildArithmeticPrompt('-', digitRange(2), lowest).prompt, '11 − 10 = ?');
    });
});

describe('buildComparePrompt', () => {
    it('answers the relation it printed', () => {
        Array.from({ length: 400 }, () => buildComparePrompt(digitRange(2))).forEach(
            ({ prompt, answer, kind }) => {
                const [left, right] = prompt.split(' ? ').map(Number);

                assert.equal(kind, 'compare');
                assert.equal(answer, left === right ? '=' : left > right ? '>' : '<');
            },
        );
    });
});

describe('createPromptHistory', () => {
    it('skips a prompt that is still inside the window', () => {
        const history = createPromptHistory(3);
        const queue = ['a', 'a', 'b'];
        let index = 0;

        history.pick(() => ({ prompt: 'a' }));
        const next = history.pick(() => ({ prompt: queue[Math.min(index++, queue.length - 1)] }));

        assert.equal(next.prompt, 'b');
    });

    it('gives up rather than looping when the range is exhausted', () => {
        const history = createPromptHistory(3);

        history.pick(() => ({ prompt: 'only' }));
        const next = history.pick(() => ({ prompt: 'only' }));

        assert.equal(next.prompt, 'only');
    });

    it('forgets everything on reset so a replay starts clean', () => {
        const history = createPromptHistory(5);

        history.pick(() => ({ prompt: 'x' }));
        history.reset();

        let calls = 0;
        history.pick(() => {
            calls += 1;

            return { prompt: 'x' };
        });

        assert.equal(calls, 1);
    });

    it('drops the oldest prompt once the window is full', () => {
        const history = createPromptHistory(2);

        ['a', 'b', 'c'].forEach((prompt) => history.remember(prompt));

        let calls = 0;
        const picked = history.pick(() => {
            calls += 1;

            return { prompt: 'a' };
        });

        assert.equal(picked.prompt, 'a');
        assert.equal(calls, 1);
    });
});
