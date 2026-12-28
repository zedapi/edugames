import assert from 'node:assert/strict';
import { beforeEach, mock, test } from 'node:test';
import { createArena } from '../../../resources/game-online/arena/arena.js';

const NAMES = ['scene', 'blue-pull', 'red-pull', 'blue-win', 'red-win'];
const run = (ms) => {
    for (let left = ms; left > 0; left -= 1) {
        mock.timers.tick(1);
    }
};
const settle = () => new Promise((resolve) => setImmediate(resolve));

function emitter() {
    const listeners = new Set();

    return {
        listeners,
        addEventListener: (type, listener) => listeners.add(listener),
        removeEventListener: (type, listener) => listeners.delete(listener),
        emit: () => [...listeners].forEach((listener) => listener()),
    };
}

function element(attributes, log) {
    const values = new Map(Object.entries(attributes));

    return {
        getAttribute: (name) => values.get(name) ?? null,
        hasAttribute: (name) => values.has(name),
        setAttribute(name, value) {
            if (name === 'data-moment' && values.get(name) !== value) {
                log.push(`moment ${value}`);
            }

            values.set(name, String(value));
        },
        removeAttribute: (name) => values.delete(name),
        toggleAttribute(name, on) {
            if (on) {
                values.set(name, '');
            } else {
                values.delete(name);
            }
        },
    };
}

function stage({ moment = 'scene', broken = [], reduced = false, option } = {}) {
    const log = [];
    const errors = [];
    const frames = Object.fromEntries(NAMES.map((name) => {
        const prefix = name === moment ? '' : 'data-';
        const image = element({ [`${prefix}src`]: `/${name}.webp`, [`${prefix}srcset`]: `/${name}.webp 1100w` }, log);

        image.decode = () => (broken.includes(name) ? Promise.reject(new Error('broken')) : Promise.resolve());
        image.complete = true;
        image.naturalWidth = 0;

        return [name, image];
    }));
    const lean = {
        animate(keyframes, options) {
            const [from, to] = keyframes.map((frame) => Number(/-?[\d.]+/.exec(frame.transform)[0]));

            log.push(`lean ${from} ${to} ${options.duration}`);

            return { cancel() {} };
        },
    };
    const travel = { style: { setProperty: (name, value) => log.push(`rope ${value}`) } };
    const media = Object.assign(emitter(), { matches: reduced });
    const doc = Object.assign(emitter(), { hidden: false, defaultView: { matchMedia: () => media } });
    const root = Object.assign(element({ 'data-moment': moment }, log), {
        ownerDocument: doc,
        offsetWidth: 0,
        querySelector: (selector) => {
            if (selector === '[data-arena-travel]') {
                return travel;
            }

            if (selector === '[data-arena-lean]') {
                return lean;
            }

            return frames[/data-frame="([^"]+)"/.exec(selector)?.[1]] ?? null;
        },
    });
    const arena = createArena(root, { reducedMotion: option, onError: (error, name) => errors.push(name) });

    return { arena, root, frames, log, errors, doc, media, moment: () => root.getAttribute('data-moment') };
}

async function ready(options) {
    const set = stage(options);

    await set.arena.preload(NAMES);
    set.log.length = 0;

    return set;
}

beforeEach(() => {
    mock.timers.reset();
    mock.timers.enable({ apis: ['setTimeout'] });
});

test('a right answer leans for 100 ms, changes the picture, comes upright and goes back after 1.2 s', async () => {
    const { arena, log } = await ready();

    arena.answer('blue');
    assert.deepEqual(log, ['lean 0 4 100']);
    mock.timers.tick(99);
    assert.deepEqual(log, ['lean 0 4 100']);
    mock.timers.tick(1);
    assert.deepEqual(log.slice(1), ['moment blue-pull', 'lean -3.5 0 300']);
    mock.timers.tick(1099);
    assert.equal(log.length, 3);
    mock.timers.tick(1);
    assert.deepEqual(log.slice(3), ['lean 0 -4 100']);
    mock.timers.tick(100);
    assert.deepEqual(log.slice(4), ['moment scene', 'lean 3.5 0 300']);
});

test('red leans the other way', async () => {
    const { arena, log } = await ready();

    arena.answer('red');
    mock.timers.tick(100);

    assert.deepEqual(log, ['lean 0 -4 100', 'moment red-pull', 'lean 3.5 0 300']);
});

test('a second right answer of the same side keeps the picture and starts the wait again', async () => {
    const { arena, log, moment } = await ready();

    arena.answer('blue');
    mock.timers.tick(800);
    log.length = 0;
    arena.answer('blue');
    mock.timers.tick(100);

    assert.deepEqual(log, ['lean 0 4 100', 'lean 4 0 300']);
    mock.timers.tick(1099);
    assert.equal(moment(), 'blue-pull');
    run(101);
    assert.equal(moment(), 'scene');
});

test('an answer of the other side changes the picture at once', async () => {
    const { arena, log, moment } = await ready();

    arena.answer('blue');
    mock.timers.tick(500);
    log.length = 0;
    arena.answer('red');
    mock.timers.tick(100);

    assert.deepEqual(log, ['lean 0 -4 100', 'moment red-pull', 'lean 3.5 0 300']);
    mock.timers.tick(1000);
    assert.equal(moment(), 'red-pull', 'the return of the first answer is cancelled');
});

test('a call in the middle of the lean drops the first movement', async () => {
    const { arena, log } = await ready();

    arena.answer('blue');
    mock.timers.tick(50);
    arena.answer('red');
    run(5000);

    assert.deepEqual(log.filter((line) => line.startsWith('moment')), ['moment red-pull', 'moment scene']);
});

test('finish during a movement leaves the winner and no timer behind', async () => {
    const { arena, log, moment } = await ready();

    arena.answer('blue');
    mock.timers.tick(50);
    arena.finish('red-win');
    arena.answer('blue');
    run(5000);

    assert.equal(moment(), 'red-win');
    assert.deepEqual(log.filter((line) => line.startsWith('moment')), ['moment red-win']);
});

test('a draw ends in the balance and reset starts a new match', async () => {
    const { arena, log, moment } = await ready();

    arena.answer('blue');
    mock.timers.tick(100);
    arena.finish('scene');
    run(5000);
    assert.equal(moment(), 'scene');

    arena.setLead(3);
    log.length = 0;
    arena.reset();
    assert.deepEqual(log, ['rope 0']);
    arena.answer('blue');
    mock.timers.tick(100);
    assert.equal(moment(), 'blue-pull');
});

test('the group stands further left the further blue is ahead, and never more than a whole step', async () => {
    const { arena, log } = await ready();

    for (const lead of [0, 3, 6, -6, -3, 9, -9, Number.NaN]) {
        arena.setLead(lead);
    }

    assert.deepEqual(log, ['rope 0', 'rope -0.5', 'rope -1', 'rope 1', 'rope 0.5', 'rope -1', 'rope 1']);
});

test('only the first picture is asked for until preload', async () => {
    const { arena, frames } = stage();

    assert.equal(frames['blue-pull'].getAttribute('src'), null);
    await arena.preload(['blue-pull']);
    assert.equal(frames['blue-pull'].getAttribute('src'), '/blue-pull.webp');
    assert.equal(frames['blue-pull'].getAttribute('srcset'), '/blue-pull.webp 1100w');
    assert.equal(frames['red-pull'].getAttribute('src'), null);
});

test('a picture that fails leaves the balance and blocks nothing', async () => {
    const { arena, log, errors, frames, moment } = stage({ broken: ['blue-pull', 'blue-win'] });

    await arena.preload(['scene', 'blue-pull', 'red-pull']);
    assert.deepEqual(errors, ['blue-pull']);
    assert.equal(frames['blue-pull'].getAttribute('src'), null, 'the next call may try again');

    log.length = 0;
    arena.answer('blue');
    mock.timers.tick(100);
    assert.equal(moment(), 'scene');
    assert.deepEqual(log, ['lean 0 4 100', 'lean -3.5 0 300']);

    arena.finish('blue-win');
    await settle();
    assert.equal(moment(), 'scene');
});

test('a picture that arrives late takes its place if it is still wanted', async () => {
    const { arena, moment } = stage();

    arena.finish('red-win');
    assert.equal(moment(), 'scene');
    await settle();
    assert.equal(moment(), 'red-win');
});

test('a still result picture that fails falls back to the balance', async () => {
    const { errors, frames, moment } = stage({ moment: 'red-win', broken: ['red-win'] });

    await settle();

    assert.deepEqual(errors, ['red-win']);
    assert.equal(moment(), 'scene');
    assert.equal(frames.scene.getAttribute('src'), '/scene.webp');
});

test('reduced motion changes picture and place without a passage', async () => {
    const { arena, log, root, moment } = await ready({ reduced: true });

    arena.answer('blue');
    assert.equal(moment(), 'blue-pull');
    assert.equal(root.hasAttribute('data-still'), true);
    mock.timers.tick(1200);
    assert.equal(moment(), 'scene');
    assert.deepEqual(log, ['moment blue-pull', 'moment scene']);
});

test('the option wins over the setting of the device', async () => {
    const { arena, moment } = await ready({ reduced: false, option: true });

    arena.answer('red');
    assert.equal(moment(), 'red-pull');
});

test('the setting that changes during a movement ends the passage', async () => {
    const { arena, media, log, root, moment } = await ready();

    arena.answer('blue');
    mock.timers.tick(50);
    media.matches = true;
    media.emit();

    assert.equal(moment(), 'blue-pull');
    assert.equal(root.hasAttribute('data-still'), true);
    mock.timers.tick(100);
    assert.deepEqual(log, ['lean 0 4 100', 'moment blue-pull']);

    media.matches = false;
    media.emit();
    assert.equal(root.hasAttribute('data-still'), false);
});

test('a hidden tab ends in the balance without a timer', async () => {
    const { arena, doc, log, root, moment } = await ready();

    arena.answer('blue');
    mock.timers.tick(100);
    doc.hidden = true;
    doc.emit();

    assert.equal(moment(), 'scene');
    assert.equal(root.hasAttribute('data-still'), true);
    log.length = 0;
    run(5000);
    assert.deepEqual(log, []);

    doc.hidden = false;
    doc.emit();
    assert.equal(root.hasAttribute('data-still'), false);
});

test('a hidden tab keeps the winner', async () => {
    const { arena, doc, moment } = await ready();

    arena.finish('blue-win');
    doc.hidden = true;
    doc.emit();

    assert.equal(moment(), 'blue-win');
});

test('destroy removes listeners and timers', async () => {
    const { arena, doc, media, log } = await ready();

    arena.answer('blue');
    arena.destroy();
    log.length = 0;
    run(5000);
    arena.answer('red');
    arena.setLead(2);
    arena.finish('red-win');
    arena.setText('x');

    assert.deepEqual(log, []);
    assert.equal(doc.listeners.size + media.listeners.size, 0);
});

test('the text for readers follows the call', async () => {
    const { arena, root } = await ready();

    arena.setText('Ko\'k jamoa 2 qadam oldinda');

    assert.equal(root.getAttribute('aria-label'), 'Ko\'k jamoa 2 qadam oldinda');
});
