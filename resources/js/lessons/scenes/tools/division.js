import { NARROW, WIDE, accept, ignore, lengthOf, numeral, phrase, range, refuse } from '../support.js';

const FIGURES = 10;
const AIR = 8;
const STEP = 1.06;
const COLUMN = 0.76;
const BOX = 0.94;
const CORNER = 0.5;

const quotient = ({ a, b }) => Math.floor(a / b);

function stepsOf({ a, b }) {
    const digits = [...String(a)].map(Number);
    const steps = [];
    let part = 0;
    let line = 0;
    let first = 0;

    digits.forEach((digit, column) => {
        part = part * FIGURES + digit;

        if (steps.length === 0 && part < b && column < digits.length - 1) {
            return;
        }

        const figure = Math.floor(part / b);
        const rest = part - figure * b;
        const last = column === digits.length - 1;
        steps.push({ part, figure, rest, column, line, first, last });

        if (figure > 0) {
            line += 2;
            first = rest > 0 ? column - String(rest).length + 1 : column + 1;
        }

        part = rest;
    });

    return steps;
}

export const start = () => ({ made: 0 });

export const done = (scene, { made }) => made === stepsOf(scene).length;

export const next = (scene, state) => (done(scene, state) ? null : { type: 'figure', value: stepsOf(scene)[state.made].figure });

export function act(scene, state, { type, value }) {
    if (type !== 'figure' || done(scene, state)) {
        return ignore(state);
    }

    const { part, figure, rest } = stepsOf(scene)[state.made];

    if (value === figure) {
        return accept({ made: state.made + 1 });
    }

    if (figure === 0) {
        return refuse(state, 'division.zero', { part, by: scene.b });
    }

    return value > figure
        ? refuse(state, 'division.large', { figure: value, by: scene.b, product: value * scene.b, part })
        : refuse(state, 'division.small', { by: scene.b, rest: rest + (figure - value) * scene.b });
}

function plan(scene, narrow) {
    const width = narrow ? NARROW : WIDE;
    const steps = stepsOf(scene);
    const { line, figure } = steps.at(-1);
    const lines = line + (figure > 0 ? 3 : 1);
    const digits = String(scene.a).length;
    const across = COLUMN * (digits + 1) + CORNER * 2 + BOX * Math.max(steps.length, 2);
    const size = narrow ? Math.min(74, (width - 24) / across) : Math.min(84, (lines > 5 ? 560 : 430) / (lines * STEP));
    const [step, column, box, corner] = [STEP, COLUMN, BOX, CORNER].map((share) => share * size);
    const long = across * size;
    const left = (width - long) / 2 + column;
    const wall = left + digits * column + corner;
    const high = Math.max(lines, 3) * step;

    return { width, height: high + AIR * 2, steps, size, step, column, box, wall, long, left, lines, high, x: (place) => left + (place + 0.5) * column, y: (row) => AIR + (row + 0.5) * step, seat: (place) => wall + corner + (place + 0.5) * box };
}

export function view(scene, { made }, narrow) {
    const { width, height, steps, size, step, column, box, wall, long, left, high, x, y, seat } = plan(scene, narrow);
    const digits = [...String(scene.a)];
    const now = steps[made];
    const parts = [];
    const figure = (key, text, place, row, tone = 'ink', more = {}) => parts.push({ key, shape: 'text', text: String(text), size, tone, x: x(place), y: y(row), w: lengthOf('0', size), h: size, ...more });
    const row = (key, value, end, line, tone, enter = 'after') => [...String(value)].forEach((digit, index, all) => figure(`${key}-${index}`, digit, end - all.length + 1 + index, line, tone, { enter }));
    const right = left - column + long;

    parts.push({ key: 'wall', shape: 'rule', tone: 'dim', x: wall, y: AIR + high / 2, w: 7, h: high });
    parts.push({ key: 'shelf', shape: 'rule', tone: 'dim', x: (wall + right) / 2, y: AIR + step, w: right - wall + 7, h: 7 });

    if (now) {
        parts.push({ key: 'lit', shape: 'ground', tone: 'ready', x: (x(now.first) + x(now.column)) / 2, y: y(now.line), w: (now.column - now.first + 1) * column + 8, h: size * 1.02 });
    }

    digits.forEach((digit, place) => figure(`digit-${place}`, digit, place, 0, now?.line === 0 && place <= now.column ? 'main' : 'ink'));
    parts.push({ key: 'by', shape: 'text', text: String(scene.b), size, tone: now ? 'main' : 'ink', x: seat(0), y: y(0), w: lengthOf('0', size), h: size });

    steps.forEach(({ figure: value, rest, column: end, line, first, last }, index) => {
        const written = made > index;
        const place = { x: seat(index), y: y(1) + 4 };

        if (written) {
            parts.push({ key: `quotient-${index}`, shape: 'text', text: String(value), size, tone: 'main', ...place, w: lengthOf('0', size), h: size });
        } else {
            parts.push({ key: `dot-${index}`, shape: 'dot', ...place, w: size * 0.26, h: size * 0.26 });
        }

        if (!written) {
            return;
        }

        const under = value > 0 ? line + 2 : line;
        const active = now !== undefined && index === made - 1;

        if (value > 0) {
            row(`product-${index}`, value * scene.b, end, line + 1, 'ink');
            parts.push({ key: `minus-${index}`, shape: 'text', text: '−', size, tone: 'dim', x: x(first - 1), y: (y(line) + y(line + 1)) / 2, w: lengthOf('−', size), h: size * 0.5, enter: 'after' });
            parts.push({ key: `line-${index}`, shape: 'rule', tone: 'dim', x: (x(first) + x(end)) / 2, y: y(line + 1) + step / 2, w: (end - first + 1) * column + 6, h: 5, enter: 'after' });

            if (rest > 0 || last) {
                row(`rest-${index}`, rest, end, under, last && rest > 0 ? 'warm' : active ? 'main' : 'ink');
            }
        }

        if (!last) {
            figure(`down-${index}`, digits[end + 1], end + 1, under, now !== undefined && now.line === under ? 'main' : 'ink', { from: { x: x(end + 1), y: y(0) } });
        }
    });

    if (now) {
        parts.push({ key: 'asked', shape: 'pill', tone: 'asked', text: '', x: seat(made), y: y(1) + 4, w: box * 0.94, h: size * 0.94, size });
    }

    return { width, height, parts, choices: now ? range(FIGURES).map((value) => ({ text: String(value), action: { type: 'figure', value } })) : [], buttons: [] };
}

export function told(scene, state, words) {
    if (done(scene, state)) {
        const rest = scene.a % scene.b;

        return phrase(words, rest > 0 ? 'division.done_rest' : 'division.done', { number: numeral(quotient(scene)), rest });
    }

    return phrase(words, 'division.ask', { part: stepsOf(scene)[state.made].part, by: scene.b });
}
