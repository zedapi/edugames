import {test} from 'node:test';
import assert from 'node:assert/strict';
import {evalShare, formatEval, leadOf, materialBalance, whiteScore} from '../../../resources/chess/evalbar.js';

const START = 'rnbqkbnr/pppppppp/8/8/8/8/PPPPPPPP/RNBQKBNR w KQkq - 0 1';

test('an even position fills half the bar and a mate fills it whole', () => {
    assert.equal(evalShare({cp: 0}), 0.5);
    assert.equal(evalShare({cp: null, mate: null}), 0.5);
    assert.equal(evalShare({mate: 3}), 1);
    assert.equal(evalShare({mate: -1}), 0);
});

test('the share follows the score and never hides the losing side', () => {
    assert.ok(evalShare({cp: 150}) > evalShare({cp: 50}));
    assert.ok(evalShare({cp: -150}) < evalShare({cp: -50}));
    assert.ok(evalShare({cp: 9000}) <= 0.97);
    assert.ok(evalShare({cp: -9000}) >= 0.03);
});

test('the printed value stays inside the track and carries the mate distance', () => {
    assert.equal(formatEval({cp: 34}), '0.3');
    assert.equal(formatEval({cp: -160}), '1.6');
    assert.equal(formatEval({cp: 0}), '0.0');
    assert.equal(formatEval({cp: 300}, 0), '3');
    assert.equal(formatEval({cp: -1240}), '12');
    assert.equal(formatEval({cp: 996}), '10');
    assert.equal(formatEval({mate: -2}), 'M2');
    assert.equal(formatEval({cp: null, mate: null}), '');
});

test('the side ahead is read from the rounded value, so a hair is level', () => {
    assert.equal(leadOf({cp: 4}), 'even');
    assert.equal(leadOf({cp: -4}), 'even');
    assert.equal(leadOf({cp: 34}), 'white');
    assert.equal(leadOf({cp: -160}), 'black');
    assert.equal(leadOf({cp: 40}, 0), 'even');
    assert.equal(leadOf({mate: -3}), 'black');
    assert.equal(leadOf({cp: null, mate: null}), 'even');
});

test('material counts both sides and ignores the kings', () => {
    assert.equal(materialBalance(START), 0);
    assert.equal(materialBalance('rnbqkbnr/pppppppp/8/8/8/8/PPPPPPPP/RNBQKB1R w KQkq - 0 1'), -3);
    assert.equal(materialBalance('4k3/8/8/8/8/8/8/3QK3 w - - 0 1'), 9);
    assert.equal(materialBalance('rnbqkbnr/pppppppp/8/8/8/8/PPPPPPP1/RNBQKBNR w KQkq - 0 1'), -1);
});

test('a score read from the side to move is turned into white’s score', () => {
    assert.deepEqual(whiteScore({cp: 120, mate: null}, 'w'), {cp: 120, mate: null});
    assert.deepEqual(whiteScore({cp: 120, mate: null}, 'b'), {cp: -120, mate: null});
    assert.deepEqual(whiteScore({cp: null, mate: 2}, 'b'), {cp: null, mate: -2});
});
