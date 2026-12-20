import {test} from 'node:test';
import assert from 'node:assert/strict';
import {Chess} from 'chess.js';
import {reviewGame} from '../../../resources/chess/review.js';

const MOVES = ['e2e4', 'e7e5', 'g1f3', 'b8c6', 'f1c4', 'g8f6', 'f3g5', 'd7d5', 'e4d5', 'f6d5'];

function engineStub(counter) {
    return {
        analyse({fen}) {
            counter.calls += 1;
            counter.fens.push(fen);
            const chess = new Chess(fen);
            const legal = chess.moves({verbose: true});
            const lines = legal.slice(0, 3).map((move, index) => ({
                depth: 12,
                multipv: index + 1,
                cp: index === 0 ? 40 : -260,
                mate: null,
                pv: [move.lan],
            }));
            return Promise.resolve({lines, best: lines[0].pv[0]});
        },
    };
}

test('a second pass over the same game asks the engine nothing', async () => {
    const counter = {calls: 0, fens: []};
    const engine = engineStub(counter);
    const first = await reviewGame({engine, moves: MOVES, color: 'white'});
    const afterFirst = counter.calls;
    assert.ok(afterFirst > 0);
    const second = await reviewGame({engine, moves: MOVES, color: 'white'});
    assert.equal(counter.calls, afterFirst);
    assert.deepEqual(second, first);
});

test('a run cancelled halfway keeps what it measured for the next one', async () => {
    const moves = ['d2d4', 'd7d5', 'c2c4', 'c7c6', 'g1f3', 'g8f6', 'b1c3', 'e7e6'];
    const counter = {calls: 0, fens: []};
    const engine = engineStub(counter);
    let seen = 0;
    const cancelled = await reviewGame({
        engine,
        moves,
        color: 'white',
        onProgress: () => {
            seen += 1;
        },
        isCancelled: () => seen >= 2,
    });
    assert.equal(cancelled, null);
    assert.ok(counter.calls > 0);
    await reviewGame({engine, moves, color: 'white'});
    assert.equal(new Set(counter.fens).size, counter.fens.length);
});
