import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';

import { DEFAULT_LIMITS, matchStream } from '../../resources/js/speech/matcher.js';

const fixture = JSON.parse(readFileSync(new URL('./fixtures/reading-matcher-python.json', import.meta.url), 'utf8'));

const LIMITS = {
    window: fixture.limits.window,
    span: fixture.limits.span,
    ratio: fixture.limits.ratio,
    stemFloor: fixture.limits.stem_floor,
    stems: fixture.limits.stems,
    reanchorAfter: fixture.limits.reanchor_after,
    anchor: fixture.limits.anchor,
};

const run = (testCase) => matchStream(testCase.words, testCase.heard, LIMITS, { reanchor: testCase.reanchor });

describe('the browser matcher agrees with the module brief section 5 calls normative', () => {
    it('greens the same words on every measured reading, with and without reanchoring', () => {
        const mismatches = fixture.cases
            .map((testCase, index) => ({ index, testCase, got: run(testCase) }))
            .filter(({ testCase, got }) => {
                const greened = [...got.greened].sort((left, right) => left - right);

                return greened.length !== testCase.greened.length
                    || greened.some((value, at) => value !== testCase.greened[at]);
            })
            .map(({ index, testCase, got }) => ({
                index,
                reanchor: testCase.reanchor,
                expected: testCase.greened.length,
                got: got.greened.size ?? [...got.greened].length,
            }));

        // 150 measured FLEURS pairs, each run both ways: the corpus section 3.1's 97.4 %
        // was derived from, not a hand-written analogue of it.
        assert.equal(fixture.cases.length, 300);
        assert.deepEqual(mismatches.slice(0, 5), []);
    });

    it('marks the same words as passed over on every measured reading', () => {
        const mismatches = fixture.cases
            .map((testCase, index) => ({ index, testCase, got: run(testCase) }))
            .filter(({ testCase, got }) => {
                const missed = [...got.missed].sort((left, right) => left - right);

                return missed.length !== testCase.missed.length
                    || missed.some((value, at) => value !== testCase.missed[at]);
            })
            .map(({ index, testCase, got }) => ({
                index,
                reanchor: testCase.reanchor,
                expected: testCase.missed.length,
                got: [...got.missed].length,
            }));

        assert.deepEqual(mismatches.slice(0, 5), []);
    });

    it('never calls one word both read and passed over', () => {
        const overlaps = fixture.cases
            .map((testCase, index) => ({ index, got: run(testCase) }))
            .filter(({ got }) => [...got.missed].some((index) => got.greened.has(index)))
            .map(({ index }) => index);

        assert.deepEqual(overlaps.slice(0, 5), []);
    });

    it('reports the same cursor, matched, dropped and reanchor counts', () => {
        const mismatches = fixture.cases
            .map((testCase, index) => ({ index, testCase, got: run(testCase) }))
            .filter(({ testCase, got }) => got.cursor !== testCase.cursor
                || got.matched !== testCase.matched
                || got.dropped !== testCase.dropped
                || got.reanchors !== testCase.reanchors)
            .map(({ index, testCase, got }) => ({
                index,
                expected: [testCase.cursor, testCase.matched, testCase.dropped, testCase.reanchors],
                got: [got.cursor, got.matched, got.dropped, got.reanchors],
            }));

        assert.deepEqual(mismatches.slice(0, 5), []);
    });

    it('carries the same thresholds as its own defaults, so a drift in either is caught', () => {
        // The cases above pass the fixture's limits explicitly, so without this a changed
        // default would ship green: config/speech.php and this object feed the real board.
        assert.deepEqual(DEFAULT_LIMITS, LIMITS);
    });

    for (const at of [0, 37, 122, 211, 298]) {
        const testCase = fixture.cases[at];

        it(`agrees on case ${at} (${testCase.words.length} words, reanchor ${testCase.reanchor})`, () => {
            const got = run(testCase);

            assert.deepEqual([...got.greened].sort((left, right) => left - right), testCase.greened);
            assert.equal(got.cursor, testCase.cursor);
        });
    }
});
