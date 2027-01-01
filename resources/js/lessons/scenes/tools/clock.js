import { NARROW, WIDE, accept, choicesOf, ignore, lengthOf, phrase, range, refuse } from '../support.js';

const HOUR = 60;
const FIVE = 5;
const HALF_DAY = 720;
const ROUND = 360;
const LAPS = ['sun', 'warm', 'sky', 'sun'];

const read = (time) => {
    const [hours, minutes] = time.split(':').map(Number);

    return (hours % 12) * HOUR + minutes;
};
const hourOf = (time) => Math.floor((time % HALF_DAY) / HOUR) || 12;
const write = (time) => `${hourOf(time)}:${String(time % HOUR).padStart(2, '0')}`;
const goal = ({ from, to }) => (to === undefined ? null : (read(to) - read(from) + HALF_DAY) % HALF_DAY);
const nowOf = ({ from }, { passed = 0 }) => read(from) + passed;
const exchanged = (time) => (Math.floor((time % HOUR) / FIVE) % 12) * HOUR + (hourOf(time) % 12) * FIVE;

export const start = (scene) => (goal(scene) === null ? { answer: false } : { passed: 0 });

export const done = (scene, state) => (goal(scene) === null ? state.answer : state.passed === goal(scene));

export function next(scene, state) {
    if (done(scene, state)) {
        return null;
    }

    if (goal(scene) === null) {
        return { type: 'answer', value: read(scene.from) };
    }

    const left = goal(scene) - state.passed;

    return { type: 'turn', by: left >= HOUR ? HOUR : left > 0 ? FIVE : -FIVE };
}

function turn(scene, state, by) {
    const passed = state.passed + by;

    if (by === 0) {
        return ignore(state);
    }

    if (passed < 0) {
        return refuse(state, 'clock.forward');
    }

    if (passed >= goal(scene) + HOUR) {
        return scene.ask === 'end' ? refuse(state, 'clock.too_long', { minutes: goal(scene) }) : refuse(state, 'clock.too_far', { to: scene.to });
    }

    const nearer = by > 0 ? passed <= goal(scene) : state.passed > goal(scene) && passed >= goal(scene);

    return nearer ? accept({ passed }) : { ...ignore(state), state: { passed } };
}

export function act(scene, state, { type, by, value }) {
    if (done(scene, state)) {
        return ignore(state);
    }

    if (goal(scene) !== null) {
        return type === 'turn' ? turn(scene, state, by) : type === 'drag' ? turn(scene, state, Math.round((by * HOUR) / ROUND / FIVE) * FIVE) : ignore(state);
    }

    if (type !== 'answer') {
        return ignore(state);
    }

    const time = read(scene.from);

    if (value === time) {
        return accept({ answer: true });
    }

    if (value === (time + HOUR) % HALF_DAY) {
        return refuse(state, time % HOUR === 0 ? 'clock.exact' : 'clock.not_yet', { hour: hourOf(time), next: hourOf(time + HOUR) });
    }

    return refuse(state, value === exchanged(time) ? 'clock.hands' : 'clock.minutes');
}

const passedText = (passed) => {
    const [hours, minutes] = [Math.floor(passed / HOUR), passed % HOUR];

    return hours === 0 ? ['clock.min', { minutes }] : minutes === 0 ? ['clock.hours', { hours }] : ['clock.both', { hours, minutes }];
};

export function view(scene, state, narrow) {
    const width = narrow ? NARROW : WIDE;
    const size = narrow ? 452 : 520;
    const middle = narrow ? { x: width / 2, y: 6 + size / 2 } : { x: 290, y: 6 + size / 2 };
    const time = nowOf(scene, state);
    const asks = goal(scene) === null;
    const open = !asks && !done(scene, state);
    const first = ((read(scene.from) % HOUR) * ROUND) / HOUR;
    const parts = [
        { key: 'face', shape: 'face', ...middle, w: size, h: size },
        ...range(Math.min(12, (state.passed ?? 0) / FIVE)).map((which) => ({ key: `pass-${which}`, shape: 'pass', ...middle, w: size, h: size, start: first + which * 30, tone: LAPS[Math.ceil((state.passed / FIVE - which) / 12) - 1] })),
        { key: 'marks', shape: 'marks', ...middle, w: size, h: size },
        { key: 'hour', shape: 'needle', ...middle, w: 40, h: size * 0.5, tone: 'main', long: size * 0.235, thick: size * 0.05, turn: time / 2, gear: 1 / 12, joined: true },
        { key: 'minute', shape: 'needle', ...middle, w: 100, h: size * 0.76, tone: 'ink', long: size * 0.375, thick: size * 0.024, turn: time * 6, gear: 1, joined: true, ...(open ? { grab: { type: 'drag' }, slide: 'turn', along: ['hour', 'minute'] } : {}) },
        { key: 'numerals', shape: 'numerals', ...middle, w: size, h: size, size: size * 0.115, far: size * 0.315 },
    ];
    const figures = (key, text, tone, big, x, y) => ({ key, shape: 'text', text, size: big, tone, x, y, w: lengthOf(text, big), h: big });

    if (narrow) {
        const line = 6 + size + 14 + 52;

        if (asks) {
            parts.push(state.answer ? figures('now', write(time), 'main', 100, width / 2, line) : { key: 'asked', shape: 'pill', text: '?', size: 64, tone: 'asked', x: width / 2, y: line, w: 240, h: 96 });
        } else {
            parts.push(figures('now', write(time), 'main', 92, 148, line));
            parts.push({ key: 'passed', shape: 'pill', word: passedText(state.passed), size: 40, tone: 'sun', x: 448, y: line, w: 288, h: 76 });
        }

        return { width, height: line + 60, parts, ...rows(scene, state) };
    }

    const side = 880;

    if (asks) {
        parts.push(state.answer ? figures('now', write(time), 'main', 210, side, middle.y) : { key: 'asked', shape: 'pill', text: '?', size: 130, tone: 'asked', x: side, y: middle.y, w: 460, h: 210 });
    } else {
        parts.push(figures('way', `${scene.from} → ${scene.ask === 'end' && open ? '?' : scene.to}`, 'dim', 72, side, 78));
        parts.push(figures('now', write(time), 'main', 200, side, middle.y));
        parts.push({ key: 'passed', shape: 'pill', word: passedText(state.passed), size: 62, tone: 'sun', x: side, y: size - 66, w: 470, h: 104 });
    }

    return { width, height: size + 16, parts, ...rows(scene, state) };
}

function rows(scene, state) {
    const over = done(scene, state);

    if (goal(scene) !== null) {
        const turns = [['plus_hour', HOUR], ['plus_five', FIVE], ['minus_five', -FIVE]].filter(([, by]) => by < HOUR || goal(scene) - state.passed >= HOUR);

        return { choices: [], buttons: over ? [] : turns.map(([word, by]) => ({ word: `clock.${word}`, action: { type: 'turn', by } })) };
    }

    const time = read(scene.from);
    const offered = over ? [] : choicesOf(time, [(time + HOUR) % HALF_DAY, exchanged(time)], scene.from, { step: FIVE, allowed: (value) => value >= 0 && value < HALF_DAY });

    return { choices: offered.map((value) => ({ text: write(value), action: { type: 'answer', value } })), buttons: [] };
}

export function told(scene, state, words) {
    const now = write(nowOf(scene, state));

    if (goal(scene) === null) {
        return phrase(words, state.answer ? 'clock.reads' : 'clock.ask', state.answer ? { now } : {});
    }

    if (done(scene, state)) {
        return phrase(words, 'clock.done', { now });
    }

    const late = state.passed > goal(scene);

    if (scene.ask === 'end') {
        return phrase(words, late ? 'clock.over' : 'clock.left', { now, minutes: Math.abs(goal(scene) - state.passed) });
    }

    return phrase(words, late ? 'clock.back' : 'clock.turn', { now, to: scene.to });
}
