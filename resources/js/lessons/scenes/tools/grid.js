import { shown } from '../notation.js';
import { NARROW, WIDE, accept, choicesOf, ignore, lengthOf, phrase, range, refuse, sum } from '../support.js';

const SIDES = 4;
const BALL = 38;
const THICK = 15;
const LARGEST = 96;
const PILL = 84;

const walks = ({ show }) => show === 'around';
const lengths = ({ w, h }) => [w, h, w, h];
const areaOf = ({ w, h }) => w * h;
const aroundOf = ({ w, h }) => 2 * (w + h);
const rightOf = (scene) => (walks(scene) ? aroundOf(scene) : areaOf(scene));
const pressesOf = (scene) => (walks(scene) ? SIDES : scene.h);
const unitOf = (scene) => (scene.unit ? ` ${scene.unit}${walks(scene) ? '' : '²'}` : '');
const calcOf = (scene, made) => (walks(scene) ? lengths(scene).slice(0, made).join(' + ') : `${scene.w} · ${made}`);
const valueOf = (scene, made) => (walks(scene) ? sum(lengths(scene).slice(0, made)) : scene.w * made);

export const start = () => ({ made: 0, answer: false });

export const done = (scene, state) => state.answer;

export function next(scene, state) {
    if (done(scene, state)) {
        return null;
    }

    return state.made < pressesOf(scene) ? { type: 'lay' } : { type: 'answer', value: rightOf(scene) };
}

export function act(scene, state, { type, value }) {
    const ready = state.made === pressesOf(scene);

    if (type === 'lay' && !ready) {
        return accept({ ...state, made: state.made + 1 });
    }

    if (type !== 'answer' || !ready || done(scene, state)) {
        return ignore(state);
    }

    if (value === rightOf(scene)) {
        return accept({ ...state, answer: true });
    }

    const known = walks(scene)
        ? { [scene.w + scene.h]: 'grid.half', [areaOf(scene)]: 'grid.not_area' }
        : { [aroundOf(scene)]: 'grid.not_around' };

    return refuse(state, known[value] ?? 'grid.count', { calc: calcOf(scene, pressesOf(scene)) });
}

function plan(scene, narrow, words) {
    const { w, h } = scene;
    const unit = shown(scene.unit ?? '', words);
    const width = narrow ? NARROW : WIDE;
    const size = narrow ? 42 : 46;
    const across = (text) => (unit ? `${text} ${unit}` : String(text));
    const column = narrow ? Math.max(lengthOf(h, size), lengthOf(unit, size)) + 30 : lengthOf(across(h), size) + 40;
    const line = size + 26;
    const right = walks(scene) ? column : 20;
    const below = walks(scene) ? line : 14;
    const cell = Math.min(LARGEST, (narrow ? width - column * (walks(scene) ? 2 : 1) - 30 : walks(scene) ? 460 : 540) / w, (narrow ? 420 : walks(scene) ? 300 : 350) / h);
    const [long, high] = [cell * w, cell * h];
    const result = `= ${rightOf(scene)}${unitOf(scene)}`;
    const split = walks(scene) && !narrow;
    const text = shown(split ? calcOf(scene, SIDES) : `${calcOf(scene, pressesOf(scene))} ${result}`, words);
    const block = column + long + right;
    const gap = 50;
    const room = narrow ? width - 24 : width - block - gap - 30;
    const big = Math.min(narrow ? 58 : 66, room / lengthOf(text, 1));
    const calc = lengthOf(text, big);
    const foot = narrow ? PILL + 16 : 0;
    const height = Math.max(narrow ? 300 : 250, line + high + below + foot);
    const start = narrow ? (width - block) / 2 : (width - block - gap - calc) / 2;
    const left = start + column;
    const top = (height - line - high - below - foot) / 2 + line;

    return { width, height, split, size, cell, long, high, left, top, column, line, unit, big, across, block: { x: start + block / 2, y: top + (high + below - line) / 2, w: block, h: high + line + below }, calc: narrow ? { x: width / 2, y: height - foot / 2 } : { x: start + block + gap + calc / 2, y: top + high / 2 } };
}

export function view(scene, state, narrow, words) {
    const { w, h } = scene;
    const { width, height, split, size, cell, long, high, left, top, column, line, unit, big, across, block, calc } = plan(scene, narrow, words);
    const ready = state.made === pressesOf(scene);
    const [right, bottom] = [left + long, top + high];
    const parts = [{ key: 'board', shape: 'board', x: left + long / 2, y: top + high / 2, w: long, h: high, u: cell }];
    const level = (key, y, tone) => parts.push({ key, shape: 'text', text: across(w), size, tone, x: left + long / 2, y, w: lengthOf(across(w), size), h: size });
    const upright = (key, x, tone) => {
        if (narrow && unit) {
            parts.push({ key, shape: 'text', text: String(h), size, tone, x, y: top + high / 2 - size * 0.52, w: lengthOf(h, size), h: size });
            parts.push({ key: `${key}-unit`, shape: 'text', text: unit, size, tone, x, y: top + high / 2 + size * 0.52, w: lengthOf(unit, size), h: size });

            return;
        }

        parts.push({ key, shape: 'text', text: across(h), size, tone, x, y: top + high / 2, w: lengthOf(across(h), size), h: size });
    };
    const walked = (side) => walks(scene) && state.made > side;

    if (!walks(scene)) {
        parts.push(...range(state.made).map((row) => ({ key: `row-${row}`, shape: 'cells', tone: 'blue', u: cell, x: left + long / 2, y: top + (row + 0.5) * cell, w: long, h: cell, enter: 'grow' })));
    }

    level('top', top - line / 2 - 2, walked(0) ? 'main' : 'ink');
    upright('left', left - column / 2 - 3, walked(3) ? 'main' : 'ink');

    if (walked(1)) {
        upright('right', right + column / 2 + 3, 'main');
    }

    if (walked(2)) {
        level('bottom', bottom + line / 2 + 2, 'main');
    }

    if (walks(scene)) {
        const corners = [[left, top], [right, top], [right, bottom], [left, bottom], [left, top]];
        range(state.made).forEach((side) => {
            const [[x1, y1], [x2, y2]] = corners.slice(side, side + 2);
            parts.push({ key: `side-${side}`, shape: 'rule', tone: side % 2 === 0 ? 'blue' : 'sun', back: side > 1, x: (x1 + x2) / 2, y: (y1 + y2) / 2, w: Math.abs(x2 - x1) + THICK, h: Math.abs(y2 - y1) + THICK, enter: 'draw' });
        });
        const [x, y] = corners[state.made];
        parts.push({ key: 'ball', shape: 'counter', tone: 'warm', x, y, w: BALL, h: BALL });
    }

    if (state.made === 0) {
        parts.push({ key: 'asked', shape: 'pill', tone: 'asked', ...calc, w: 120, h: PILL, text: '?', size: 54 });
    } else {
        const result = `= ${!ready ? valueOf(scene, state.made) : state.answer ? `${rightOf(scene)}${unitOf(scene)}` : '?'}`;
        const lines = (split ? [calcOf(scene, state.made), result] : [`${calcOf(scene, state.made)} ${result}`]).map((line) => shown(line, words));
        parts.push(...lines.map((text, index) => ({ key: `calc-${index}`, shape: 'text', tone: 'main', text, size: big, x: calc.x, y: calc.y + (index - (lines.length - 1) / 2) * big * 1.3, w: lengthOf(text, big), h: big })));
    }

    if (!ready) {
        parts.push({ key: 'hand', shape: 'pad', ...block, press: { type: 'lay' }, name: [walks(scene) ? 'grid.next_side' : 'grid.next_row'] });
    }

    const wrong = walks(scene) ? [areaOf(scene), w + h] : [aroundOf(scene)];

    return {
        width,
        height,
        parts,
        choices: ready && !state.answer ? choicesOf(rightOf(scene), wrong, `${scene.show}${w}:${h}`, { allowed: (value) => value > 0 }).map((value) => ({ text: String(value), action: { type: 'answer', value } })) : [],
        buttons: [],
    };
}

export function told(scene, state, words) {
    if (state.answer) {
        return phrase(words, 'grid.done', { answer: `${rightOf(scene)}${unitOf(scene)}` });
    }

    if (state.made === pressesOf(scene)) {
        return phrase(words, walks(scene) ? 'grid.ask_around' : 'grid.ask_area');
    }

    return walks(scene)
        ? phrase(words, 'grid.walk', { count: SIDES - state.made })
        : phrase(words, 'grid.lay', { count: scene.h - state.made });
}
