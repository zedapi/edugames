import { fractionHeight } from '../fraction.js';
import { shown } from '../notation.js';
import { NARROW, WIDE, accept, choicesOf, ignore, lengthOf, mixed, phrase, range, refuse, sum } from '../support.js';

const SIGNS = ['<', '=', '>'];
const AIR = 12;
const PILL = 76;
const PAIR = 204;
const TURN = Math.PI * 2;

const fraction = (top, bottom) => `${top}/${bottom}`;
const deals = ({ of }) => of !== undefined;
const asks = (scene) => scene.ask !== 'shade' || deals(scene);
const each = ({ of, rows }) => of / rows[0].n;
const removes = ({ ask }) => ask === 'take';
const signOf = (first, second) => SIGNS[Math.sign(first.k * second.n - second.k * first.n) + 1];
const topOf = ({ rows: [{ k, more = 0, less = 0 }] }) => k + more - less;

export const start = ({ rows }) => ({ dealt: 0, blue: rows.map(() => []), second: [], answer: null });

const dealing = (scene, state) => deals(scene) && state.dealt < each(scene);
const left = ({ rows, ask }, state, row) => {
    const { k, more = 0, less = 0 } = rows[row];

    return ask === 'take' ? less - state.second.length : k - state.blue[row].length + more - state.second.length;
};
const waiting = (scene, state) => scene.rows.findIndex((_, row) => left(scene, state, row) > 0);

function open(scene, state, row) {
    const { n, k } = scene.rows[row];

    return removes(scene)
        ? range(k).filter((piece) => !state.second.includes(piece)).reverse()
        : range(n).filter((piece) => !state.blue[row].includes(piece) && (row > 0 || !state.second.includes(piece)));
}

function rightOf(scene) {
    const { rows, ask, of } = scene;

    if (ask === 'compare') {
        return signOf(...rows);
    }

    return deals(scene) ? (of / rows[0].n) * rows[0].k : fraction(topOf(scene), rows[0].n);
}

export const done = (scene, state) => !dealing(scene, state) && waiting(scene, state) === -1 && (!asks(scene) || state.answer !== null);

export function next(scene, state) {
    if (done(scene, state)) {
        return null;
    }

    if (dealing(scene, state)) {
        return { type: 'deal' };
    }

    const row = waiting(scene, state);

    return row === -1 ? { type: 'answer', value: rightOf(scene) } : { type: 'piece', row, piece: open(scene, state, row)[0] };
}

function press(scene, state, { row, piece = open(scene, state, row)[0] }) {
    if (!open(scene, state, row).includes(piece)) {
        return ignore(state);
    }

    if (left(scene, state, row) === 0) {
        const { k, more = 0, less } = scene.rows[row];

        return refuse(state, removes(scene) ? 'parts.enough_taken' : 'parts.enough', { count: less ?? k + more });
    }

    if (removes(scene) || state.blue[row].length === scene.rows[row].k) {
        return accept({ ...state, second: [...state.second, piece] });
    }

    return accept({ ...state, blue: state.blue.map((pieces, index) => (index === row ? [...pieces, piece] : pieces)) });
}

function reasonOf(scene, value) {
    const { rows, ask, of } = scene;
    const { n } = rows[0];

    if (ask === 'compare') {
        return [value === SIGNS[Math.sign(rows[0].n - rows[1].n) + 1] && value !== '=' ? 'parts.more_pieces' : 'parts.look'];
    }

    if (deals(scene)) {
        return [value === n ? 'parts.not_pieces' : value === of - n ? 'parts.not_minus' : 'parts.count_things', { count: n }];
    }

    if (value.endsWith(`/${n * 2}`)) {
        return ['parts.bottom_added', { count: n }];
    }

    return [value.includes('/') ? 'parts.count' : 'parts.bottom_lost', { count: n }];
}

export function act(scene, state, action) {
    if (done(scene, state)) {
        return ignore(state);
    }

    if (dealing(scene, state)) {
        return action.type === 'deal' ? accept({ ...state, dealt: state.dealt + 1 }) : ignore(state);
    }

    if (action.type === 'piece' && scene.rows[action.row] !== undefined) {
        return press(scene, state, action);
    }

    if (action.type !== 'answer' || !asks(scene) || waiting(scene, state) !== -1) {
        return ignore(state);
    }

    return action.value === rightOf(scene) ? accept({ ...state, answer: action.value }) : refuse(state, ...reasonOf(scene, action.value));
}

function offered(scene) {
    const { rows, ask, of } = scene;
    const [{ n, k, less }] = rows;
    const right = rightOf(scene);

    if (ask === 'compare') {
        return SIGNS;
    }

    if (deals(scene)) {
        return choicesOf(right, [of - n, n], `${of}:${n}:${k}`, { allowed: (value) => value > 0 });
    }

    const top = topOf(scene);
    const near = [...(removes(scene) ? [less] : []), top + 1, top - 1, top + 2].filter((value) => value !== top && value >= 0 && value <= n).map((value) => fraction(value, n));
    const wrong = removes(scene) ? (top === 0 ? near : [String(top), ...near]) : [fraction(top, n * 2), ...near];

    return mixed([right, ...[...new Set(wrong)].slice(0, 2)], `${ask}${n}${k}${top}`);
}

const shareText = ({ of, rows: [{ n, k }] }) => `${of} : ${n}${k > 1 ? ` · ${k}` : ''}`;

function plan(scene, narrow) {
    const { rows, shape, ask } = scene;
    const width = narrow ? NARROW : WIDE;
    const many = rows.length;
    const size = narrow ? 46 : 60;
    const labelled = ['shade', 'compare'].includes(ask);
    const summed = ['add', 'take'].includes(ask);
    const label = fractionHeight(size);
    const few = shape === 'circle' ? 9 : 16;
    const roomy = !narrow && scene.of <= few;
    const pitch = narrow ? 48 : roomy ? 62 : 50;
    const across = Math.min(scene.of ?? 0, narrow ? 10 : roomy ? few : shape === 'circle' ? 11 : 19);
    const lines = deals(scene) ? Math.ceil(scene.of / across) : 0;
    const heap = { w: across * pitch, h: Math.max(lines * pitch, deals(scene) ? 104 : 0) };
    const total = narrow ? 84 : 110;
    const shelf = { w: heap.w + total + 24, h: heap.h + 20 };
    const figures = [];
    const labels = [];
    const at = { width, size, pitch, across, total, labelled, thing: narrow ? 48 : 58 };

    if (shape === 'circle' && many === 2 && !narrow) {
        const y = AIR + PAIR;
        rows.forEach((_, index) => {
            const side = index * 2 - 1;
            figures.push({ x: width / 2 + side * (PAIR + 70), y, w: PAIR * 2, h: PAIR * 2, r: PAIR });
            labels.push({ x: width / 2 + side * (PAIR * 2 + 130), y });
        });

        return { ...at, figures, labels, shelf, foot: { x: width / 2, y }, sign: { x: width / 2, y }, height: (AIR + PAIR) * 2 };
    }

    if (shape === 'circle') {
        const r = many === 1 ? (narrow ? 186 : 182) : narrow ? [138, 94][many - 2] : 146;
        const beside = !narrow && many === 1 && (summed || deals(scene) || labelled);
        const top = AIR + (narrow && deals(scene) ? shelf.h + 20 : 0);
        const centres = beside ? [deals(scene) ? 230 : 330] : range(many).map((index) => (width * (index + 0.5)) / many);
        centres.forEach((x) => figures.push({ x, y: top + r, w: r * 2, h: r * 2, r }));
        const under = top + r * 2 + 14 + label / 2;
        const side = (230 + 182 + width) / 2;
        const aside = { x: deals(scene) ? side : 850, y: top + r };
        centres.forEach((x) => labels.push(beside ? { x: aside.x, y: deals(scene) ? top + r * 2 - label / 2 - 20 : aside.y } : { x, y: under }));

        return {
            ...at,
            figures,
            labels,
            shelf: { ...shelf, x: beside ? side : width / 2, y: beside ? top + 24 + shelf.h / 2 : AIR + shelf.h / 2 },
            foot: beside ? aside : { x: width / 2, y: under },
            sign: { x: width / 2, y: under },
            height: beside ? top + r * 2 + AIR : under + label / 2 + AIR,
        };
    }

    const from = labelled ? (narrow ? 96 : 130) : AIR;
    const alone = many === 1 && !summed;
    const high = narrow ? (deals(scene) || alone ? 200 : 128) : many === 1 ? (alone && !deals(scene) ? 260 : 230) : 128;
    const gap = narrow ? 20 : 18;
    const top = AIR + (deals(scene) ? shelf.h + 18 : 0);
    rows.forEach((_, index) => {
        const y = top + high / 2 + index * (high + gap);
        figures.push({ x: (from + width - AIR) / 2, y, w: width - AIR - from, h: high });
        labels.push({ x: from / 2, y });
    });
    const bottom = top + many * (high + gap) - gap;
    const foot = bottom + 16 + label / 2;
    const footed = summed || ask === 'compare';

    return { ...at, figures, labels, shelf: { ...shelf, x: width / 2, y: AIR + shelf.h / 2 }, foot: { x: width / 2, y: foot }, sign: ask === 'compare' ? { x: width / 2, y: foot, labels: true } : null, height: (footed ? foot + label / 2 : bottom) + AIR };
}

function placeOf(figure, n, piece) {
    if (figure.r) {
        const begin = -TURN / 4 + (TURN * piece) / n;

        return { x: figure.x, y: figure.y, w: figure.w, h: figure.h, begin, till: begin + TURN / n };
    }

    const w = figure.w / n;

    return { x: figure.x - figure.w / 2 + (piece + 0.5) * w, y: figure.y, w, h: figure.h };
}

function stripSeats(w, h, count, most) {
    const best = range(count, 1).map((across) => ({ across, size: Math.min((w - 8) / across, (h - 10) / Math.ceil(count / across)) })).reduce((found, one) => (one.size > found.size + 0.01 ? one : found));
    const pitch = Math.min(best.size, most * 1.12);
    const down = Math.ceil(count / best.across);

    return range(count).map((order) => {
        const line = Math.floor(order / best.across);
        const inLine = line === down - 1 ? count - best.across * line : best.across;

        return { x: ((order % best.across) - (inLine - 1) / 2) * pitch, y: (line - (down - 1) / 2) * pitch, size: Math.min(most, pitch * 0.92) };
    });
}

function sectorSeats(r, n, count, most) {
    const half = Math.PI / n;

    for (let size = most; ; size -= 1) {
        const rings = range(Math.floor((r - 20) / (size + 3))).map((ring) => {
            const reach = r - 20 - size / 2 - ring * (size + 3);
            const lean = (size / 2 + 7) / reach;
            const room = lean < 1 ? half - Math.asin(lean) : -1;

            return { reach, room, holds: room < 0 ? 0 : 1 + Math.floor((room * 2) / (2 * Math.asin(Math.min(1, (size + 3) / (reach * 2))))) };
        });

        if (sum(rings.map(({ holds }) => holds)) < count) {
            continue;
        }

        const seats = [];
        rings.forEach(({ reach, room, holds }) => {
            const here = Math.min(holds, count - seats.length);
            range(here).forEach((order) => {
                const angle = here === 1 ? 0 : -room + (order * room * 2) / (here - 1);
                const spread = here === 1 ? 0 : angle * Math.min(1, ((here - 1) * (size + 14)) / (reach * room * 2));
                seats.push({ angle: spread, reach, size });
            });
        });

        return seats;
    }
}

function thingsOf(scene, state, at) {
    const { rows: [{ n }], of } = scene;
    const [figure] = at.figures;
    const seats = figure.r ? sectorSeats(figure.r, n, each(scene), at.thing) : stripSeats(figure.w / n, figure.h, each(scene), at.thing);
    const left = at.shelf.x - at.shelf.w / 2 + at.total + 12;
    const top = at.shelf.y - at.shelf.h / 2 + 10;
    const lines = Math.ceil(of / at.across);
    const rise = (at.shelf.h - 20 - lines * at.pitch) / 2;
    const look = scene.item === undefined ? { shape: 'counter', tone: 'sun' } : { shape: 'thing', item: scene.item };

    return range(of).map((order) => {
        const turn = of - 1 - order;
        const [round, piece] = [Math.floor(turn / n), turn % n];
        const key = `thing-${order}`;

        if (round >= state.dealt) {
            return { key, ...look, x: left + ((order % at.across) + 0.5) * at.pitch, y: top + rise + (Math.floor(order / at.across) + 0.5) * at.pitch, w: at.pitch * 0.9, h: at.pitch * 0.9 };
        }

        const place = placeOf(figure, n, piece);
        const seat = seats[round];
        const middle = (place.begin + place.till) / 2;

        return { key, ...look, x: figure.r ? place.x + Math.cos(middle + seat.angle) * seat.reach : place.x + seat.x, y: figure.r ? place.y + Math.sin(middle + seat.angle) * seat.reach : place.y + seat.y, w: seat.size, h: seat.size };
    });
}

function written(scene, state, at) {
    const { rows, ask } = scene;
    const { size } = at;
    const line = (key, text, { x, y }, tone = 'ink') => ({ key, shape: 'text', text, size, tone, x, y, w: lengthOf(text, size), h: fractionHeight(size) });
    const out = at.labelled ? rows.map(({ n, k }, index) => line(`label-${index}`, fraction(k, n), at.labels[index])) : [];

    if (ask === 'add' || ask === 'take') {
        const [{ n, k, more, less }] = rows;
        const text = `${fraction(k, n)} ${ask === 'add' ? '+' : '−'} ${fraction(more ?? less, n)} = ${state.answer ?? '?'}`;
        out.push(line('sum', text, at.foot, 'main'));
    }

    if (ask === 'compare') {
        const { x, y, labels } = at.sign;
        out.push({ key: 'sign', shape: 'pill', x, y, w: PILL, h: PILL, text: state.answer ?? '?', size: 52, tone: state.answer === null ? 'asked' : 'blue' });

        if (labels) {
            out.push(...rows.map(({ n, k }, index) => line(`side-${index}`, fraction(k, n), { x: x + (index * 2 - 1) * 96, y })));
        }
    }

    return out;
}

export function view(scene, state, narrow, words) {
    const { rows, shape } = scene;
    const at = plan(scene, narrow);
    const over = done(scene, state);
    const go = next(scene, state);
    const figure = shape === 'circle' ? 'sector' : 'slice';
    const deal = dealing(scene, state);
    const parts = [];
    const tops = [];
    const hits = [];

    if (deals(scene)) {
        const rest = scene.of - state.dealt * rows[0].n;
        const ask = waiting(scene, state) === -1;
        const text = shown(`${shareText(scene)} = ${state.answer ?? '?'}`, words);
        const big = narrow ? 56 : 62;

        if (deal) {
            const x = at.shelf.x - at.shelf.w / 2 + at.total / 2 + 4;
            parts.push({ key: 'shelf', shape: 'ground', tone: 'shelf', ...at.shelf });
            tops.push({ key: 'left', shape: 'pill', tone: 'tint', x, y: at.shelf.y, w: at.total - 12, h: 64, text: String(rest), size: 47 });
            hits.push({ key: 'heap', shape: 'pad', ...at.shelf, press: { type: 'deal' }, name: ['parts.deal_round'] });
        } else if (ask) {
            tops.push({ key: 'sum', shape: 'text', text, size: big, tone: 'main', x: at.shelf.x, y: at.shelf.y, w: lengthOf(text, big), h: big });
        }
    }

    rows.forEach(({ n, k }, row) => {
        const place = (piece) => placeOf(at.figures[row], n, piece);
        const blue = removes(scene) ? range(k).filter((piece) => !state.second.includes(piece)) : state.blue[row];
        const second = removes(scene) || row > 0 ? [] : state.second;
        const gone = removes(scene) ? state.second : [];
        const free = over ? [] : deal ? range(n) : open(scene, state, row);
        const action = (piece) => (deal ? { type: 'deal' } : { type: 'piece', row, ...(piece === undefined ? {} : { piece }) });
        const enter = figure === 'slice' ? 'grow' : 'fade';
        parts.push(...range(n).map((piece) => ({ key: `piece-${row}-${piece}`, shape: figure, tone: gone.includes(piece) ? 'gone' : 'empty', ...place(piece) })));
        parts.push(...range(n).filter((piece) => blue.includes(piece) || second.includes(piece)).map((piece) => ({ key: `fill-${row}-${piece}`, shape: figure, tone: blue.includes(piece) ? 'blue' : 'sun', ...place(piece), enter })));

        if (narrow && free.length > 0) {
            hits.push({ key: `row-${row}`, shape: 'pad', ...at.figures[row], press: action(), aside: go.row !== row, name: [removes(scene) ? 'parts.take_piece' : 'parts.piece'] });
        } else if (!narrow) {
            hits.push(...free.map((piece) => ({ key: `hit-${row}-${piece}`, shape: figure === 'sector' ? 'wedge' : 'pad', ...place(piece), press: action(piece), aside: go.row !== row || go.piece !== piece, name: [removes(scene) ? 'parts.take_piece' : 'parts.piece'] })));
        }
    });

    hits.sort((a, b) => a.key.localeCompare(b.key, 'en', { numeric: true }));
    parts.push(...written(scene, state, at), ...tops, ...(deals(scene) ? thingsOf(scene, state, at) : []), ...hits);
    const asked = !over && !deal && waiting(scene, state) === -1;

    return { width: at.width, height: at.height, parts, choices: asked ? offered(scene).map((value) => ({ text: String(value), action: { type: 'answer', value } })) : [], buttons: [] };
}

export function told(scene, state, words) {
    const { ask, rows } = scene;

    if (done(scene, state)) {
        return state.answer === null
            ? phrase(words, 'parts.shaded')
            : phrase(words, 'parts.done', { answer: ask === 'compare' ? `${fraction(rows[0].k, rows[0].n)} ${state.answer} ${fraction(rows[1].k, rows[1].n)}` : state.answer });
    }

    if (dealing(scene, state)) {
        return phrase(words, 'parts.deal', { count: scene.of - state.dealt * rows[0].n });
    }

    const count = sum(rows.map((_, row) => left(scene, state, row)));

    if (count === 0) {
        return phrase(words, { compare: 'parts.ask_sign', add: 'parts.ask_sum', take: 'parts.ask_rest' }[ask] ?? 'parts.ask_things');
    }

    if (ask === 'add') {
        const blue = rows[0].k - state.blue[0].length;

        return blue > 0 ? phrase(words, 'parts.first', { count: blue }) : phrase(words, 'parts.second', { count });
    }

    return phrase(words, { take: 'parts.take', compare: 'parts.shade_both' }[ask] ?? 'parts.shade', { count });
}
