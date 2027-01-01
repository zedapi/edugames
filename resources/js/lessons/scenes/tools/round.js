import { NARROW, WIDE, accept, choicesOf, ignore, lengthOf, mixed, numeral, phrase, range, refuse } from '../support.js';

const PILL = 78;
const BALL = 44;
const LINE = 168;
const NUMBERS = 62;
const BAR = 40;
const SIDES = ['left', 'right'];

const lowOf = ({ n, to }) => Math.floor(n / to) * to;
const highOf = (scene) => lowOf(scene) + scene.to;
const middleOf = (scene) => lowOf(scene) + scene.to / 2;
const isMiddle = (scene) => scene.n === middleOf(scene);
const rightOf = (scene) => (scene.n < middleOf(scene) ? lowOf(scene) : highOf(scene));
const stageOf = (scene, { made }) => (isMiddle(scene) ? ['between', 'nearest'] : ['between', 'side', 'nearest'])[made];

export const start = () => ({ made: 0 });

export const done = (scene, state) => stageOf(scene, state) === undefined;

const wanted = {
    between: lowOf,
    side: (scene) => SIDES[scene.n < middleOf(scene) ? 0 : 1],
    nearest: rightOf,
};

export function next(scene, state) {
    const type = stageOf(scene, state);

    return type === undefined ? null : { type, value: wanted[type](scene) };
}

function reasonOf(scene, { type, value }) {
    const { n, to } = scene;
    const [low, high, middle] = [lowOf(scene), highOf(scene), middleOf(scene)];

    if (type === 'between') {
        return ['round.not_between', { number: numeral(n), low: numeral(value), high: numeral(value + to) }];
    }

    if (type === 'side') {
        return [n < middle ? 'round.smaller' : 'round.larger', { number: numeral(n), middle: numeral(middle) }];
    }

    if (value !== low && value !== high) {
        return ['round.cut', { low: numeral(low), high: numeral(high) }];
    }

    return isMiddle(scene)
        ? ['round.agreed']
        : ['round.farther', { other: numeral(value), far: numeral(Math.abs(n - value)), right: numeral(rightOf(scene)), near: numeral(Math.abs(n - rightOf(scene))) }];
}

export function act(scene, state, action) {
    if (done(scene, state) || action.type !== stageOf(scene, state)) {
        return ignore(state);
    }

    return action.value === wanted[action.type](scene) ? accept({ made: state.made + 1 }) : refuse(state, ...reasonOf(scene, action));
}

function offered(scene, type) {
    const { n, to } = scene;
    const low = lowOf(scene);

    if (type === 'between') {
        return choicesOf(low, [low + to, low - to], `${n}:${to}`, { step: to }).map((value) => ({ text: `${numeral(value)}–${numeral(value + to)}`, action: { type, value } }));
    }

    if (type === 'side') {
        return SIDES.map((value) => ({ word: `round.${value}`, action: { type, value } }));
    }

    const cut = Math.floor(n / to);
    const values = [low, highOf(scene), ...(cut === low || cut === highOf(scene) ? [highOf(scene) + to] : [cut])];

    return mixed(values, `${n}?${to}`).map((value) => ({ text: numeral(value), action: { type, value } }));
}

function apart(first, second, width) {
    const gap = (first.w + second.w) / 2 + 24;
    const clamp = ({ x, w }) => Math.min(width - w / 2 - 6, Math.max(w / 2 + 6, x));
    let [left, right] = [clamp(first), clamp(second)];

    if (right - left < gap) {
        if (first.long < second.long) {
            right = Math.min(width - second.w / 2 - 6, left + gap);
            left = Math.min(left, right - gap);
        } else {
            left = Math.max(first.w / 2 + 6, right - gap);
            right = Math.max(right, left + gap);
        }
    }

    return [left, right];
}

export function view(scene, state, narrow) {
    const { n, to } = scene;
    const width = narrow ? NARROW : WIDE;
    const size = narrow ? 42 : 50;
    const [low, middle, high] = [lowOf(scene), middleOf(scene), highOf(scene)];
    const type = stageOf(scene, state);
    const over = type === undefined;
    const placed = state.made > 0;
    const edge = Math.max(70, lengthOf(numeral(high), size) / 2 + 24);
    const long = width - edge * 2;
    const at = (value) => edge + ((value - low) / to) * long;
    const measured = type === 'nearest' || over;
    const answer = rightOf(scene);
    const text = measured ? `${numeral(n)} ≈ ${over ? numeral(answer) : '?'}` : numeral(n);
    const head = narrow ? 50 : 56;
    const pill = lengthOf(text, head) + 56;
    const x = at(n);
    const flag = Math.min(width - pill / 2 - 4, Math.max(pill / 2 + 4, placed ? x : width / 2));
    const parts = [];

    if (placed) {
        parts.push({ key: 'stem', shape: 'stem', x: (x + Math.min(flag + pill / 2 - 40, Math.max(flag - pill / 2 + 40, x))) / 2, y: (PILL + LINE) / 2 + 2, w: 8, h: LINE - PILL - 4, lean: x - Math.min(flag + pill / 2 - 40, Math.max(flag - pill / 2 + 40, x)) });
        parts.push({ key: 'half', shape: 'rule', tone: 'warm', dash: '2 15', x: at(middle), y: LINE, w: 7, h: 84 });
    }

    parts.push({ key: 'axis', shape: 'axis', x: width / 2, y: LINE, w: long, h: 48, ticks: range(11).map((index) => [(index * long) / 10 - long / 2, index % 5 === 0]) });
    [['low', low], ['middle', middle], ['high', high]].forEach(([key, value]) => {
        const label = placed ? numeral(value) : '?';
        const w = lengthOf(label, size);
        const place = { key, x: at(value), y: LINE + NUMBERS, text: label, size };

        if (over && value === answer) {
            parts.push({ ...place, shape: 'pill', tone: 'blue', w: w + 36, h: size + 18 });
        } else if (placed || value !== middle) {
            parts.push({ ...place, shape: 'text', tone: !placed ? 'main' : value === middle ? 'warm' : 'ink', w, h: size });
        }
    });

    if (measured) {
        const top = LINE + NUMBERS + size / 2 + 20;
        const spans = [['near', low, n], ['far', n, high]].map(([key, from, till]) => ({ key, value: till - from, x: (at(from) + at(till)) / 2, long: at(till) - at(from), end: from === low ? low : high }));
        const signs = spans.map(({ x: middleX, long: span, value }) => ({ x: middleX, long: span, w: lengthOf(numeral(value), size) }));
        const places = apart(...signs, width);
        spans.forEach(({ key, value, x: middleX, long: span, end }, index) => {
            const nearer = over && !isMiddle(scene) && end === answer;
            parts.push({ key: `span-${key}`, shape: 'bar', tone: nearer ? 'blue' : 'sky', text: '', x: middleX, y: top + BAR / 2, w: Math.max(3, span - 5), h: BAR, enter: 'grow' });
            parts.push({ key: `far-${key}`, shape: 'text', text: numeral(value), size, tone: nearer ? 'main' : 'ink', x: places[index], y: top + BAR + 12 + size / 2, w: signs[index].w, h: size, enter: 'after' });
        });
    }

    parts.push({ key: 'flag', shape: 'pill', tone: 'sun', x: flag, y: PILL / 2 + 4, w: pill, h: PILL, text, size: head });

    if (placed) {
        parts.push({ key: 'ball', shape: 'counter', tone: 'sun', x, y: LINE, w: BALL, h: BALL, from: { x: width / 2, y: PILL } });
    }

    return { width, height: LINE + NUMBERS + size / 2 + 20 + BAR + 12 + size + 12, parts, choices: over ? [] : offered(scene, type), buttons: [] };
}

export function told(scene, state, words) {
    const type = stageOf(scene, state);
    const number = numeral(scene.n);

    if (type === undefined) {
        return phrase(words, isMiddle(scene) ? 'round.done_middle' : 'round.done', { number, answer: numeral(rightOf(scene)) });
    }

    if (type === 'between') {
        return phrase(words, `round.between_${scene.to}`, { number });
    }

    if (type === 'side') {
        return phrase(words, 'round.ask_side', { number, middle: numeral(middleOf(scene)) });
    }

    return phrase(words, isMiddle(scene) ? 'round.ask_middle' : 'round.ask_nearest', { number });
}
