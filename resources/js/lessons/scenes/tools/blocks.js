import { NARROW, WIDE, accept, ignore, lengthOf, numeral, phrase, range, refuse, sum } from '../support.js';

const PLACES = ['ones', 'tens', 'hundreds'];
const TEN = 10;
const SPACED = 1.24;
const SHOWN = 1.15;
const BREAK = 0.9;
const LABEL = 54;
const NAME = 36;
const BIG_NAME = 46;
const SIDE = 208;
const SIDE_LABEL = 44;
const SMALLEST = 13;

const digits = (value) => range(3).map((place) => Math.floor(value / TEN ** place) % TEN);
const adds = ({ sign }) => sign === '+';
const takes = ({ sign }) => sign === '−';
const result = ({ a, b = 0, sign }) => (sign === '−' ? a - b : a + b);
const columns = (scene) => Math.max(2, String(Math.max(scene.a, result(scene))).length);

export function start(scene) {
    return scene.sign === undefined ? { put: [0, 0, 0] } : { joined: [], passed: [], opened: [], taken: [] };
}

function addition(scene, state) {
    const [a, b] = [digits(scene.a), digits(scene.b)];
    const carried = range(3).map((place) => (state.passed.includes(place - 1) ? 1 : 0));
    const total = range(3).map((place) => a[place] + b[place] + carried[place]);
    const loose = range(3).map((place) => !state.joined.includes(place) && (b[place] > 0 || (carried[place] > 0 && a[place] > 0)));
    const full = range(3).map((place) => !loose[place] && total[place] >= TEN && !state.passed.includes(place));

    return { a, b, carried, total, loose, full, at: range(3).find((place) => loose[place] || full[place]) };
}

function subtraction(scene, state) {
    const [a, b] = [digits(scene.a), digits(scene.b)];
    const have = range(3).map((place) => a[place] - (state.opened.includes(place) ? 1 : 0) + (state.opened.includes(place + 1) ? TEN : 0));
    const at = range(3).find((place) => b[place] > 0 && !state.taken.includes(place));
    const opener = at === undefined || have[at] >= b[at] ? undefined : range(3).find((place) => place > at && have[place] > 0);

    return { a, b, have, at, opener };
}

export function done(scene, state) {
    if (adds(scene)) {
        return addition(scene, state).at === undefined;
    }

    return takes(scene) ? subtraction(scene, state).at === undefined : digits(scene.a).every((count, place) => count === state.put[place]);
}

export function next(scene, state) {
    if (done(scene, state)) {
        return null;
    }

    if (adds(scene)) {
        return { type: 'press', place: addition(scene, state).at };
    }

    if (takes(scene)) {
        const { at, opener } = subtraction(scene, state);

        return { type: 'press', place: opener ?? at };
    }

    return { type: 'press', place: [2, 1, 0].find((place) => state.put[place] < digits(scene.a)[place]) };
}

const placeOf = (place) => ({ '@place': `blocks.${PLACES[place]}` });

function put(scene, state, place) {
    const all = digits(scene.a)[place];

    if (state.put[place] === all) {
        return refuse(state, all === 0 ? 'blocks.empty' : 'blocks.enough', placeOf(place));
    }

    return accept({ put: state.put.map((count, index) => count + (index === place ? 1 : 0)) });
}

function add(scene, state, { place, zone }) {
    const now = addition(scene, state);

    if (zone !== undefined && zone !== (now.full[place] ? place + 1 : place)) {
        return ignore(state);
    }

    if (place !== now.at) {
        return now.loose[place] || place > now.at ? refuse(state, 'blocks.right_first', placeOf(now.at)) : refuse(state, 'blocks.enough', placeOf(place));
    }

    return accept(now.full[place] ? { ...state, passed: [...state.passed, place] } : { ...state, joined: [...state.joined, place] });
}

function take(scene, state, { place, zone }) {
    const { b, have, at, opener } = subtraction(scene, state);

    if (zone !== undefined && zone !== place - 1) {
        return ignore(state);
    }

    if (place === opener) {
        return accept({ ...state, opened: [...state.opened, place] });
    }

    if (place === at && opener !== undefined) {
        return refuse(state, 'blocks.few', { '@place': `blocks.${PLACES[place]}`, have: have[place], take: b[place] });
    }

    if (place !== at || zone !== undefined) {
        return state.taken.includes(place) ? refuse(state, 'blocks.enough', placeOf(place)) : refuse(state, 'blocks.right_first', placeOf(at));
    }

    return accept({ ...state, taken: [...state.taken, place] });
}

export function act(scene, state, action) {
    if (action.type !== 'press' || done(scene, state) || !(action.place < columns(scene))) {
        return ignore(state);
    }

    if (adds(scene)) {
        return add(scene, state, action);
    }

    return takes(scene) ? take(scene, state, action) : put(scene, state, action.place);
}

export function between(scene, before, after) {
    if (adds(scene)) {
        const passed = after.passed.find((place) => !before.passed.includes(place));

        return passed === undefined ? [] : [{ ...after, passing: passed }];
    }

    if (takes(scene)) {
        const opened = after.opened.find((place) => !before.opened.includes(place));

        return opened === undefined ? [] : [{ ...after, opening: opened }];
    }

    return [];
}

const pitchOf = (place) => (place === 2 ? SHOWN : SPACED);
const spread = (place, count) => (count === 0 ? 0 : place === 0 ? 1 : (count - 1) * pitchOf(place) + (place === 2 ? TEN : 1));
const towers = (count) => (count <= TEN ? 1 : 1 + SPACED + BREAK);

function heaps(scene, state, place) {
    if (!adds(scene)) {
        return null;
    }

    const { a, b, carried } = addition(scene, state);

    return [[carried[place], 'c'], [a[place], 'a'], [b[place], 'b']].filter(([count]) => count > 0);
}

function seatsOf(scene, state, place) {
    const key = (name) => `${PLACES[place]}-${name}`;
    const out = [];
    const line = (names, from, tone, { tight = false } = {}) => names.forEach((name, index) => {
        out.push({ key: key(name), at: place === 0 ? from : from + index * (tight ? 1 : pitchOf(place)), up: place === 0 ? index : 0, tone: typeof tone === 'function' ? tone(name) : tone });
    });

    if (adds(scene)) {
        const groups = heaps(scene, state, place);
        const names = groups.flatMap(([count, letter]) => range(count).map((index) => `${letter}${index}`));
        const tone = (name) => (name.startsWith('b') ? 'sun' : 'blue');
        const { loose, full } = addition(scene, state);

        if (loose[place]) {
            let from = 0;
            groups.forEach(([count, letter]) => {
                line(range(count).map((index) => `${letter}${index}`), from, tone);
                from += spread(place, count) + BREAK;
            });

            return out;
        }

        const gone = state.passed.includes(place);
        const kept = gone ? names.slice(TEN) : names;
        const from = state.passing === place ? (place === 0 ? 1 : TEN) + BREAK : 0;

        if (full[place]) {
            line(kept.slice(0, TEN), 0, tone, { tight: true });
            line(kept.slice(TEN), (place === 0 ? 1 : TEN) + BREAK, tone);
        } else {
            line(kept, from, tone);
        }

        return out;
    }

    if (takes(scene)) {
        const { a, b } = subtraction(scene, state);
        const lent = state.opened.includes(place) ? 1 : 0;
        const got = state.opened.includes(place + 1) && state.opening !== place + 1 ? TEN - (a[place] === 0 ? lent : 0) : 0;
        const borrows = borrowed(scene).includes(place + 1);
        const own = range(a[place] - lent).map((index) => `a${index}`);
        const tens = range(got).map((index) => `t${index}`);
        const order = [...own.slice().reverse(), ...tens.slice().reverse()];
        const gone = state.taken.includes(place) ? order.slice(0, b[place]) : [];
        const tone = (name) => (gone.includes(name) ? 'gone' : 'blue');
        line(tens, 0, tone, { tight: true });
        line(own, borrows ? (place === 0 ? 1 : TEN) + BREAK : 0, tone);

        return out;
    }

    line(range(state.put[place]).map((index) => `a${index}`), 0, 'blue');

    return out;
}

function borrowed(scene) {
    let state = start(scene);

    while (!done(scene, state)) {
        state = take(scene, state, next(scene, state)).state;
    }

    return state.opened;
}

function need(scene, place) {
    if (adds(scene)) {
        const carries = addition(scene, { joined: [0, 1, 2], passed: range(3).filter((lower) => {
            const [a, b] = [scene.a % TEN ** (lower + 1), scene.b % TEN ** (lower + 1)];

            return a + b >= TEN ** (lower + 1);
        }) });
        const groups = [carries.carried[place], carries.a[place], carries.b[place]].filter((count) => count > 0);
        const apart = sum(groups.map((count) => spread(place, count))) + BREAK * Math.max(0, groups.length - 1);
        const together = carries.total[place];
        const after = together >= TEN ? (place === 0 ? towers(together) : TEN + (together > TEN ? BREAK + spread(place, together - TEN) : 0)) : spread(place, together);

        return Math.max(apart, after, 1);
    }

    const own = digits(scene.a)[place];

    return takes(scene) && borrowed(scene).includes(place + 1) ? (place === 0 ? 1 : TEN) + (own > 0 ? BREAK + spread(place, own) : 0) : Math.max(1, spread(place, own));
}

function plan(scene, narrow) {
    const count = columns(scene);
    const widths = range(count).map((place) => need(scene, place));
    const stacked = narrow && count === 3;
    const width = narrow ? NARROW : WIDE;
    const room = width - 16;
    const inner = 44;
    const gap = 14;
    const least = 260;
    const fits = (u) => sum(widths.map((value) => Math.max(least, value * u + inner))) + gap * (count - 1) <= room;
    let u = narrow ? 26 : 34;

    if (stacked) {
        u = Math.min(16, (room - SIDE - 20) / Math.max(...widths));
    } else {
        while (!fits(u)) {
            u -= 0.5;
        }
    }

    const side = stacked && u >= SMALLEST;

    if (stacked && !side) {
        u = Math.min(14, (room - inner) / Math.max(...widths));
    }

    const body = u * (TEN + 1);
    const top = side ? 6 : stacked ? 62 : 74;
    const bottom = 80;

    if (stacked) {
        const high = top + body + (side ? 14 : 20);

        return {
            width,
            u,
            stacked,
            side,
            height: 16 + high * count + gap * (count - 1),
            cells: range(count).map((place) => ({ x: width / 2, y: 8 + high / 2 + (count - 1 - place) * (high + gap), w: room, h: high, floor: 8 + (count - 1 - place) * (high + gap) + top + body, left: 8 + (side ? SIDE : inner / 2 + 8) })),
        };
    }

    const wants = widths.map((value) => Math.max(least, value * u + inner));
    const spare = (room - gap * (count - 1) - sum(wants)) / count;
    const high = top + body + bottom;
    let right = width - 8;

    return {
        width,
        u,
        stacked,
        height: high + 16,
        cells: range(count).map((place) => {
            const w = wants[place] + spare;
            const x = right - w / 2;
            right -= w + gap;

            return { x, y: 8 + high / 2, w, h: high, floor: 8 + top + body, left: x - (widths[place] * u) / 2 };
        }),
    };
}

function labelOf(scene, state, place) {
    if (adds(scene)) {
        const { total, loose, full } = addition(scene, state);

        return loose[place] ? heaps(scene, state, place).map(([count]) => count).join(' + ') : String(full[place] || total[place] < TEN ? total[place] : total[place] - TEN);
    }

    if (takes(scene)) {
        const { b, have } = subtraction(scene, state);

        return b[place] === 0 ? String(have[place]) : state.taken.includes(place) ? String(have[place] - b[place]) : `${have[place]} − ${b[place]}`;
    }

    return String(state.put[place]);
}

const sizeOf = (place, u) => [place === 2 ? u * TEN : u, place === 0 ? u : u * TEN];

export function view(scene, state, narrow) {
    const { width, height, cells, u, stacked, side } = plan(scene, narrow);
    const labelSize = side ? SIDE_LABEL : LABEL;
    const over = done(scene, state);
    const now = adds(scene) ? addition(scene, state) : takes(scene) ? subtraction(scene, state) : null;
    const moving = state.passing !== undefined || state.opening !== undefined;
    const parts = [];
    const pieces = [];
    const spot = (place, { at, up }, kind = place) => {
        const [w, h] = sizeOf(kind, u);

        return { x: cells[place].left + at * u + w / 2, y: cells[place].floor - h / 2 - up * u, w, h };
    };

    [...cells.keys()].reverse().forEach((place) => {
        const cell = cells[place];
        const label = labelOf(scene, state, place);
        const open = !over && !moving && (now === null || place >= now.at);
        const seats = seatsOf(scene, state, place);
        const lit = open && !takes(scene) && (now === null || now.at === place);
        parts.push({
            key: `column-${place}`,
            shape: 'ground',
            tone: open ? 'ready' : 'column',
            x: cell.x,
            y: cell.y,
            w: cell.w,
            h: cell.h,
            zone: { zone: place },
            ...(open ? { press: { type: 'press', place }, name: ['blocks.column', placeOf(place)] } : {}),
        });
        parts.push({ key: `name-${place}`, shape: 'text', word: `blocks.${PLACES[place]}`, size: stacked ? NAME : BIG_NAME, tone: 'dim', weight: 600, align: stacked ? 'start' : undefined, x: stacked ? cell.x - cell.w / 2 + 106 : cell.x, y: cell.y - cell.h / 2 + (stacked ? 36 : 42), w: stacked ? 180 : 240, h: stacked ? NAME : BIG_NAME });
        parts.push({ key: `label-${place}`, shape: 'text', text: label, size: labelSize, tone: 'ink', x: side ? 26 + lengthOf(label, labelSize) / 2 : stacked ? cell.x + cell.w / 2 - lengthOf(label, LABEL) / 2 - 24 : cell.x, y: side ? cell.y + cell.h / 2 - 48 : stacked ? cell.y - cell.h / 2 + 38 : cell.y + cell.h / 2 - 40, w: lengthOf(label, labelSize), h: labelSize });

        if (adds(scene) && lit && now.full[place]) {
            const w = place === 0 ? u : u * TEN;
            pieces.push({ key: `ten-${place}`, shape: 'ground', tone: 'ten', x: cell.left + w / 2 + u * 0.13, y: cell.floor - u * 5.1, w: w + u * 0.9, h: u * 10.9, grab: { type: 'press', place }, along: seats.slice(0, TEN).map(({ key }) => key), press: { type: 'press', place }, aside: true });
        }

        seats.forEach((seat) => {
            const own = {};

            if (open && adds(scene) && now.loose[place] && now.at === place && seat.key.includes('-b')) {
                Object.assign(own, { press: { type: 'press', place }, aside: true, grab: { type: 'press', place }, along: seats.filter(({ key }) => key.includes('-b')).map(({ key }) => key) });
            }

            if (open && takes(scene) && now.opener === place && seat === seats.filter(({ tone }) => tone !== 'gone').at(-1)) {
                Object.assign(own, { press: { type: 'press', place }, aside: true, grab: { type: 'press', place } });
            }

            pieces.push({ key: seat.key, shape: 'solid', u, tone: seat.tone, ...spot(place, seat), enter: scene.sign === undefined ? 'drop' : 'now', ...own });
        });
    });

    if (state.passing !== undefined) {
        const place = state.passing;
        Object.assign(pieces.find(({ key }) => key === `${PLACES[place + 1]}-c0`), spot(place, { at: 0, up: 0 }, place + 1), { swell: true });
    }

    if (state.opening !== undefined) {
        const place = state.opening;
        const own = digits(scene.a)[place];
        const before = pieces.filter(({ key }) => PLACES.slice(place).some((name) => key.startsWith(name))).length;
        pieces.splice(before, 0, { key: `${PLACES[place]}-${own > 0 ? `a${own - 1}` : `t${TEN - 1}`}`, shape: 'solid', u, tone: 'blue', ...spot(place - 1, { at: 0, up: 0 }, place), enter: 'now' });
    }

    return { width, height, parts: [...parts, ...pieces], choices: [], buttons: [] };
}

export function told(scene, state, words) {
    if (done(scene, state)) {
        return phrase(words, 'blocks.done', { number: numeral(result(scene)) });
    }

    if (adds(scene)) {
        const { at, full } = addition(scene, state);

        return full[at]
            ? phrase(words, 'blocks.pass', { place: phrase(words, `blocks.${PLACES[at]}`), next: phrase(words, `blocks.${PLACES[at + 1]}`) })
            : phrase(words, 'blocks.join', { place: phrase(words, `blocks.${PLACES[at]}`) });
    }

    if (takes(scene)) {
        const { b, have, at, opener } = subtraction(scene, state);
        const place = phrase(words, `blocks.${PLACES[opener ?? at]}`);

        return opener === undefined
            ? phrase(words, 'blocks.take', { place, count: b[at] })
            : phrase(words, 'blocks.open', { place, have: have[at], take: b[at] });
    }

    const { place } = next(scene, state);

    return phrase(words, 'blocks.put', { number: numeral(scene.a), place: phrase(words, `blocks.${PLACES[place]}`), count: digits(scene.a)[place] - state.put[place] });
}
