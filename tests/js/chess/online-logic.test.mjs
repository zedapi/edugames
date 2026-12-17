import {test} from 'node:test';
import assert from 'node:assert/strict';
import {
    classifyPacket, cleanCode, createClockModel, formatClock, leagueFor, leagueProgress, nextLeague, outcomeFor, parseFen,
    pinnedRow, ratingClassOf, ratingExpected, ratingSummary, ratingText, readRating, reasonKey, resultBadge, squareCoords, validCode,
} from '../../../resources/chess/online-logic.js';

const LEAGUES = [{key: 'pawn', min: null}, {key: 'knight', min: 800}, {key: 'bishop', min: 1000}, {key: 'rook', min: 1200}, {key: 'queen', min: 1400}, {key: 'king', min: 1600}];

test('clock text rounds up and never goes negative', () => {
    assert.equal(formatClock(300000), '5:00');
    assert.equal(formatClock(59001), '1:00');
    assert.equal(formatClock(1), '0:01');
    assert.equal(formatClock(-50), '0:00');
    assert.equal(formatClock(3725000), '1:02:05');
});

test('leagues follow the borders and the distance to the next one', () => {
    assert.equal(leagueFor(799, LEAGUES), 'pawn');
    assert.equal(leagueFor(800, LEAGUES), 'knight');
    assert.equal(leagueFor(1084, LEAGUES), 'bishop');
    assert.equal(leagueFor(2100, LEAGUES), 'king');
    assert.deepEqual(nextLeague(1084, LEAGUES), {key: 'rook', from: 1000, to: 1200, remaining: 116});
    assert.equal(nextLeague(1700, LEAGUES), null);
    assert.equal(leagueProgress(1100, LEAGUES), 0.5);
    assert.equal(leagueProgress(1700, LEAGUES), 1);
});

test('a rating is provisional below ten games and shows a question mark', () => {
    const ratings = {blitz: [1000, 3], rapid: [1121, 14]};
    assert.equal(ratingText(readRating(ratings, 'blitz')), '1000?');
    assert.equal(ratingText(readRating(ratings, 'rapid')), '1121');
    assert.equal(readRating(ratings, null).rating, null);
    assert.equal(ratingClassOf('5+3', {'5+3': {class: 'blitz'}}), 'blitz');
    assert.equal(ratingClassOf('none', {'5+3': {class: 'blitz'}}), null);
});

test('outcome and reason keys cover every reason and fall back safely', () => {
    assert.equal(outcomeFor('white', 'white'), 'win');
    assert.equal(outcomeFor('white', 'black'), 'loss');
    assert.equal(outcomeFor('draw', 'black'), 'draw');
    assert.equal(outcomeFor('aborted', 'black'), 'aborted');
    assert.equal(reasonKey('win', 'timeout'), 'reasons.win.timeout');
    assert.equal(reasonKey('draw', 'nonsense'), 'reasons.draw.aborted');
    assert.equal(ratingExpected({rated: true, result: 'aborted'}), false);
    assert.equal(ratingExpected({rated: true, result: 'white'}), true);
    assert.equal(ratingExpected({rated: false, result: 'white'}), false);
});

test('rating summary prefers a note over numbers and computes the delta', () => {
    assert.deepEqual(ratingSummary('too_short', {before: 1000, after: 1010}), {kind: 'note', note: 'too_short'});
    assert.deepEqual(ratingSummary(null, {before: 1000, after: 962, games: 3}), {kind: 'moved', before: 1000, after: 962, delta: -38, games: 3});
    assert.deepEqual(ratingSummary(null, null), {kind: 'none'});
});

test('the clock model counts down only the side to move while running', () => {
    const clock = createClockModel();
    clock.set({white: 300000, black: 290000, running: true}, 'white', 1000);
    assert.equal(clock.read('white', 4000), 297000);
    assert.equal(clock.read('black', 4000), 290000);
    clock.set({white: 100, black: 290000, running: true}, 'white', 0);
    assert.equal(clock.read('white', 5000), 0);
    clock.set({white: 5000, black: 5000, running: false}, 'white', 0);
    assert.equal(clock.read('white', 9000), 5000);
    clock.set(null, 'white', 0);
    assert.equal(clock.read('white', 0), null);
});

test('move packets are applied, ignored or trigger a resync by ply', () => {
    assert.equal(classifyPacket(4, 5), 'apply');
    assert.equal(classifyPacket(4, 4), 'ignore');
    assert.equal(classifyPacket(4, 2), 'ignore');
    assert.equal(classifyPacket(4, 7), 'resync');
});

test('friend codes are six digits and input is cleaned', () => {
    assert.equal(validCode('012345'), true);
    assert.equal(validCode('12345'), false);
    assert.equal(validCode('12345a'), false);
    assert.equal(cleanCode(' 12-34 56 789'), '123456');
});

test('standings pin the viewer only when outside the visible part', () => {
    const rows = Array.from({length: 25}, (_, index) => ({pid: `p${index}`, rank: index + 1}));
    assert.equal(pinnedRow(rows, 'p3', 20), null);
    assert.equal(pinnedRow(rows, 'p22', 20).rank, 23);
    assert.equal(pinnedRow(rows, 'none', 20), null);
    assert.deepEqual(resultBadge(0.5), {text: '=', kind: 'draw'});
    assert.equal(resultBadge(1).kind, 'win');
    assert.equal(resultBadge(0).kind, 'loss');
});

test('fen and square helpers place pieces in board coordinates', () => {
    const squares = parseFen('8/8/8/8/8/8/8/1N6 w - - 0 1');
    assert.deepEqual(squares, [{file: 1, rank: 0, piece: 'wn'}]);
    assert.deepEqual(squareCoords('h8'), {file: 7, rank: 7});
    assert.equal(parseFen('rnbqkbnr/pppppppp/8/8/8/8/PPPPPPPP/RNBQKBNR w KQkq - 0 1').length, 32);
});
