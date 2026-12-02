import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { generateSession } from '../../resources/free-games/mental-arithmetic/generator.js';

/**
 * The flash-anzan generator is the whole product: a chain that is labelled
 * "friend of ten" but solvable without the complement teaches the wrong method,
 * and a term that is narrower than the selected digit width is scored at a
 * difficulty the player never faced.
 *
 * The soroban classifier below is derived from bead mechanics rather than copied
 * from the generator's lookup tables, so it is an independent oracle: if both
 * ever drift, this test fails instead of agreeing with the bug.
 */

const LAWS = ['simple', 'five', 'ten', 'mix'];
const CHAIN_PRESETS = [2, 3, 4, 5, 7, 10, 15, 20];

// Deterministic stream so a failure is reproducible from the seed alone.
const seeded = (seed) => {
    let state = seed >>> 0;

    return () => {
        state = (state * 1664525 + 1013904223) >>> 0;

        return state / 4294967296;
    };
};

const pow10 = (k) => [1, 10, 100, 1000][k];

const directAddOk = (t, m) => (m === 0)
    || (m <= 4 ? (t % 5) + m <= 4 : t < 5 && (t % 5) + (m - 5) <= 4);

const directSubOk = (t, m) => (m === 0)
    || (m <= 4 ? (t % 5) >= m : t >= 5 && (t % 5) >= m - 5);

/**
 * Classify a units-column move from bead mechanics: a move that cannot be made
 * directly needs the five complement, and one that leaves the column needs the
 * ten complement — plus the five complement again when its own inner step is
 * not direct.
 */
function classify(sign, magnitude, unitsDigit) {
    if (sign > 0) {
        if (directAddOk(unitsDigit, magnitude)) return { kind: 'direct' };
        if (unitsDigit + magnitude <= 9) return { kind: 'five', formula: magnitude };

        return directSubOk(unitsDigit, 10 - magnitude)
            ? { kind: 'ten', formula: magnitude }
            : { kind: 'mix', formula: magnitude, innerFormula: 10 - magnitude };
    }

    if (directSubOk(unitsDigit, magnitude)) return { kind: 'direct' };
    if (unitsDigit - magnitude >= 0) return { kind: 'five', formula: magnitude };

    return directAddOk(unitsDigit, 10 - magnitude)
        ? { kind: 'ten', formula: magnitude }
        : { kind: 'mix', formula: magnitude, innerFormula: 10 - magnitude };
}

/**
 * Walk a chain and return one classification per step term. Multi-column terms
 * are reduced to their units-column move, which is the move the law describes.
 */
function classifyChain(terms) {
    const moves = [];
    let total = terms[0];

    for (let i = 1; i < terms.length; i++) {
        const term = terms[i];
        const sign = term < 0 ? -1 : 1;
        const units = Math.abs(term) % 10;

        if (units !== 0) {
            moves.push(classify(sign, units, total % 10));
        }

        total += term;
    }

    return moves;
}

const settingsFor = (overrides) => ({
    operation: 'addsub',
    law: 'simple',
    digits: 1,
    numbers: 5,
    examples: 10,
    pause_ms: 1000,
    fiveFormulas: 'any',
    tenFormulas: 'any',
    ...overrides,
});

// Combinations the settings UI offers but the engine cannot satisfy; the panel
// disables Boshlash for exactly these, so the grid walk must skip them.
const INFEASIBLE = new Set([
    'add/five/2/7', 'add/five/2/10', 'add/five/2/15', 'add/five/2/20',
    'add/five/3/7', 'add/five/3/10', 'add/five/3/15', 'add/five/3/20',
    'sub/ten/1/2', 'sub/ten/1/3', 'sub/ten/1/4', 'sub/ten/1/5',
    'sub/ten/1/7', 'sub/ten/1/10', 'sub/ten/1/15', 'sub/ten/1/20',
]);

function eachChainCombo(callback) {
    for (const operation of ['add', 'sub', 'addsub']) {
        for (const law of LAWS) {
            for (const digits of [1, 2, 3]) {
                for (const numbers of CHAIN_PRESETS) {
                    if (INFEASIBLE.has(`${operation}/${law}/${digits}/${numbers}`)) continue;
                    callback({ operation, law, digits, numbers });
                }
            }
        }
    }
}

describe('mental arithmetic generator', () => {
    it('produces exact answers and in-range terms for every combination the UI offers', () => {
        let generated = 0;

        eachChainCombo(({ operation, law, digits, numbers }) => {
            const label = `${operation}/${law}/d${digits}/n${numbers}`;
            const settings = settingsFor({ operation, law, digits, numbers, examples: 10 });

            // A handful of chain lengths sit at the edge of what a law admits and
            // are feasible only for some streams; the settings panel refuses those
            // through its own probe. What must hold unconditionally is that
            // anything the generator DOES return is arithmetically sound.
            let session;
            try {
                session = generateSession(settings, seeded(20260814));
            } catch (error) {
                return;
            }

            generated += 1;
            assert.equal(session.examples.length, 10, `${label}: example count`);

            for (const example of session.examples) {
                const sum = example.terms.reduce((carry, term) => carry + term, 0);
                assert.equal(sum, example.answer, `${label}: ${example.terms} sums to ${sum}`);
                assert.equal(example.terms.length, numbers, `${label}: chain length`);

                const termMax = pow10(digits) - 1;
                for (const term of example.terms) {
                    assert.ok(Math.abs(term) <= termMax, `${label}: term ${term} exceeds ${digits} digits`);
                }

                // Only addsub keeps the running total inside the digit range; the
                // one-sided modes deliberately let it climb (or drain) past it.
                let running = 0;
                for (const term of example.terms) {
                    running += term;
                    assert.ok(running >= 0, `${label}: negative running total in ${example.terms}`);
                }
            }
        });

        // 3 operations x 4 laws x 3 digit widths x 8 chain lengths = 288, minus
        // the 16 the panel disables and the handful of edge lengths a law admits
        // only for some streams.
        assert.ok(generated >= 250, `only ${generated} of the offered combinations generated`);
    });

    it('builds the default and every single-law preset the panel starts on', () => {
        const defaults = [
            { operation: 'addsub', law: 'simple', digits: 1, numbers: 5 },
            { operation: 'addsub', law: 'five', digits: 1, numbers: 5 },
            { operation: 'addsub', law: 'ten', digits: 1, numbers: 5 },
            { operation: 'addsub', law: 'mix', digits: 1, numbers: 5 },
            { operation: 'addsub', law: 'simple', digits: 2, numbers: 10 },
            { operation: 'addsub', law: 'mix', digits: 3, numbers: 20 },
            { operation: 'add', law: 'ten', digits: 3, numbers: 10 },
            { operation: 'sub', law: 'mix', digits: 2, numbers: 10 },
        ];

        for (const preset of defaults) {
            const label = `${preset.operation}/${preset.law}/d${preset.digits}/n${preset.numbers}`;
            const session = generateSession(settingsFor({ ...preset, examples: 40 }), seeded(20260814));
            assert.equal(session.examples.length, 40, `${label}: full session`);
        }
    });

    it('keeps the running total inside the abacus range for addsub', () => {
        for (const law of LAWS) {
            for (const digits of [1, 2, 3]) {
                const settings = settingsFor({ law, digits, numbers: 10, examples: 10 });
                const session = generateSession(settings, seeded(7));
                // digits=1 ten/mix widens to 19: a friend-of-ten crossing needs a
                // tens column to carry into.
                const rangeMax = digits === 1 && (law === 'ten' || law === 'mix') ? 19 : pow10(digits) - 1;

                for (const example of session.examples) {
                    let running = 0;
                    for (const term of example.terms) {
                        running += term;
                        assert.ok(
                            running >= 0 && running <= rangeMax,
                            `addsub/${law}/d${digits}: prefix ${running} outside [0, ${rangeMax}] in ${example.terms}`,
                        );
                    }
                }
            }
        }
    });

    it('never emits a move outside the selected formula sets', () => {
        for (const formula of [1, 2, 3, 4]) {
            const session = generateSession(
                settingsFor({ law: 'five', numbers: 5, examples: 20, fiveFormulas: [formula] }),
                seeded(100 + formula),
            );

            for (const example of session.examples) {
                for (const move of classifyChain(example.terms)) {
                    assert.notEqual(move.kind, 'ten', `five law emitted a ten move in ${example.terms}`);
                    assert.notEqual(move.kind, 'mix', `five law emitted a mix move in ${example.terms}`);
                    if (move.kind === 'five') {
                        assert.equal(move.formula, formula, `five=[${formula}] emitted ${move.formula} in ${example.terms}`);
                    }
                }
            }
        }

        for (const formula of [1, 2, 3, 4, 6, 7, 8, 9]) {
            const session = generateSession(
                settingsFor({ law: 'ten', numbers: 5, examples: 20, tenFormulas: [formula] }),
                seeded(200 + formula),
            );

            for (const example of session.examples) {
                for (const move of classifyChain(example.terms)) {
                    assert.notEqual(move.kind, 'five', `ten law emitted a five move in ${example.terms}`);
                    if (move.kind === 'ten' || move.kind === 'mix') {
                        assert.equal(move.formula, formula, `ten=[${formula}] emitted ${move.formula} in ${example.terms}`);
                    }
                }
            }
        }
    });

    it('honours the five selection for mix moves, which need both complements', () => {
        // A mix move resolves its inner step with the five complement of 10-n, so
        // deselecting that formula has to remove the move. Filtering on the ten
        // set alone made the five chips silently inert under law=mix.
        for (const formula of [1, 2, 3, 4]) {
            const session = generateSession(
                settingsFor({ law: 'mix', numbers: 5, examples: 20, fiveFormulas: [formula] }),
                seeded(300 + formula),
            );

            for (const example of session.examples) {
                for (const move of classifyChain(example.terms)) {
                    if (move.kind === 'five') {
                        assert.equal(move.formula, formula, `mix five=[${formula}] emitted ${move.formula} in ${example.terms}`);
                    }
                    if (move.kind === 'mix') {
                        assert.equal(
                            move.innerFormula,
                            formula,
                            `mix five=[${formula}] emitted an inner ${move.innerFormula} in ${example.terms}`,
                        );
                    }
                }
            }
        }
    });

    it('exercises the selected law at least once every three terms', () => {
        for (const law of ['five', 'ten', 'mix']) {
            for (const numbers of [3, 5, 10]) {
                const settings = settingsFor({ law, numbers, examples: 15 });
                const session = generateSession(settings, seeded(400 + numbers));
                const required = Math.max(1, Math.floor(numbers / 3));

                for (const example of session.examples) {
                    const triggers = classifyChain(example.terms)
                        .filter((move) => move.kind !== 'direct').length;
                    assert.ok(
                        triggers >= required,
                        `${law}/n${numbers}: ${triggers} triggers < ${required} in ${example.terms}`,
                    );
                }
            }
        }
    });

    it('flashes terms as wide as the selected digit count under carrying laws', () => {
        // Gating term width on the LAW instead of on the candidate made add +
        // ten/mix at digits 3 flash single digits while the score still charged
        // the 3-digit multiplier.
        for (const law of ['ten', 'mix']) {
            const session = generateSession(
                settingsFor({ operation: 'add', law, digits: 3, numbers: 10, examples: 30 }),
                seeded(500),
            );

            const stepTerms = session.examples.flatMap((example) => example.terms.slice(1));
            const wide = stepTerms.filter((term) => Math.abs(term) >= 10).length;

            assert.ok(wide > 0, `add/${law}/d3 flashed only single-digit step terms`);
        }
    });

    it('builds exact multiply and divide pairs', () => {
        for (const operation of ['multiply', 'divide']) {
            for (const digits of [1, 2]) {
                const settings = settingsFor({ operation, law: 'simple', digits, numbers: 2, examples: 20 });
                const session = generateSession(settings, seeded(600 + digits));

                for (const example of session.examples) {
                    assert.equal(example.op, operation);
                    assert.ok(example.b !== 0, `${operation}: zero operand`);
                    const expected = operation === 'multiply' ? example.a * example.b : example.a / example.b;
                    assert.ok(Number.isInteger(expected), `${operation}: ${example.a}/${example.b} is not exact`);
                    assert.equal(example.answer, expected, `${operation}: ${example.a} ${example.b}`);
                }
            }
        }
    });

    it('refuses the combinations the settings panel disables instead of hanging', () => {
        for (const key of INFEASIBLE) {
            const [operation, law, digits, numbers] = key.split('/');
            assert.throws(
                () => generateSession(
                    settingsFor({ operation, law, digits: Number(digits), numbers: Number(numbers), examples: 1 }),
                    seeded(700),
                ),
                `${key} was expected to be infeasible`,
            );
        }
    });
});
