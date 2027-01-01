import test from 'node:test';
import assert from 'node:assert/strict';
import { GAP, STEPS, add, clear, isUsed, newSheet, redo, rub, settle, smooth, strokeOf, undo } from '../../../resources/js/lessons/ink/strokes.js';

const pen = { kind: 'pen', colour: '#14183A', width: 10 };
const across = (y = 100) => strokeOf(pen, [[0, y], [200, y], [400, y]]);
const gaps = (points) => points.slice(1).map(([x, y], index) => Math.hypot(x - points[index][0], y - points[index][1]));
const sheetOf = (...strokes) => strokes.reduce((sheet, stroke) => {
    add(sheet, stroke);

    return sheet;
}, newSheet());

test('a line keeps its ends and has no gap longer than six units', () => {
    const line = smooth([[0, 0], [300, 0], [310, 200], [600, 210]]);

    assert.deepEqual(line[0], [0, 0]);
    assert.deepEqual(line.at(-1).map(Math.round), [600, 210]);
    assert.ok(Math.max(...gaps(line)) <= GAP + 1e-9);
});

test('a corner is rounded and a straight line stays straight', () => {
    const corner = smooth([[0, 0], [100, 0], [100, 100]]);

    assert.ok(corner.every(([x, y]) => Math.hypot(x - 100, y) > 10));
    assert.ok(smooth([[0, 50], [100, 50], [200, 50], [300, 50]]).every(([, y]) => Math.abs(y - 50) < 1e-9));
});

test('a short press is a dot', () => {
    assert.deepEqual(strokeOf(pen, [[40, 50]]).points, [[40, 50]]);
    assert.deepEqual(smooth([[1, 2]]), [[1, 2]]);
});

test('the eraser cuts a line in two and leaves the rest where it was', () => {
    const sheet = sheetOf(across());

    assert.equal(rub(sheet, [200, 60], [200, 140], 22), true);
    settle(sheet);
    assert.equal(sheet.strokes.length, 2);
    const [left, right] = sheet.strokes;
    assert.ok(left.points.at(-1)[0] < 200 - 22 && left.points.at(-1)[0] > 200 - 22 - 5 - GAP - 1);
    assert.ok(right.points[0][0] > 200 + 22 && right.points[0][0] < 200 + 22 + 5 + GAP + 1);
    assert.equal(left.line, right.line);
    assert.equal(left.colour, pen.colour);
});

test('a quick move of the eraser cuts what lies between its two points', () => {
    const sheet = sheetOf(across(100), across(300));

    rub(sheet, [200, 0], [200, 600], 22);
    assert.equal(sheet.strokes.length, 4);
});

test('the eraser takes a dot away and leaves the far one', () => {
    const sheet = sheetOf(strokeOf(pen, [[50, 50]]), strokeOf(pen, [[500, 50]]));

    assert.equal(rub(sheet, [60, 60], [60, 60], 22), true);
    assert.deepEqual(sheet.strokes.map(({ points }) => points[0]), [[500, 50]]);
});

test('an eraser that touches nothing is not a step', () => {
    const sheet = sheetOf(across());

    assert.equal(rub(sheet, [200, 400], [300, 400], 22), false);
    settle(sheet);
    assert.equal(sheet.past.length, 1);
});

test('every action is undone and done again in its order', () => {
    const sheet = sheetOf(across());
    const drawn = sheet.strokes;
    rub(sheet, [100, 100], [100, 100], 22);
    rub(sheet, [300, 100], [300, 100], 22);
    settle(sheet);
    const cut = sheet.strokes;
    assert.equal(cut.length, 3);
    assert.equal(clear(sheet), true);
    assert.deepEqual(sheet.strokes, []);

    assert.equal(undo(sheet), true);
    assert.equal(sheet.strokes, cut);
    undo(sheet);
    assert.equal(sheet.strokes, drawn);
    undo(sheet);
    assert.deepEqual(sheet.strokes, []);
    assert.equal(undo(sheet), false);

    redo(sheet);
    assert.equal(sheet.strokes, drawn);
    redo(sheet);
    assert.equal(sheet.strokes, cut);
    redo(sheet);
    assert.deepEqual(sheet.strokes, []);
    assert.equal(redo(sheet), false);
});

test('on a card that is scrolled the eraser follows the ink of the card and not of the bar', () => {
    const own = { ...across(500), held: true };
    const sheet = sheetOf(own, across(100));

    assert.equal(rub(sheet, [200, 300], [200, 300], 22, 200), true);
    settle(sheet);
    assert.deepEqual(sheet.strokes.map(({ points }) => points[0][1]), [500, 500, 100]);
    assert.equal(rub(sheet, [100, 500], [100, 500], 22, 200), false);
});

test('a new line after an undo forgets what was undone', () => {
    const sheet = sheetOf(across(100), across(200));
    undo(sheet);
    add(sheet, across(300));

    assert.equal(redo(sheet), false);
    assert.deepEqual(sheet.strokes.map(({ points }) => Math.round(points[0][1])), [100, 300]);
});

test('a line drawn while another hand rubs out is not lost by an undo', () => {
    const sheet = sheetOf(across(100));
    rub(sheet, [200, 100], [200, 100], 22);
    add(sheet, across(500));
    settle(sheet);

    undo(sheet);
    assert.equal(sheet.strokes.length, 2);
    undo(sheet);
    assert.equal(sheet.strokes.length, 1);
});

test('clearing an empty sheet is not a step', () => {
    const sheet = newSheet();

    assert.equal(clear(sheet), false);
    assert.equal(isUsed(sheet), false);
});

test('sixty steps are kept and the older ones are forgotten', () => {
    const sheet = sheetOf(...Array.from({ length: STEPS + 5 }, (_, index) => across(index * 10)));
    let steps = 0;

    while (undo(sheet)) {
        steps += 1;
    }

    assert.equal(steps, 60);
    assert.equal(sheet.strokes.length, 5);
});
