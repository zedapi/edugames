import { NARROW, WIDE, accept, ignore, lengthOf, phrase, range, refuse } from '../support.js';

const TEN = 10;
const TAG = 56;
const TAG_SIZE = 42;
const DROP = 11;

const adds = ({ sign }) => sign === '+';
const takes = ({ sign }) => sign === '−';
const most = ({ a, b = 0, sign }) => (sign === '+' ? a + b : a);
const wanted = ({ a, b }) => b ?? a;
const fromOnes = ({ a, way = 'parts' }) => a > TEN && way === 'parts';
const fromTen = ({ a, way }) => a > TEN && way === 'ten';
const left = ({ a }, { moved }) => range(a).filter((cell) => !moved.includes(cell));
const waiting = (scene, { moved }) => range(wanted(scene)).filter((order) => !moved.includes(order));

export const start = () => ({ moved: [] });

export const done = (scene, { moved }) => moved.length === wanted(scene);

export function next(scene, state) {
    if (done(scene, state)) {
        return null;
    }

    if (!takes(scene)) {
        return { type: 'put', which: waiting(scene, state)[0] };
    }

    const cells = left(scene, state);

    return { type: 'take', which: (fromTen(scene) ? cells.filter((cell) => cell < TEN) : cells).at(-1) };
}

export function act(scene, state, { type, which }) {
    if (done(scene, state)) {
        return ignore(state);
    }

    if (type === 'put' && !takes(scene)) {
        const order = which ?? waiting(scene, state)[0];

        return waiting(scene, state).includes(order) ? accept({ moved: [...state.moved, order] }) : ignore(state);
    }

    if (type !== 'take' || !takes(scene) || !left(scene, state).includes(which)) {
        return ignore(state);
    }

    if (fromOnes(scene) && which < TEN && left(scene, state).some((cell) => cell >= TEN)) {
        return refuse(state, 'frame.ones_first');
    }

    if (fromTen(scene) && which >= TEN) {
        return refuse(state, 'frame.ten_only');
    }

    return accept({ moved: [...state.moved, which] });
}

function plan(scene, narrow) {
    const width = narrow ? NARROW : WIDE;
    const trays = most(scene) > TEN ? 2 : 1;
    const cell = narrow ? 108 : trays === 2 ? 106 : 132;
    const size = [cell * 5 + 28, cell * 2 + 30 + DROP * 2];
    const count = scene.b ?? 1;
    const above = narrow && !takes(scene);
    const top = TAG / 2 + 6 + (above ? 128 : 0);
    const gap = 40;
    const places = range(trays).map((index) => (narrow
        ? [width / 2, top + size[1] / 2 + index * (size[1] + gap)]
        : [width / 2 + (index - (trays - 1) / 2) * (size[0] + gap), top + size[1] / 2]));
    const bottom = places.at(-1)[1] + size[1] / 2;
    const pitch = narrow ? Math.min(112, (width - 44) / count) : 108;
    const shelf = { w: narrow ? width - 16 : Math.max(320, count * pitch + 36), h: narrow ? 112 : 120, y: above ? 62 : bottom + 26 + (narrow ? 56 : 60) };

    return { width, cell, size, places, pitch, shelf, height: (above ? bottom + DROP : shelf.y + shelf.h / 2) + 8 };
}

const cellPlace = ({ places, cell }, index) => {
    const [x, y] = places[Math.floor(index / TEN)];
    const inTray = index % TEN;

    return { x: x + ((inTray % 5) - 2) * cell, y: y + DROP + (Math.floor(inTray / 5) - 0.5) * cell };
};

function tagText(scene, state, index) {
    const inTray = (cells) => cells.filter((cell) => Math.floor(cell / TEN) === index).length;

    if (takes(scene)) {
        return String(inTray(left(scene, state)));
    }

    const first = adds(scene) ? inTray(range(scene.a)) : 0;
    const second = inTray(range(state.moved.length, adds(scene) ? scene.a : 0));

    return first > 0 && second > 0 && first + second < TEN ? `${first} + ${second}` : String(first + second);
}

export function view(scene, state, narrow) {
    const at = plan(scene, narrow);
    const over = done(scene, state);
    const shelf = { x: at.width / 2, ...at.shelf };
    const seat = (order) => ({ x: at.width / 2 + (order - ((scene.b ?? 1) - 1) / 2) * at.pitch, y: shelf.y });
    const big = at.cell * 0.82;
    const small = Math.min(90, at.pitch * 0.88);
    const roomy = at.pitch >= 100;
    const go = next(scene, state);
    const parts = at.places.map(([x, y], index) => {
        const text = tagText(scene, state, index);

        return [
            { key: `tray-${index}`, shape: 'tray', x, y, w: at.size[0], h: at.size[1], cell: at.cell, drop: DROP, full: text === String(TEN), ...(takes(scene) ? {} : { zone: {}, ...(over ? {} : { press: { type: 'put' }, aside: true }) }) },
            { key: `tag-${index}`, shape: 'pill', x, y: y - at.size[1] / 2 + 2, w: Math.max(84, lengthOf(text, TAG_SIZE) + 48), h: TAG, text, size: TAG_SIZE, tone: 'blue' },
        ];
    }).flat();

    parts.push({ key: 'shelf', shape: 'ground', tone: 'shelf', ...shelf, ...(takes(scene) ? { zone: {} } : {}) });

    if (takes(scene)) {
        parts.push(...range(scene.b).map((order) => ({ key: `seat-${order}`, shape: 'counter', tone: 'seat', ...seat(order), w: small, h: small })));
        range(scene.a).forEach((cell) => {
            const order = state.moved.indexOf(cell);
            parts.push(order === -1
                ? { key: `dot-${cell}`, shape: 'counter', tone: 'blue', ...cellPlace(at, cell), w: big, h: big, ground: [at.cell, at.cell], ...(over ? {} : { press: { type: 'take', which: cell }, grab: { type: 'take', which: cell }, aside: cell !== go.which, name: ['frame.take_one'] }) }
                : { key: `dot-${cell}`, shape: 'counter', tone: 'gone', ...seat(order), w: small, h: small });
        });

        return { width: at.width, height: at.height, parts, choices: [], buttons: [] };
    }

    const held = adds(scene) ? scene.a : 0;
    const counter = (order, place, size) => ({ key: `new-${order}`, shape: 'counter', tone: adds(scene) ? 'sun' : 'blue', ...place, w: size, h: size });
    parts.push(...range(held).map((cell) => ({ key: `dot-${cell}`, shape: 'counter', tone: 'blue', ...cellPlace(at, cell), w: big, h: big })));

    if (adds(scene)) {
        parts.push(...range(scene.b).map((order) => ({ key: `seat-${order}`, shape: 'counter', tone: 'seat', ...seat(order), w: small, h: small })));
    } else if (!over) {
        parts.push(...[-26, 0, 26].map((shift, index) => ({ key: `store-${index}`, shape: 'counter', tone: 'blue', x: shelf.x + shift, y: shelf.y, w: 84, h: 84 })));
    }

    const visible = adds(scene) ? range(scene.b) : state.moved;
    const loose = [];
    visible.forEach((order) => {
        const index = state.moved.indexOf(order);
        const own = index === -1 && roomy ? { press: { type: 'put', which: order }, grab: { type: 'put', which: order }, aside: true, ground: [at.pitch, at.pitch] } : {};
        loose.push({ ...(index === -1 ? counter(order, seat(order), small) : counter(order, cellPlace(at, held + index), big)), ...own, from: adds(scene) ? undefined : { x: shelf.x, y: shelf.y } });
    });

    if (!over) {
        const lead = adds(scene) ? `new-${go.which}` : 'store-1';
        parts.push({ key: 'hand', shape: 'pad', ...shelf, press: { type: 'put' }, grab: { type: 'put' }, along: [lead], name: ['frame.put_one'] });
    }

    parts.push(...loose);

    return { width: at.width, height: at.height, parts, choices: [], buttons: [] };
}

export function told(scene, state, words) {
    const count = wanted(scene) - state.moved.length;

    if (takes(scene)) {
        const ones = left(scene, state).filter((cell) => cell >= TEN).length;

        if (count === 0) {
            return phrase(words, 'frame.left', { count: scene.a - scene.b });
        }

        if (fromOnes(scene)) {
            return ones > 0 && count > ones
                ? phrase(words, 'frame.take_ones', { count: ones })
                : phrase(words, ones > 0 ? 'frame.take' : 'frame.take_rest', { count });
        }

        return phrase(words, fromTen(scene) ? 'frame.take_ten' : 'frame.take', { count });
    }

    if (count === 0) {
        return phrase(words, 'frame.total', { count: most(scene) });
    }

    if (!adds(scene)) {
        return phrase(words, 'frame.count', { all: scene.a, now: state.moved.length });
    }

    const lying = scene.a + state.moved.length;

    if (most(scene) > TEN && scene.a < TEN) {
        return lying < TEN ? phrase(words, 'frame.to_ten', { count: TEN - lying }) : phrase(words, 'frame.after_ten', { count });
    }

    return phrase(words, 'frame.add', { count });
}
