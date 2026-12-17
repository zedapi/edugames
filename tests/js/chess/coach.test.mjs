import {test} from 'node:test';
import assert from 'node:assert/strict';
import {CODES, REFUSALS, explainMove, explainRefusal} from '../../../resources/chess/coach.js';

const START = 'rnbqkbnr/pppppppp/8/8/8/8/PPPPPPPP/RNBQKBNR w KQkq - 0 1';

const cases = {
    mate: {
        yes: ['6k1/5ppp/8/8/8/8/5PPP/3R2K1 w - - 0 1', 'd1d8'],
        no: ['6k1/5ppp/8/8/8/8/5PPP/3R2K1 w - - 0 1', 'g1f1'],
    },
    promote: {
        yes: ['7k/4P3/8/8/8/8/8/4K3 w - - 0 1', 'e7e8q'],
        no: ['7k/4P3/8/8/8/8/8/4K3 w - - 0 1', 'e1d1'],
    },
    wins_piece: {
        yes: ['4k3/8/8/3n4/8/8/3R4/4K3 w - - 0 1', 'd2d5'],
        no: ['4k3/8/8/8/8/8/3R4/4K3 w - - 0 1', 'd2d5'],
    },
    saves_piece: {
        yes: ['4k3/8/8/8/3p4/4N3/8/4K3 w - - 0 1', 'e3g4'],
        no: ['4k3/8/8/8/8/4N3/8/4K3 w - - 0 1', 'e3g4'],
    },
    check: {
        yes: ['4k3/8/8/8/8/8/8/R3K3 w - - 0 1', 'a1a8'],
        no: ['4k3/8/8/8/8/8/8/R3K3 w - - 0 1', 'a1a2'],
    },
    castle: {
        yes: ['4k3/8/8/8/8/8/8/4K2R w K - 0 1', 'e1g1'],
        no: ['4k3/8/8/8/8/8/8/4K2R w K - 0 1', 'e1f1'],
    },
    develop: {
        yes: [START, 'g1f3'],
        no: ['rnbqkbnr/pppppppp/8/8/8/5N2/PPPPPPPP/RNBQKB1R w KQkq - 0 12', 'f3g5'],
    },
    centre: {
        yes: [START, 'e2e4'],
        no: [START, 'a2a3'],
    },
};

Object.entries(cases).forEach(([code, sample]) => {
    test(`${code} is returned when its condition is true`, () => {
        assert.equal(explainMove(...sample.yes), code);
    });
    test(`${code} is not returned when its condition is false`, () => {
        assert.notEqual(explainMove(...sample.no), code);
    });
});

test('best is returned only for the engine move and only when nothing else matches', () => {
    assert.equal(explainMove(START, 'a2a3', {engineBest: true}), 'best');
    assert.equal(explainMove(START, 'a2a3', {engineBest: false}), null);
    assert.equal(explainMove(START, 'e2e4', {engineBest: true}), 'centre');
});

test('every code of the contract is covered', () => {
    assert.deepEqual(CODES, ['mate', 'promote', 'wins_piece', 'saves_piece', 'check', 'castle', 'develop', 'centre', 'best']);
    CODES.filter((code) => code !== 'best').forEach((code) => assert.ok(cases[code], code));
});

test('first match wins: a mating promotion is mate', () => {
    assert.equal(explainMove('7k/4P1pp/6p1/8/8/8/8/4K3 w - - 0 1', 'e7e8q'), 'mate');
});

const refusals = {
    not_turn: {yes: [START, 'e7', 'e5'], no: [START, 'e2', 'e5']},
    in_check: {yes: ['4k3/8/8/8/8/8/4r3/R3K3 w - - 0 1', 'a1', 'a8'], no: ['4k3/8/8/8/8/8/8/R3K3 w - - 0 1', 'a1', 'b2']},
    pinned: {yes: ['4k3/4r3/8/8/8/8/4R3/4K3 w - - 0 1', 'e2', 'd2'], no: ['4k3/8/8/8/8/8/4R3/4K3 w - - 0 1', 'e2', 'd3']},
    king_unsafe: {yes: ['4k3/8/8/8/8/8/3r4/4K3 w - - 0 1', 'e1', 'd1'], no: ['4k3/8/8/8/8/8/8/4K3 w - - 0 1', 'e1', 'e3']},
    not_move: {yes: [START, 'e2', 'e5'], no: [START, 'e7', 'e5']},
};

Object.entries(refusals).forEach(([code, sample]) => {
    test(`refusal ${code} is returned when its condition is true`, () => {
        assert.equal(explainRefusal(...sample.yes), code);
    });
    test(`refusal ${code} is not returned when its condition is false`, () => {
        assert.notEqual(explainRefusal(...sample.no), code);
    });
});

test('every refusal code is covered', () => {
    REFUSALS.forEach((code) => assert.ok(refusals[code], code));
});
