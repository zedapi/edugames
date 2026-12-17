import {test} from 'node:test';
import assert from 'node:assert/strict';
import {LEVELS, chooseMove, lastCompletedLines, levelConfig, lineScore, mulberry32} from '../../../resources/chess/bot-policy.js';
import {parseBestMove, parseInfo, positionCommand} from '../../../resources/chess/engine.js';

const lines = [
    {depth: 3, multipv: 1, cp: 100, mate: null, pv: ['e2e4']},
    {depth: 3, multipv: 2, cp: 90, mate: null, pv: ['d2d4']},
    {depth: 3, multipv: 3, cp: -500, mate: null, pv: ['a2a3']},
];

test('six levels in order', () => {
    assert.deepEqual(LEVELS.map((entry) => entry.level), [1, 2, 3, 4, 5, 6]);
});

test('mate scores outrank any centipawn score and shorter mates outrank longer ones', () => {
    assert.equal(lineScore({cp: null, mate: 3}), 9997);
    assert.equal(lineScore({cp: null, mate: -2}), -9998);
    assert.ok(lineScore({cp: null, mate: 1}) > lineScore({cp: null, mate: 4}));
    assert.ok(lineScore({cp: null, mate: 9}) > lineScore({cp: 3000, mate: null}));
});

test('level 6 always plays the first line', () => {
    const random = mulberry32(7);
    for (let index = 0; index < 20; index += 1) {
        assert.equal(chooseMove({level: 6, lines, legalMoves: ['e2e4', 'd2d4', 'a2a3'], random}), 'e2e4');
    }
});

test('a lower level sometimes picks the second line but never the hopeless third', () => {
    const random = mulberry32(11);
    const picks = new Set();
    const config = levelConfig(4);
    const saved = {...config};
    Object.assign(config, {randomMove: 0, scale: 90});
    for (let index = 0; index < 400; index += 1) {
        picks.add(chooseMove({level: 4, lines, legalMoves: ['e2e4', 'd2d4', 'a2a3'], random}));
    }
    Object.assign(config, saved);
    assert.ok(picks.has('e2e4') && picks.has('d2d4'));
    assert.ok(!picks.has('a2a3'));
});

test('a random legal move is chosen when the random draw is under the level share', () => {
    const draws = [0.001, 0.5];
    const random = () => draws.shift() ?? 0.5;
    const picked = chooseMove({level: 1, lines, legalMoves: ['h2h3', 'g2g3'], random});
    assert.equal(picked, 'g2g3');
});

test('with no usable line a legal move is returned and with no legal move null', () => {
    assert.ok(['h2h3'].includes(chooseMove({level: 2, lines: [], legalMoves: ['h2h3'], random: () => 0.9})));
    assert.equal(chooseMove({level: 2, lines, legalMoves: [], random: () => 0.9}), null);
});

test('only lines of the last completed depth are used', () => {
    const mixed = [
        {depth: 4, multipv: 1, cp: 10, pv: ['a']},
        {depth: 4, multipv: 2, cp: 5, pv: ['b']},
        {depth: 5, multipv: 1, cp: 30, pv: ['c']},
    ];
    const picked = lastCompletedLines(mixed, 2);
    assert.deepEqual(picked.map((line) => line.pv[0]), ['a', 'b']);
});

test('the same seed gives the same choices', () => {
    const first = mulberry32(5);
    const second = mulberry32(5);
    assert.deepEqual([first(), first(), first()], [second(), second(), second()]);
});

test('uci output is parsed', () => {
    const info = parseInfo('info depth 12 seldepth 15 multipv 2 score cp -34 nodes 1000 nps 10 time 5 pv e2e4 e7e5 g1f3');
    assert.deepEqual(info, {depth: 12, multipv: 2, cp: -34, mate: null, pv: ['e2e4', 'e7e5', 'g1f3']});
    assert.equal(parseInfo('info depth 3 score mate -2 pv a1a2').mate, -2);
    assert.equal(parseInfo('info string NNUE evaluation'), null);
    assert.equal(parseBestMove('bestmove e2e4 ponder e7e5'), 'e2e4');
    assert.equal(parseBestMove('bestmove (none)'), null);
    assert.equal(positionCommand(null, ['e2e4']), 'position startpos moves e2e4');
    assert.equal(positionCommand('8/8/8/8/8/8/8/K6k w - - 0 1', []), 'position fen 8/8/8/8/8/8/8/K6k w - - 0 1');
});
