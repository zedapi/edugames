import assert from 'node:assert/strict';
import { afterEach, describe, it } from 'node:test';

import { buildColors, contrastRatio, getGridSize, relativeLuminance, srgbToLinear } from '../../resources/free-games/colors/core.js';
import { GAME_TIME_SECONDS, PREP_TIME_SECONDS, buildSequence, sequenceLength } from '../../resources/free-games/memory/core.js';

const originalRandom = Math.random;

afterEach(() => {
    Math.random = originalRandom;
});

function stubRandom(seed) {
    let state = seed;
    Math.random = () => {
        state = (state * 1664525 + 1013904223) % 4294967296;
        return state / 4294967296;
    };
}

function parseRgb(css) {
    const [r, g, b] = css.match(/\d+/g).map(Number);
    return { r, g, b };
}

describe('colors core deterministic rules', () => {
    it('sizes the grid per level and caps it at 9', () => {
        const expected = { 1: 2, 2: 3, 3: 3, 13: 8, 14: 9, 30: 9 };

        for (const [level, size] of Object.entries(expected)) {
            assert.equal(getGridSize(Number(level)), size, `level ${level}`);
        }
    });

    it('converts sRGB channels to linear light', () => {
        assert.equal(srgbToLinear(0), 0);
        assert.equal(srgbToLinear(255), 1);
        assert.ok(Math.abs(srgbToLinear(10) - 0.0030353) < 1e-6);
        assert.ok(Math.abs(srgbToLinear(128) - 0.2158605) < 1e-6);
    });

    it('computes relative luminance', () => {
        assert.equal(relativeLuminance({ r: 0, g: 0, b: 0 }), 0);
        assert.ok(Math.abs(relativeLuminance({ r: 255, g: 255, b: 255 }) - 1) < 1e-12);
        assert.ok(Math.abs(relativeLuminance({ r: 255, g: 0, b: 0 }) - 0.2126) < 1e-12);
        assert.ok(Math.abs(relativeLuminance({ r: 0, g: 255, b: 0 }) - 0.7152) < 1e-12);
        assert.ok(Math.abs(relativeLuminance({ r: 0, g: 0, b: 255 }) - 0.0722) < 1e-12);
    });

    it('computes a symmetric contrast ratio', () => {
        const black = { r: 0, g: 0, b: 0 };
        const white = { r: 255, g: 255, b: 255 };

        assert.ok(Math.abs(contrastRatio(black, white) - 21) < 1e-9);
        assert.ok(Math.abs(contrastRatio(white, black) - 21) < 1e-9);
        assert.equal(contrastRatio(white, white), 1);
    });
});

describe('colors core buildColors', () => {
    // band 1.12..1.94: measured by running the inline buildColors at e107496, 800 draws, LCG seed 12345, observed 1.1201..1.9342
    it('keeps every pair inside the contrast band the inline version produced', () => {
        stubRandom(12345);
        let drawn = 0;

        for (const level of [1, 3, 5, 8, 10, 15, 20, 30]) {
            for (let i = 0; i < 100; i += 1) {
                const colors = buildColors(level);
                const ratio = contrastRatio(parseRgb(colors.base), parseRgb(colors.odd));
                drawn += 1;

                assert.match(colors.base, /^rgb\(\d+, \d+, \d+\)$/);
                assert.match(colors.odd, /^rgb\(\d+, \d+, \d+\)$/);
                assert.ok(ratio >= 1.12 && ratio <= 1.94, `level ${level} ratio ${ratio}`);
            }
        }

        assert.equal(drawn, 800);
    });
});

describe('memory core rules', () => {
    it('fixes the two phase durations', () => {
        assert.equal(GAME_TIME_SECONDS, 30);
        assert.equal(PREP_TIME_SECONDS, 10);
    });

    it('sizes the sequence from the level', () => {
        assert.equal(sequenceLength(1), 4);
        assert.equal(sequenceLength(10), 13);
    });

    it('builds a sequence of distinct tile indexes for every level', () => {
        stubRandom(777);

        for (let level = 1; level <= 10; level += 1) {
            for (let i = 0; i < 20; i += 1) {
                const sequence = buildSequence(level);

                assert.equal(sequence.length, level + 3);
                assert.equal(new Set(sequence).size, sequence.length);
                assert.ok(sequence.every((index) => Number.isInteger(index) && index >= 0 && index <= 15));
            }
        }
    });
});
