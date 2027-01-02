import { shown } from '../notation.js';
import { NARROW, WIDE, accept, ignore, lengthOf, numeral, phrase, range, refuse, sum } from '../support.js';

const NAMES = ['thousand', 'hundred', 'ten', 'one'];
const WORTH = ['thousands', 'hundreds', 'tens', 'ones'];
const COUNT = NAMES.length;

const unitsOf = ({ units }, words) => units.split(' ').map((unit) => shown(unit, words));
const wholeOf = ({ big, small }) => big * 1000 + small;
const figures = (scene) => [...String(wholeOf(scene))].map(Number);
const place = (index) => ({ '@place': `places.${WORTH[index]}` });

export const start = () => ({ put: 0 });

export const done = (scene, { put }) => put === COUNT;

export const next = (scene, state) => (done(scene, state) ? null : { type: 'figure', value: figures(scene)[state.put] });

export function act(scene, state, { type, value }) {
    if (type !== 'figure' || done(scene, state)) {
        return ignore(state);
    }

    const all = figures(scene);
    const { put } = state;
    const [large, little] = unitsOf(scene);

    if (value === all[put]) {
        return accept({ put: put + 1 });
    }

    if (put === 0) {
        return refuse(state, 'places.look_big', { big: scene.big, large, little });
    }

    const later = range(COUNT - put - 1, put + 1).find((index) => all[index] > 0);

    if (all[put] === 0 && later !== undefined && all[later] === value) {
        return refuse(state, 'places.early', { ...place(put), '@own': `places.${WORTH[later]}`, small: scene.small, little, value });
    }

    return refuse(state, all[put] === 0 ? 'places.none' : 'places.look', { ...place(put), small: scene.small, little });
}

function amount(scene, state, { width, size, high, y }, words) {
    const [large, little] = unitsOf(scene, words);
    const whole = numeral(wholeOf(scene));
    const chip = (text) => lengthOf(text, size) + 40;
    const items = [
        { key: 'big', text: `${scene.big} ${large}`, tone: 'blue', w: chip(`${scene.big} ${large}`) },
        ...(scene.small > 0 ? [{ key: 'small', text: `${scene.small} ${little}`, tone: 'sun', w: chip(`${scene.small} ${little}`) }] : []),
        { key: 'equals', text: '=', w: size },
        { key: 'whole', text: done(scene, state) ? `${whole} ${little}` : `? ${little}`, w: lengthOf(`${whole} ${little}`, size) + 24, tone: done(scene, state) ? undefined : 'asked' },
    ];
    const air = 12;
    let x = (width - sum(items.map(({ w }) => w)) - air * (items.length - 1)) / 2;

    return items.map(({ key, text, tone, w }) => {
        const part = { key, text, size, x: x + w / 2, y, w, h: high };
        x += w + air;

        return tone === undefined ? { ...part, shape: 'text', h: size, tone: key === 'whole' ? 'main' : 'ink' } : { ...part, shape: 'pill', tone };
    });
}

export function view(scene, state, narrow, words) {
    const width = narrow ? NARROW : WIDE;
    const line = narrow ? { size: 44, high: 70, y: 43 } : { size: 60, high: 84, y: 50 };
    const column = narrow ? 138 : 200;
    const gap = narrow ? 8 : 14;
    const top = line.y + line.high / 2 + (narrow ? 20 : 18);
    const band = narrow ? 54 : 62;
    const high = narrow ? 210 : 230;
    const x = (index) => width / 2 + (index - (COUNT - 1) / 2) * (column + gap);
    const tile = top + band + 8 + 60 + (high - 72) / 2;
    const [large, little] = unitsOf(scene, words);
    const over = done(scene, state);
    const parts = [
        ...amount(scene, state, { width, ...line }, words),
        { key: 'band-big', shape: 'bar', tone: 'blue', text: large, size: narrow ? 40 : 46, x: x(0), y: top + band / 2, w: column, h: band },
        { key: 'band-small', shape: 'bar', tone: 'sun', text: little, size: narrow ? 40 : 46, x: x(2), y: top + band / 2, w: column * 3 + gap * 2, h: band },
    ];

    range(COUNT).forEach((index) => {
        const lit = !over && index === state.put;
        const size = { w: column - (narrow ? 34 : 64), h: high - 84 };
        parts.push(
            { key: `column-${index}`, shape: 'ground', tone: lit ? 'ready' : 'column', x: x(index), y: top + band + 8 + high / 2, w: column, h: high },
            { key: `name-${index}`, shape: 'text', word: `places.${NAMES[index]}`, size: narrow ? 38 : 46, weight: 600, tone: lit ? 'main' : 'dim', x: x(index), y: top + band + 8 + 34, w: column - 12, h: narrow ? 38 : 46 },
        );

        if (index < state.put) {
            parts.push({ key: `figure-${index}`, shape: 'bar', tone: index === 0 ? 'blue' : 'sun', text: String(figures(scene)[index]), size: narrow ? 92 : 104, x: x(index), y: tile, ...size, enter: 'drop' });
        } else if (lit) {
            parts.push({ key: `asked-${index}`, shape: 'bar', tone: 'asked', text: '?', size: narrow ? 76 : 88, x: x(index), y: tile, ...size });
        }
    });

    return { width, height: top + band + 8 + high + 8, parts, choices: over ? [] : range(10).map((value) => ({ text: String(value), action: { type: 'figure', value } })), buttons: [] };
}

export function told(scene, state, words) {
    const [large, little] = unitsOf(scene);

    if (done(scene, state)) {
        return phrase(words, 'places.done', { amount: `${scene.big} ${large}${scene.small > 0 ? ` ${scene.small} ${little}` : ''}`, whole: `${numeral(wholeOf(scene))} ${little}` });
    }

    return state.put === 0
        ? phrase(words, 'places.ask_big', { big: scene.big, large, little })
        : phrase(words, 'places.ask', { ...place(state.put), small: scene.small, little });
}
