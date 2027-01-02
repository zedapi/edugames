import { NARROW, WIDE, accept, ignore, lengthOf, phrase, range, refuse } from '../support.js';

const SIGNS = ['<', '=', '>'];
const TEN = 10;
const SQUARES = ['a', 'b'];
const TONES = ['blue', 'sun'];
const PILL = 76;

const goal = (number) => {
    const [, tenths, cells = '0'] = number.match(/,(\d)(\d)?$/);

    return [Number(tenths), Number(cells)];
};
const cellsOf = (number) => goal(number)[0] * TEN + goal(number)[1];
const squares = (scene) => SQUARES.filter((name) => scene[name] !== undefined);
const isFull = (scene, state, name) => state[name].every((count, place) => count === goal(scene[name])[place]);
const active = (scene, state) => squares(scene).find((name) => !isFull(scene, state, name));
const rightOf = ({ a, b }) => SIGNS[Math.sign(cellsOf(a) - cellsOf(b)) + 1];

export const start = (scene) => ({ ...Object.fromEntries(squares(scene).map((name) => [name, [0, 0]])), sign: null });

export const done = (scene, state) => active(scene, state) === undefined && (scene.b === undefined || state.sign !== null);

export function next(scene, state) {
    if (done(scene, state)) {
        return null;
    }

    const name = active(scene, state);

    if (name === undefined) {
        return { type: 'sign', value: rightOf(scene) };
    }

    return { type: 'fill', place: state[name][0] < goal(scene[name])[0] ? 0 : 1 };
}

export function act(scene, state, { type, place, value }) {
    const name = active(scene, state);

    if (type === 'fill' && name !== undefined && [0, 1].includes(place)) {
        if (state[name][place] === goal(scene[name])[place]) {
            const none = goal(scene[name])[place] === 0;

            return refuse(state, `hundred.${place === 0 ? (none ? 'only_cells' : 'no_column') : none ? 'only_columns' : 'no_cell'}`, { number: scene[name] });
        }

        return accept({ ...state, [name]: state[name].map((count, index) => count + (index === place ? 1 : 0)) });
    }

    if (type !== 'sign' || name !== undefined || done(scene, state)) {
        return ignore(state);
    }

    if (value === rightOf(scene)) {
        return accept({ ...state, sign: value });
    }

    const longer = scene.a.length !== scene.b.length && value === SIGNS[Math.sign(scene.a.length - scene.b.length) + 1];

    return refuse(state, longer ? 'hundred.longer' : 'hundred.look', { first: cellsOf(scene.a), second: cellsOf(scene.b) });
}

function plan(scene, narrow) {
    const names = squares(scene);
    const width = narrow ? NARROW : WIDE;
    const u = names.length === 1 ? (narrow ? 40 : 34) : narrow ? 28 : 34;
    const side = u * TEN;
    const head = narrow ? 76 : 72;
    const count = narrow ? 62 : 0;
    const centres = names.length === 1 ? [width / 2] : narrow ? [146, 454] : [355, 845];

    return { names, width, u, side, top: head + 6, count, centres, height: head + 6 + side + 12 + count };
}

export function view(scene, state, narrow) {
    const { names, width, u, side, top, count, centres, height } = plan(scene, narrow);
    const now = active(scene, state);
    const size = narrow ? 50 : 56;
    const parts = [];

    names.forEach((name, index) => {
        const x = centres[index];
        const left = x - side / 2;
        const [tenths, cells] = goal(scene[name]);
        const [columns, ones] = state[name];
        const wide = lengthOf(scene[name], size);
        const tone = TONES[index];
        const shown = columns * TEN + ones;
        const full = shown === tenths * TEN + cells;
        parts.push({ key: `board-${name}`, shape: 'board', x, y: top + side / 2, w: side, h: side, u, bold: 5 });
        parts.push({ key: `number-${name}`, shape: 'text', text: scene[name], size, tone: name === now ? 'main' : 'ink', x, y: top / 2, w: wide, h: size });
        parts.push(...range(columns).map((column) => ({ key: `column-${name}-${column}`, shape: 'cells', tone, u, x: left + (column + 0.5) * u, y: top + side / 2, w: u, h: side, enter: 'drop' })));
        parts.push(...range(ones).map((cell) => ({ key: `cell-${name}-${cell}`, shape: 'cells', tone, u, x: left + (tenths + 0.5) * u, y: top + (cell + 0.5) * u, w: u, h: u, enter: 'drop' })));

        if (shown > 0 && narrow) {
            parts.push({ key: `count-${name}`, shape: 'pill', tone: full ? 'sun' : 'tint', x, y: top + side + 12 + count / 2 - 4, w: 236, h: 58, word: ['hundred.cells', { count: shown }], size: 38 });
        } else if (shown > 0) {
            const aside = x + (index === 0 && names.length === 2 ? -1 : 1) * (side / 2 + 90);
            parts.push({ key: `count-${name}`, shape: 'pill', tone: full ? 'sun' : 'tint', x: aside, y: top + side / 2 - 30, w: 142, h: 96, text: String(shown), size: 72 });
            parts.push({ key: `word-${name}`, shape: 'text', tone: 'dim', x: aside, y: top + side / 2 + 50, w: 176, h: 44, word: 'hundred.cell', size: 44 });
        }
    });

    if (names.length === 2) {
        parts.push({ key: 'sign', shape: 'pill', x: width / 2, y: narrow ? top / 2 : top + side / 2, w: PILL * (narrow ? 0.92 : 1.2), h: PILL * (narrow ? 0.92 : 1.2), text: state.sign ?? '?', size: narrow ? 48 : 66, tone: state.sign === null ? 'asked' : 'blue' });
    }

    return {
        width,
        height,
        parts,
        choices: now === undefined && !done(scene, state) ? SIGNS.map((value) => ({ text: value, action: { type: 'sign', value } })) : [],
        buttons: now === undefined ? [] : ['0,1', '0,01'].map((text, place) => ({ text, action: { type: 'fill', place } })),
    };
}

export function told(scene, state, words) {
    const name = active(scene, state);

    if (name !== undefined) {
        return phrase(words, 'hundred.fill', { number: scene[name] });
    }

    return done(scene, state)
        ? phrase(words, 'hundred.done', { answer: scene.b === undefined ? scene.a : `${scene.a} ${state.sign} ${scene.b}` })
        : phrase(words, 'hundred.ask');
}
