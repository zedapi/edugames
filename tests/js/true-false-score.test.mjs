import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { roundPoints } from '../../resources/true-false/score.js';

describe('roundPoints', () => {
    it('is the share of right answers out of a hundred', () => {
        assert.deepEqual([0, 1, 2, 3].map((correct) => roundPoints(correct, 3)), [0, 33, 67, 100]);
        assert.equal(roundPoints(1, 2), 50);
    });

    it('multiplies before it divides', () => {
        assert.equal(roundPoints(23, 40), 58);
    });

    it('is nothing for a round without statements', () => {
        assert.equal(roundPoints(0, 0), 0);
    });
});
