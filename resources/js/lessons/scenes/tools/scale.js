import { NARROW, WIDE, accept, ignore, lengthOf, phrase, range, refuse, sum } from '../support.js';

const TONES = ['blue', 'sun', 'sky'];
const SIDES = ['left', 'right'];
const SIGNS = ['<', '=', '>'];
const MOST_TILT = 12;
const DEGREES = 2;
const DEPTH = 0.26;
const PAN = { high: 50, rim: 18 };
const BEAM = 24;

const numbers = (list) => list.filter((value) => value !== 'x');
const sideOf = ({ left, right }) => (left.includes('x') ? 'left' : right.includes('x') ? 'right' : null);
const otherOf = (side) => (side === 'left' ? 'right' : 'left');
const wanted = (scene) => {
    const side = sideOf(scene);

    return side === null ? 0 : sum(scene[otherOf(side)]) - sum(numbers(scene[side]));
};
const weight = (scene, side, put) => sum(numbers(scene[side])) + (sideOf(scene) === side ? put : 0);
const signOf = (scene, put) => SIGNS[1 + Math.sign(weight(scene, 'left', put) - weight(scene, 'right', put))];
const written = (scene, side, put) => scene[side].map((value) => (value === 'x' ? put || '?' : value)).join(' + ');

export const start = (scene) => (sideOf(scene) === null ? { sign: null } : { put: 0 });

export const done = (scene, state) => (sideOf(scene) === null ? state.sign !== null : state.put === wanted(scene));

export function next(scene, state) {
    if (done(scene, state)) {
        return null;
    }

    return sideOf(scene) === null ? { type: 'sign', value: signOf(scene, 0) } : { type: 'put', side: sideOf(scene) };
}

export function act(scene, state, { type, side, value }) {
    if (done(scene, state)) {
        return ignore(state);
    }

    if (type === 'sign' && sideOf(scene) === null) {
        const right = signOf(scene, 0);

        return value === right ? accept({ sign: right }) : refuse(state, { '<': 'scale.right_down', '=': 'scale.level', '>': 'scale.left_down' }[right]);
    }

    if (type !== 'put' || sideOf(scene) === null) {
        return ignore(state);
    }

    return (side ?? sideOf(scene)) === sideOf(scene) ? accept({ put: state.put + 1 }) : refuse(state, `scale.${side}_heavy`);
}

export function between(scene, before, after) {
    return after.put > before.put ? [{ ...after, tilted: before.put }] : [];
}

const countOf = (scene, value) => (value === 'x' ? wanted(scene) : value);

function plan(scene, narrow) {
    const width = narrow ? NARROW : WIDE;
    const tall = narrow ? 4 : 3;
    const gap = narrow ? 12 : 18;
    const half = narrow ? 149 : 296;
    const panWide = narrow ? 282 : 420;
    const columns = SIDES.map((side) => scene[side].map((value) => Math.ceil(countOf(scene, value) / tall)));
    const most = Math.max(...columns.map(sum));
    const u = Math.min(narrow ? 40 : 46, (panWide - 30 - gap * 2) / most);
    const drop = half * Math.sin((MOST_TILT * Math.PI) / 180);
    const pivot = 8 + u * (tall + DEPTH) + PAN.high + drop;
    const foot = pivot + drop + (narrow ? 42 : 48);
    const chip = narrow ? { size: 44, h: 64, least: 56, air: 20, sign: 38 } : { size: 54, h: 74, least: 74, air: 28, sign: 56 };
    const store = sideOf(scene) === null ? null : narrow ? { w: 260, h: 108, x: width / 2, y: foot + 14 + chip.h + 12 + 54 } : { w: 216, h: 108, x: sideOf(scene) === 'left' ? 120 : width - 120, y: foot + 8 + 54 };
    const line = narrow ? foot + 14 + chip.h / 2 : foot + 8 + 54;

    return { width, half, panWide, columns, u, tall, gap, pivot, foot, chip, store, line, drop, height: (narrow ? (store ? store.y + 54 : line + chip.h / 2) : line + 54) + 8 };
}

function chips(scene, state, { chip, store, width, line }) {
    const put = state.put ?? 0;
    const over = done(scene, state);
    const wide = (value) => lengthOf(value === 'x' ? wanted(scene) : value, chip.size) + chip.air;
    const items = SIDES.flatMap((side, index) => [
        ...(index === 1 ? [{ key: 'sign', text: sideOf(scene) === null ? state.sign ?? '?' : put === 0 ? '=' : signOf(scene, put), w: chip.sign * (sideOf(scene) === null ? 1.6 : 1.3), asked: sideOf(scene) === null && !over }] : []),
        ...scene[side].flatMap((value, order) => [
            ...(order > 0 ? [{ key: `plus-${side}-${order}`, text: '+', w: chip.sign }] : []),
            { key: `chip-${side}-${order}`, text: value === 'x' ? String(put || '?') : String(value), w: Math.max(chip.least, wide(value)), tone: value === 'x' && put === 0 ? 'asked' : TONES[order] },
        ]),
    ]);
    const long = sum(items.map(({ w }) => w));
    const room = store && width === WIDE ? width - store.w - 32 : width;
    let x = (store && width === WIDE && sideOf(scene) === 'left' ? width - room : 0) + (room - long) / 2;

    return items.map(({ key, text, w, tone, asked }) => {
        x += w;
        const place = { key, text, size: chip.size, x: x - w / 2, y: line, w: w - (asked ? 16 : 4), h: chip.h };

        return tone === undefined && !asked ? { ...place, shape: 'text', h: chip.size, tone: key === 'sign' ? 'main' : 'ink' } : { ...place, shape: 'bar', tone: tone ?? 'asked' };
    });
}

export function view(scene, state, narrow) {
    const at = plan(scene, narrow);
    const { width, half, panWide, columns, u, tall, gap, pivot, foot, drop, store } = at;
    const put = state.put ?? 0;
    const weighed = state.tilted ?? put;
    const lean = Math.max(-MOST_TILT, Math.min(MOST_TILT, (weight(scene, 'right', weighed) - weight(scene, 'left', weighed)) * DEGREES));
    const angle = (lean * Math.PI) / 180;
    const open = sideOf(scene) !== null && !done(scene, state);
    const pans = SIDES.map((side, index) => {
        const way = index === 0 ? -1 : 1;

        return { side, x: width / 2 + way * half * Math.cos(angle), y: pivot + way * half * Math.sin(angle) - PAN.high / 2 };
    });
    const parts = [
        { key: 'stand', shape: 'stand', x: width / 2, y: (pivot + foot) / 2, w: narrow ? 150 : 220, h: foot - pivot },
        { key: 'beam', shape: 'beam', x: width / 2, y: pivot, w: half * 2, h: BEAM, needle: (foot - pivot) * 0.56, turn: lean, joined: true },
        ...pans.map(({ side, x, y }) => ({ key: `pan-${side}`, shape: 'pan', x, y, w: panWide, h: PAN.high, rim: PAN.rim, joined: true })),
    ];

    if (store) {
        parts.push({ key: 'store', shape: 'ground', tone: open ? 'ready' : 'shelf', x: store.x, y: store.y, w: store.w, h: store.h });
    }

    pans.forEach(({ side, x, y }, index) => {
        const cubes = sum(columns[index]);
        let left = x - (cubes * u + gap * (columns[index].length - 1)) / 2;
        scene[side].forEach((value, order) => {
            const count = value === 'x' ? put : value;
            range(count).forEach((which) => {
                parts.push({
                    key: `cube-${side}-${order}-${which}`,
                    shape: 'solid',
                    u,
                    tone: TONES[order],
                    x: left + (Math.floor(which / tall) + 0.5) * u,
                    y: y - PAN.high / 2 - ((which % tall) + 0.5) * u,
                    w: u,
                    h: u,
                    joined: true,
                    ...(value === 'x' ? { from: { x: store.x, y: store.y } } : {}),
                });
            });
            left += columns[index][order] * u + gap;
        });
    });

    if (open) {
        const tone = TONES[scene[sideOf(scene)].indexOf('x')];
        const high = pivot + drop - 8;
        parts.push(...SIDES.map((side, index) => ({ key: `side-${side}`, shape: 'pad', x: width / 2 + (index === 0 ? -1 : 1) * half, y: 4 + high / 2, w: panWide, h: high, zone: { side }, press: { type: 'put', side }, name: [`scale.${side}`] })));
        parts.push(...[-1, 0, 1].map((place) => ({ key: `spare-${place}`, shape: 'solid', u: 44, tone, x: store.x - 6 + place * 60, y: store.y + 5, w: 44, h: 44 })));
        parts.push({ key: 'hand', shape: 'pad', x: store.x, y: store.y, w: store.w, h: store.h, press: { type: 'put' }, grab: { type: 'put' }, along: ['spare-0'], name: ['scale.put_one'] });
    }

    parts.push(...chips(scene, state, at));

    return { width, height: at.height, parts, choices: sideOf(scene) === null && !done(scene, state) ? SIGNS.map((value) => ({ text: value, action: { type: 'sign', value } })) : [], buttons: [] };
}

export function told(scene, state, words) {
    const side = sideOf(scene);

    if (done(scene, state)) {
        const put = state.put ?? 0;

        return phrase(words, signOf(scene, put) === '=' ? 'scale.done' : 'scale.sign', { calc: `${written(scene, 'left', put)} ${signOf(scene, put)} ${written(scene, 'right', put)}` });
    }

    if (side === null) {
        return phrase(words, 'scale.ask');
    }

    return phrase(words, `scale.add_${side}`);
}
