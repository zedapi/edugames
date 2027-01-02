import { NARROW, WIDE, accept, choicesOf, ignore, phrase, range, refuse, sum } from '../support.js';

const NUMBER = 46;
const NARROW_NUMBER = 37;
const TIGHT_NUMBER = 34;
const LENGTH = 60;
const LENGTH_WIDE = 190;
const REACH = 24;
const RULER_MOVES = 13;
const NEAR = 0.6;

const long = ({ from, to }) => to - from;
const pushes = ({ way }) => way === 'zero';
const rulerMoves = ({ from, max }) => max <= 10 && from + max <= RULER_MOVES;
const free = (scene, { gaps }) => range(long(scene)).filter((which) => !gaps.includes(which));
const ready = (scene, state) => (pushes(scene) ? state.pushed : free(scene, state).length === 0);

export const start = (scene) => ({ ...(pushes(scene) ? { pushed: false } : { gaps: [] }), answer: false });

export const done = (scene, { answer }) => answer;

export function next(scene, state) {
    if (done(scene, state)) {
        return null;
    }

    if (!ready(scene, state)) {
        return pushes(scene) ? { type: 'push' } : { type: 'gap', which: free(scene, state)[0] };
    }

    return { type: 'answer', value: long(scene) };
}

export function act(scene, state, { type, which, by, unit, value }) {
    if (type === 'push' && pushes(scene) && !state.pushed) {
        const moved = by === undefined ? scene.from : (by / unit) * (rulerMoves(scene) ? 1 : -1);

        return Math.abs(moved - scene.from) <= NEAR ? accept({ ...state, pushed: true }) : refuse(state, 'ruler.zero');
    }

    if (type === 'gap' && !pushes(scene) && !ready(scene, state)) {
        const gap = which ?? free(scene, state)[0];

        return free(scene, state).includes(gap) ? accept({ ...state, gaps: [...state.gaps, gap] }) : ignore(state);
    }

    if (type === 'answer' && ready(scene, state) && !state.answer) {
        if (value === long(scene)) {
            return accept({ ...state, answer: true });
        }

        if (pushes(scene)) {
            return refuse(state, 'ruler.read');
        }

        if (value === scene.to) {
            return refuse(state, scene.from === 0 ? 'ruler.look' : 'ruler.end', { from: scene.from });
        }

        return refuse(state, value === long(scene) + 1 ? 'ruler.marks' : 'ruler.look');
    }

    return ignore(state);
}

function plan(scene, narrow) {
    const width = narrow ? NARROW : WIDE;
    const size = narrow ? (scene.max > 10 ? TIGHT_NUMBER : NARROW_NUMBER) : NUMBER;
    const ends = narrow ? [14, 25] : [44, 44];
    const span = pushes(scene) && rulerMoves(scene) ? scene.max + scene.from : scene.max;
    const unit = Math.min(150, (width - sum(ends)) / span);
    const left = ends[0] + (width - sum(ends) - span * unit) / 2;
    const thick = narrow ? 64 : 76;
    const lane = pushes(scene) ? 0 : narrow ? 66 : 76;
    const high = narrow ? 128 : 142;
    const rod = 8 + LENGTH + 14 + thick / 2;
    const top = rod + thick / 2 + 12 + lane + (lane ? 10 : 0);

    return { width, size, ends, unit, left, thick, lane, high, rod, top, height: top + high + 8 };
}

export function view(scene, state, narrow) {
    const { width, size, ends, unit, left, thick, lane, high, rod, top, height } = plan(scene, narrow);
    const ruled = rulerMoves(scene);
    const [shift, slip] = !pushes(scene) ? [0, 0] : ruled ? [state.pushed ? scene.from : 0, 0] : [0, state.pushed ? scene.from : 0];
    const from = left + (scene.from - slip) * unit;
    const w = long(scene) * unit;
    const middle = from + w / 2;
    const waits = !ready(scene, state);
    const push = { press: { type: 'push' }, grab: { type: 'push', unit }, slide: 'x' };
    const bottom = top + high * 0.16;
    const parts = [
        { key: 'ruler', shape: 'ruler', x: left + (shift + scene.max / 2) * unit + (ends[1] - ends[0]) / 2, y: top + high / 2, w: scene.max * unit + sum(ends), h: high, unit, zero: ends[0], max: scene.max, size, joined: true, ...(waits && pushes(scene) && ruled ? { ...push, name: ['ruler.push_ruler'] } : {}) },
        ...[from, from + w].map((x, index) => ({ key: `edge-${index}`, shape: 'stem', lean: 0, x, y: (rod + bottom) / 2, w: 4, h: bottom - rod, joined: true })),
        { key: 'pencil', shape: 'pencil', x: middle, y: rod, w, h: thick, joined: true, ...(waits && pushes(scene) && !ruled ? { ...push, ground: [104, 108], name: ['ruler.push_pencil'] } : {}) },
    ];

    if (!pushes(scene)) {
        range(long(scene)).forEach((which) => {
            const order = state.gaps.indexOf(which);
            const place = { x: from + (which + 0.5) * unit, y: top - 10 - lane / 2, w: unit - 6, h: lane };
            const gap = { type: 'gap', which };
            parts.push(
                { key: `lane-${which}`, shape: 'ground', tone: 'lane', ...place },
                order === -1
                    ? { key: `gap-${which}`, shape: 'pad', ...place, h: lane + REACH, ...(narrow ? {} : { press: gap, name: ['ruler.gap', { number: which + 1 }] }) }
                    : { key: `step-${which}`, shape: 'bar', tone: 'sun', text: String(order + 1), size: narrow ? 42 : 50, ...place, enter: 'drop' },
            );
        });

        if (narrow && waits) {
            const wide = Math.max(w, 120);
            parts.push({ key: 'all', shape: 'pad', x: Math.min(width - wide / 2 - 4, Math.max(wide / 2 + 4, middle)), y: (rod - thick / 2 + top - 6) / 2, w: wide, h: top - 6 - rod + thick / 2, press: { type: 'gap' }, name: ['ruler.next_gap'] });
        }
    }

    parts.push({ key: 'length', shape: 'pill', size: 46, x: Math.min(width - LENGTH_WIDE / 2 - 4, Math.max(LENGTH_WIDE / 2 + 4, middle)), y: 8 + LENGTH / 2, w: LENGTH_WIDE, h: LENGTH, joined: true, ...(state.answer ? { word: ['ruler.length', { count: long(scene) }], tone: 'blue' } : { word: ['ruler.length', { count: '?' }], tone: 'asked' }) });

    return {
        width,
        height,
        parts,
        choices: waits || state.answer
            ? []
            : choicesOf(long(scene), [scene.to, long(scene) + 1], `${scene.from}:${scene.to}`, { allowed: (value) => value > 0 }).map((value) => ({ text: String(value), action: { type: 'answer', value } })),
        buttons: [],
    };
}

export function told(scene, state, words) {
    if (state.answer) {
        return phrase(words, 'ruler.done', { count: long(scene) });
    }

    if (ready(scene, state)) {
        return phrase(words, 'ruler.ask');
    }

    if (pushes(scene)) {
        return phrase(words, rulerMoves(scene) ? 'ruler.move_ruler' : 'ruler.move_pencil', { from: scene.from });
    }

    return phrase(words, state.gaps.length === 0 ? 'ruler.count' : 'ruler.count_on', { count: state.gaps.length });
}
