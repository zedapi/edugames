import { NARROW, WIDE, accept, choicesOf, ignore, lengthOf, phrase, range, refuse } from '../support.js';

const TAG = 56;
const TAG_SIZE = 44;
const LEFT = 128;
const ROWS = [[], [1], [2], [2, 1], [2, 2], [3, 2], [3, 3], [2, 3, 2], [3, 2, 3], [3, 3, 3]];
const FIT = 0.41;

const each = ({ total, plates }) => total / plates;
const dish = ({ item }) => (item === 'flower' ? 'vase' : 'plate');
const on = ({ moves }, plate) => moves.filter(([, to]) => to === plate).length;
const waiting = ({ total }, { moves }) => range(total).filter((which) => !moves.some(([gone]) => gone === which));
const isFirst = ({ plates }, { moves }) => moves.length < plates;

export const start = () => ({ moves: [], answer: false });

export const done = (scene, { answer }) => answer;

export function next(scene, state) {
    if (done(scene, state)) {
        return null;
    }

    if (isFirst(scene, state)) {
        return { type: 'give', plate: range(scene.plates).find((plate) => on(state, plate) === 0) };
    }

    return waiting(scene, state).length > 0 ? { type: 'round' } : { type: 'answer', value: each(scene) };
}

export function act(scene, state, { type, plate, which, value }) {
    const heap = waiting(scene, state);

    if (type === 'give' && isFirst(scene, state) && range(scene.plates).includes(plate)) {
        if (on(state, plate) > 0) {
            return refuse(state, `share.${dish(scene)}_has_one`);
        }

        return accept({ ...state, moves: [...state.moves, [heap.includes(which) ? which : heap.at(-1), plate]] });
    }

    if (type === 'round' && !isFirst(scene, state) && heap.length > 0) {
        return accept({ ...state, moves: [...state.moves, ...range(scene.plates).map((to) => [heap.at(-1 - to), to])] });
    }

    if (type === 'answer' && heap.length === 0 && !state.answer) {
        if (value === each(scene)) {
            return accept({ ...state, answer: true });
        }

        return refuse(state, value === scene.total - scene.plates ? 'share.after_round' : `share.${dish(scene)}_${value === scene.plates ? 'number' : 'look'}`);
    }

    return ignore(state);
}

function seats(count) {
    const rows = ROWS[count];

    return rows.flatMap((long, row) => range(long).map((at) => [at - (long - 1) / 2, row - (rows.length - 1) / 2]));
}

function plan(scene, narrow) {
    const width = narrow ? NARROW : WIDE;
    const { total, plates } = scene;
    const rows = narrow ? Math.ceil(total / 9) : total > 14 ? 2 : 1;
    const across = Math.ceil(total / rows);
    const pitch = Math.min(narrow ? Math.min(64, 196 / rows) : rows === 1 ? 74 : 62, (width - 16 - 28 - LEFT) / across);
    const shelf = { x: width / 2, w: width - 16, h: Math.max(narrow ? 108 : 104, rows * pitch + 24) };
    const inRow = narrow ? (plates === 4 ? 2 : Math.min(plates, 3)) : plates;
    const lines = Math.ceil(plates / inRow);
    const room = (width - 16) / inRow;
    const size = Math.min(narrow ? (lines > 1 ? 168 : 230) : rows > 1 ? 208 : 224, room - 12);
    const high = size + 44;
    const top = 8 + shelf.h + 14;
    const spots = seats(each(scene));
    const far = Math.max(...spots.map(([x, y]) => Math.hypot(x, y)));
    const step = dish(scene) === 'plate' ? (size * FIT) / (far + 0.46) : Math.min(size * 0.27, (size * 0.66) / Math.max(...ROWS[each(scene)], ROWS[each(scene)].length));
    const middle = dish(scene) === 'plate' ? 0 : -size * 0.13;

    return {
        width,
        height: top + lines * high + 8,
        shelf: { ...shelf, y: 8 + shelf.h / 2 },
        heap: (index) => {
            const row = Math.floor(index / across);

            return {
                x: 8 + 20 + ((index % across) + 0.5) * pitch + Math.sin(index * 7.3) * pitch * 0.03,
                y: 8 + shelf.h / 2 + (row - (rows - 1) / 2) * pitch + Math.sin(index * 4.1) * pitch * 0.03,
            };
        },
        pitch,
        big: pitch * 0.86,
        small: step * 0.92,
        room,
        high,
        size,
        dishes: range(plates).map((plate) => {
            const line = Math.floor(plate / inRow);
            const inLine = line === lines - 1 ? plates - inRow * (lines - 1) : inRow;

            return { x: width / 2 + ((plate % inRow) - (inLine - 1) / 2) * room, y: top + line * high + size / 2 };
        }),
        seat: (order) => ({ x: spots[order][0] * step, y: middle + spots[order][1] * step }),
    };
}

export function view(scene, state, narrow) {
    const at = plan(scene, narrow);
    const heap = waiting(scene, state);
    const first = isFirst(scene, state);
    const shape = dish(scene);
    const count = String(heap.length);
    const parts = [
        { key: 'shelf', shape: 'ground', tone: 'shelf', ...at.shelf },
        { key: 'left', shape: 'pill', text: count, size: 56, tone: 'blue', x: at.width - 8 - 14 - LEFT / 2 + 6, y: at.shelf.y, w: Math.max(96, lengthOf(count, 56) + 40), h: 78 },
        ...at.dishes.map(({ x, y }, plate) => ({
            key: `plate-${plate}`,
            shape,
            x,
            y,
            w: at.size,
            h: at.size,
            ...(first ? { zone: { plate }, press: { type: 'give', plate }, name: [`share.${shape}_name`, { number: plate + 1 }] } : {}),
        })),
    ];

    if (first) {
        parts.push({ key: 'hand', shape: 'pad', ...at.shelf, grab: { type: 'give' }, along: [`thing-${heap.at(-1)}`] });
    }

    range(scene.total).forEach((which) => {
        const order = state.moves.findIndex(([gone]) => gone === which);
        const key = `thing-${which}`;

        if (order === -1) {
            parts.push({ key, shape: 'thing', item: scene.item, ...at.heap(which), w: at.big, h: at.big, ...(first ? { grab: { type: 'give', which }, ground: [at.pitch, at.pitch] } : {}) });

            return;
        }

        const [, plate] = state.moves[order];
        const place = at.seat(state.moves.slice(0, order).filter(([, to]) => to === plate).length);
        parts.push({ key, shape: 'thing', item: scene.item, x: at.dishes[plate].x + place.x, y: at.dishes[plate].y + place.y, w: at.small, h: at.small });
    });

    if (state.answer) {
        const text = String(each(scene));
        parts.push(...at.dishes.map(({ x, y }, plate) => ({ key: `tag-${plate}`, shape: 'pill', text, size: TAG_SIZE, tone: 'blue', x, y: y + at.size / 2 + 12, w: 84, h: TAG, enter: 'after' })));
    }

    return {
        width: at.width,
        height: at.height,
        parts,
        choices: heap.length > 0 || state.answer
            ? []
            : choicesOf(each(scene), [scene.total - scene.plates, scene.plates], `${scene.total}:${scene.plates}`, { allowed: (value) => value > 0 }).map((value) => ({ text: String(value), action: { type: 'answer', value } })),
        buttons: first || heap.length === 0 ? [] : [{ word: 'share.round', action: { type: 'round' } }],
    };
}

export function told(scene, state, words) {
    const heap = waiting(scene, state).length;
    const shape = dish(scene);

    if (state.answer) {
        return phrase(words, `share.${shape}_done`, { count: each(scene) });
    }

    if (isFirst(scene, state)) {
        return phrase(words, `share.${shape}_first`, { count: scene.plates - state.moves.length });
    }

    return heap > 0 ? phrase(words, 'share.more', { count: heap }) : phrase(words, `share.${shape}_ask`);
}
