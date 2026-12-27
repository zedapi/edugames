import assert from 'node:assert/strict';
import test from 'node:test';
import { pieceAt, startSeasonPlay } from '../../resources/js/lib/season-play.js';

const box = (left, top, width, height) => ({ left, top, width, height });

function element(rect, children = []) {
    const classes = new Set();
    const heard = {};

    return {
        children,
        reads: 0,
        heard,
        classList: {
            add: (name) => classes.add(name),
            remove: (...names) => names.forEach((name) => classes.delete(name)),
            toggle: (name, isOn) => classes[isOn ? 'add' : 'delete'](name),
            contains: (name) => classes.has(name),
        },
        style: { setProperty() {} },
        append() {},
        lamps: { animationName: 'home-hero-glow', playbackRate: 1 },
        getAnimations({ subtree } = {}) {
            return subtree ? [this.lamps] : [];
        },
        getBoundingClientRect() {
            this.reads += 1;

            return rect;
        },
        closest: () => null,
        addEventListener: (name, listener) => {
            heard[name] = listener;
        },
    };
}

function mount(t) {
    t.mock.timers.enable({ apis: ['setTimeout'] });

    const swags = [element(box(0, 0, 100, 50)), element(box(100, 0, 100, 50))];
    const garland = element(null, swags);
    const tree = element(box(300, 0, 100, 200));
    const hero = element();
    const win = element();
    const doc = { ...element(), hidden: false, createElement: () => element(null, [element(), element()]) };
    const frames = [];
    const parts = { '.home-hero__garland': garland, '.home-hero__tree': tree };

    hero.querySelector = (selector) => parts[selector] ?? null;
    Object.assign(globalThis, {
        window: win,
        document: doc,
        requestAnimationFrame: (run) => frames.push(run),
    });
    startSeasonPlay(hero);

    return {
        swags,
        tree,
        frames,
        win,
        move: (x, y, more = {}) => hero.heard.pointermove({ pointerType: 'mouse', clientX: x, clientY: y, target: hero, ...more }),
        press: (x, y, timeStamp, target = hero) => hero.heard.click({ clientX: x, clientY: y, target, timeStamp }),
        draw: () => frames.splice(0).forEach((run) => run()),
        tick: (time) => t.mock.timers.tick(time),
    };
}

const isAwake = (piece) => piece.classList.contains('is-awake');

test('finds the piece under the hand by its shape', () => {
    const boxes = [
        { piece: 'tree', isTree: true, box: box(300, 0, 100, 200) },
        { piece: 'hidden', box: box(0, 0, 0, 0) },
        { piece: 'swag', box: box(250, 0, 100, 50) },
    ];

    assert.equal(pieceAt(boxes, 350, 10), 'tree');
    assert.equal(pieceAt(boxes, 310, 10), 'swag');
    assert.equal(pieceAt(boxes, 310, 190), 'tree');
    assert.equal(pieceAt(boxes, 395, 40), null);
    assert.equal(pieceAt(boxes, 0, 0), null);
});

test('reads the boxes once for many moves and again after a scroll', (t) => {
    const play = mount(t);

    play.move(10, 10);
    play.move(20, 10);
    play.move(30, 10);
    assert.equal(play.frames.length, 1);
    assert.equal(play.tree.reads, 0);
    play.draw();
    play.move(40, 10);
    play.draw();
    assert.equal(play.tree.reads, 1);

    play.win.heard.scroll();
    assert.equal(play.tree.reads, 1);
    play.move(40, 10);
    play.draw();
    assert.equal(play.tree.reads, 2);
});

test('hands the light from swag to swag and lets the last one rest within a second', (t) => {
    const play = mount(t);
    const [first, second] = play.swags;

    play.move(50, 10);
    play.draw();
    assert.deepEqual([first, second, play.tree].map(isAwake), [true, false, false]);

    play.move(150, 10);
    play.draw();
    assert.equal(isAwake(second), true);
    assert.deepEqual([first.lamps.playbackRate, second.lamps.playbackRate], [2.8, 2.8]);
    play.tick(1000);
    assert.deepEqual([first, second].map(isAwake), [false, true]);
    assert.deepEqual([first.lamps.playbackRate, second.lamps.playbackRate], [1, 2.8]);
});

test('answers a tap for a moment, and neither a touch that moves nor a press on a link', (t) => {
    const play = mount(t);

    play.move(350, 100, { pointerType: 'touch' });
    assert.equal(play.frames.length, 0);

    play.press(350, 100, 1000, { closest: () => ({}) });
    assert.equal(isAwake(play.tree), false);

    play.press(350, 100, 2000);
    assert.equal(isAwake(play.tree), true);
    play.tick(600);
    play.tick(1000);
    assert.equal(isAwake(play.tree), false);
});
