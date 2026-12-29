import test from 'node:test';
import assert from 'node:assert/strict';
import { createPace } from '../../resources/js/game-background/pace.js';

const player = () => {
    const pace = createPace();
    let now = 0;
    pace.reset(now);
    const run = (ms, gap, draw) => {
        let stopped = false;
        for (let spent = 0; spent < ms; spent += gap) {
            now += gap;
            stopped = pace.frame(now, gap, draw) || stopped;
        }
        return stopped;
    };
    const sleep = (gap) => {
        now += gap;
        return pace.frame(now, gap, null);
    };
    return { run, sleep };
};

test('the warm-up is ignored', () => {
    const { run } = player();
    assert.equal(run(1490, 100, 40), false);
    assert.equal(run(2000, 20, 3), false);
    assert.equal(run(2100, 20, 40), false);
});

test('one bad window is not enough', () => {
    const { run } = player();
    run(1500, 20, 3);
    assert.equal(run(2000, 20, 20), false);
});

test('two bad windows in a row stop the scene', () => {
    const { run } = player();
    run(1500, 20, 3);
    assert.equal(run(4100, 20, 20), true);
});

test('a good window between two bad ones does not stop the scene', () => {
    const { run } = player();
    run(1480, 20, 3);
    assert.equal(run(2000, 20, 20), false);
    assert.equal(run(2000, 20, 3), false);
    assert.equal(run(2000, 20, 20), false);
    assert.equal(run(2000, 20, 3), false);
});

test('a slow frame rate alone stops the scene', () => {
    const { run } = player();
    assert.equal(run(6000, 50, 2), true);
});

test('skipped frames do not count as drawing time', () => {
    const { run } = player();
    assert.equal(run(8000, 20, null), false);
});

test('a 30-per-second device never stops', () => {
    const { run } = player();
    assert.equal(run(60000, 33, 3), false);
});

test('a gap of five seconds starts the warm-up again', () => {
    const { run, sleep } = player();
    run(1500, 20, 3);
    run(2000, 20, 20);
    assert.equal(sleep(5000), false);
    assert.equal(run(1480, 20, 40), false);
    assert.equal(run(2020, 20, 20), false);
    assert.equal(run(2100, 20, 20), true);
});

test('a device that draws less than once a second stops the scene', () => {
    const { run } = player();
    assert.equal(run(2300, 1150, 900), false);
    assert.equal(run(1150, 1150, 900), true);
});

test('two sleeps with play between them do not stop the scene', () => {
    const { run, sleep } = player();
    run(3000, 20, 3);
    assert.equal(sleep(5000), false);
    assert.equal(sleep(5000), false);
    run(3000, 20, 3);
    assert.equal(sleep(5000), false);
});
