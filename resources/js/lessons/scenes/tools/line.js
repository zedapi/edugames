import { shown } from '../notation.js';
import { NARROW, WIDE, accept, choicesOf, ignore, lengthOf, numeral, phrase, range, refuse, sum } from '../support.js';

const TALL = 130;
const LOW = 50;
const BALL = 46;
const SAMPLES = 24;
const CLOSE = 8;
const LEANS = [0, 20, -20, 40, -40, 60, -60, 80, -80];

const places = ({ from, jumps }) => range(jumps.length + 1).map((count) => from + sum(jumps.slice(0, count)));
const withUnit = ({ unit }, value) => (unit ? `${numeral(value)} ${unit}` : numeral(value));
const overlap = (a, b, air = 0) => a[0] < b[2] + air && b[0] < a[2] + air && a[1] < b[3] + air && b[1] < a[3] + air;
const around = ({ x, y, w, h }) => [x - w / 2, y - h / 2, x + w / 2, y + h / 2];

export const start = () => ({ made: 0 });

export const done = ({ jumps }, { made }) => made === jumps.length;

export const next = (scene, state) => (done(scene, state) ? null : { type: 'land', value: places(scene)[state.made + 1] });

function offered(scene, { made }) {
    const { min, max, tick, jumps } = scene;
    const here = places(scene)[made];
    const right = places(scene)[made + 1];
    const back = here - jumps[made];
    const near = [right + tick, right - tick, right + 2 * tick, right - 2 * tick, right + 3 * tick, right - 3 * tick];
    const good = (value) => value >= Math.min(0, min) && value !== here && value !== right;
    const inside = (value) => value >= min && value <= max;
    const close = [...near.filter((value) => good(value) && inside(value)), ...near.filter((value) => good(value) && !inside(value))];
    const one = made % 2 === 0 ? close[0] : close.find((value) => Math.sign(value - right) !== Math.sign(close[0] - right)) ?? close[0];
    const other = good(back) && back !== one ? back : close.find((value) => value !== one);

    return choicesOf(right, [one, other], `${here}:${right}:${made}`, { step: tick, allowed: good });
}

export function act(scene, state, { type, value }) {
    if (type !== 'land' || done(scene, state)) {
        return ignore(state);
    }

    const here = places(scene)[state.made];
    const jump = scene.jumps[state.made];

    if (value === here + jump) {
        return accept({ made: state.made + 1 });
    }

    if (value === here - jump) {
        return refuse(state, jump > 0 ? 'line.way_forward' : 'line.way_back');
    }

    return refuse(state, 'line.tick');
}

function plan(scene, narrow, words) {
    const { min, max, tick, label } = scene;
    const unit = shown(scene.unit ?? '', words);
    const width = narrow ? NARROW : WIDE;
    const size = narrow ? 42 : 46;
    const widest = Math.max(lengthOf(numeral(min), size), lengthOf(numeral(max), size));
    const edge = Math.max(widest / 2, BALL / 2) + 12;
    const tail = unit ? lengthOf(unit, size) + 20 : 0;
    const long = width - edge * 2 - tail;
    const at = (value) => edge + ((value - min) / (max - min)) * long;
    const reached = places(scene);
    const steps = [1, 2, 4, 5, 10, 20].map((times) => times * label).filter((value) => (value / (max - min)) * long >= widest + 16);
    const step = steps.find((value) => (max - min) % value === 0) ?? steps[0] ?? max - min;
    const notch = [1, 2, 5, 10].map((times) => times * tick).find((value) => label % value === 0 && (value / (max - min)) * long >= CLOSE) ?? label;
    const marked = range(Math.floor((max - min) / step) + 1).map((index) => min + index * step).filter((value) => value === max || unit === '' || at(max) - at(value) >= widest + 16);
    const arcs = scene.jumps.map((jump, index) => {
        const [x1, x2] = [at(reached[index]), at(reached[index + 1])];
        const w = Math.abs(x2 - x1);

        return { x: (x1 + x2) / 2, w, h: Math.min(narrow ? 110 : TALL, Math.max(LOW, w * 0.48)), back: jump < 0, x1, x2 };
    });
    const on = ({ x, w, h }, spot) => {
        const across = Math.abs(spot - x) / (w / 2);

        return across > 1 ? null : -h * Math.sqrt(1 - across ** 2);
    };
    const signs = [];
    arcs.forEach((arc, index) => {
        const text = scene.jumps[index] > 0 ? `+${numeral(scene.jumps[index])}` : `−${numeral(-scene.jumps[index])}`;
        const tag = { x: arc.x, y: -arc.h - size * 0.62 - 6, w: lengthOf(text, size + 4) + 8, h: size + 2, text };
        tag.x = Math.min(width - tag.w / 2 - 4, Math.max(tag.w / 2 + 4, tag.x));
        const hit = () => signs.some((sign) => overlap(around(tag), around(sign), 2))
            || arcs.some((each, order) => order !== index && range(9).some((part) => {
                const spot = tag.x - tag.w / 2 + (part / 8) * tag.w;
                const y = on(each, spot);

                return y !== null && y > tag.y - tag.h / 2 - 6 && y < tag.y + tag.h / 2 + 6;
            }));

        while (hit()) {
            tag.y -= 8;
        }

        signs.push(tag);
    });
    const numbers = 62;
    const flags = [];
    reached.forEach((value) => {
        if (marked.includes(value) || flags.some((flag) => flag.value === value)) {
            return;
        }

        const w = lengthOf(numeral(value), size) + 30;
        const free = (flag) => flags.every((other) => !overlap(around(flag), around(other), 6) && (flag.y !== other.y || Math.sign(flag.x - other.x) === Math.sign(value - other.value)));
        const spots = range(6).flatMap((level) => LEANS.map((lean) => ({
            value,
            x: Math.min(width - w / 2 - 4, Math.max(w / 2 + 4, at(value) + lean)),
            y: numbers + size + 24 + level * (size + 24),
            w,
            h: size + 16,
        })));
        const flag = spots.find(free) ?? spots[0];
        flags.push(flag);
    });
    const above = Math.max(BALL / 2 + 8, ...signs.map(({ y, h }) => h / 2 - y)) + 8;
    const below = Math.max(numbers + size / 2 + 10, ...flags.map(({ y, h }) => y + h / 2 + 8));

    return { width, height: above + below, line: above, at, size, marked, arcs, signs, flags, numbers, reached, long, edge, tail, notch, unit };
}

function road(arc, line) {
    const points = range(SAMPLES + 1).map((index) => {
        const angle = Math.PI * (1 - index / SAMPLES);

        return { x: arc.x + Math.cos(angle) * Math.abs(arc.w / 2) * (arc.back ? -1 : 1), y: line - Math.sin(angle) * arc.h };
    });
    const lengths = points.slice(1).map((point, index) => Math.hypot(point.x - points[index].x, point.y - points[index].y));
    const whole = sum(lengths);

    return points.map((point, index) => ({ ...point, offset: sum(lengths.slice(0, index)) / whole }));
}

export function view(scene, state, narrow, words) {
    const { width, height, line, at, size, marked, arcs, signs, flags, numbers, reached, long, edge, tail, notch, unit } = plan(scene, narrow, words);
    const { min, max, label } = scene;
    const seen = reached.slice(0, state.made + 1);
    const here = seen.at(-1);
    const middle = edge + long / 2;
    const parts = [
        ...flags.filter(({ value }) => seen.includes(value)).map((flag) => ({ key: `stem-${flag.value}`, shape: 'stem', x: (at(flag.value) + flag.x) / 2, y: line + flag.y / 2, w: Math.abs(flag.x - at(flag.value)) + 4, h: flag.y, lean: flag.x - at(flag.value) })),
        { key: 'axis', shape: 'axis', x: middle, y: line, w: long, h: 44, ticks: range(Math.floor((max - min) / notch) + 1).map((index) => [(index * notch * long) / (max - min) - long / 2, (index * notch) % label === 0]) },
        ...marked.map((value) => ({ key: `number-${value}`, shape: 'text', text: numeral(value), size, x: at(value), y: line + numbers, w: lengthOf(numeral(value), size), h: size, halo: true, ...(seen.includes(value) ? { tone: 'main', weight: 800 } : { tone: 'dim', weight: 600 }) })),
    ];

    if (unit) {
        parts.push({ key: 'unit', shape: 'text', text: unit, size: size * 0.9, tone: 'dim', weight: 600, x: at(marked.at(-1)) + lengthOf(numeral(marked.at(-1)), size) / 2 + 14 + (tail - 20) / 2, y: line + numbers, w: tail - 20, h: size });
    }

    parts.push(...flags.filter(({ value }) => seen.includes(value)).map(({ value, x, y, w, h }) => ({ key: `flag-${value}`, shape: 'pill', text: numeral(value), size, tone: 'tint', x, y: line + y, w, h })));
    range(state.made).forEach((index) => {
        const { x, w, h, back } = arcs[index];
        const sign = signs[index];
        const tone = back ? 'warm' : 'blue';
        parts.push({ key: `arc-${index}`, shape: 'arc', x, y: line - h / 2, w, h, back, tone, enter: 'draw' });
        parts.push({ key: `sign-${index}`, shape: 'text', text: sign.text, size: size + 4, tone: back ? 'warm' : 'main', x: sign.x, y: line + sign.y, w: sign.w - 8, h: size + 2, halo: true, enter: 'after' });
    });

    parts.push({ key: 'ball', shape: 'counter', tone: 'sun', x: at(here), y: line, w: BALL, h: BALL, ...(state.made > 0 ? { via: road(arcs[state.made - 1], line) } : {}) });

    return {
        width,
        height,
        parts,
        choices: done(scene, state) ? [] : offered(scene, state).map((value) => ({ text: shown(withUnit(scene, value), words), action: { type: 'land', value } })),
        buttons: [],
    };
}

export function told(scene, state, words) {
    const here = places(scene)[state.made];

    if (done(scene, state)) {
        return phrase(words, 'line.done', { number: withUnit(scene, here) });
    }

    const jump = scene.jumps[state.made];

    return phrase(words, jump > 0 ? 'line.ask_forward' : 'line.ask_back', { from: numeral(here), step: withUnit(scene, Math.abs(jump)) });
}
