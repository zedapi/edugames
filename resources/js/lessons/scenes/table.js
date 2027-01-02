import { assert, pattern } from './drawing.js';
import { phrase } from './support.js';

const TALL = 16 / 9;
const TOP = 61;
const HEIGHT = 31;
const MIDDLE = 78;
const HIGH = ['apple'];
const HIGH_PITCH = 1.24;

const placesOf = (size) => (size === 10
    ? Array.from({ length: 10 }, (_, k) => [k % 5, Math.floor(k / 5)])
    : pattern(size));

export function pile(total, item = '') {
    const rows = total <= 20 ? 2 : 3;
    const tight = rows === 3 && HIGH.includes(item);
    const perRow = Math.ceil(total / rows);
    const pitch = Math.min(10.4, 88 / perRow);
    const size = Math.min(rows === 2 ? 7 : tight ? 4.6 : 5, pitch * 0.76);

    return Array.from({ length: total }, (_, k) => {
        const row = Math.floor(k / perRow);
        const inRow = row === rows - 1 ? total - perRow * (rows - 1) : perRow;

        return [
            50 + ((k % perRow) - (inRow - 1) / 2) * pitch + Math.sin(k * 7.3) * 0.7,
            (rows === 2 ? 67.5 + row * 17.5 : 64 + row * 11.5) + Math.sin(k * 4.1) * (tight ? 0.8 : 1.3),
            size,
        ];
    });
}

export function trays({ total, size, made, item = '' }, words) {
    const rest = total - made * size;
    assert(rest >= 0, 'trays: made · size must be at most total');

    const gap = 2;
    const wide = size === 10;
    const restWidth = rest ? (wide ? 24 : 14) : 0;
    const restGap = rest ? 3 : 0;
    const width = Math.min(wide ? 44 : 24, (93 - restWidth - restGap - gap * (made - 1)) / made);
    const places = placesOf(size);
    const cols = Math.max(...places.map(([x]) => x));
    const rows = Math.max(...places.map(([, y]) => y));
    const pitchX = size === 5 ? 1.12 : 1.18;
    const high = HIGH.includes(item);
    const pitchY = size === 5 ? 0.82 : high ? HIGH_PITCH : 1.1;
    const restPitch = high ? HIGH_PITCH : 1.12;
    const thing = Math.min(6.6, (width - 2.4) / (cols * pitchX + 1), 14 / (rows * pitchY + 1.15));
    const things = [];
    const boxes = [];
    let x = 50 - (made * width + gap * (made - 1) + restGap + restWidth) / 2;

    for (let group = 0; group < made; group += 1) {
        boxes.push({ x, y: TOP, width, height: HEIGHT, label: phrase(words, 'count', { count: size }), rest: false });

        for (const [a, b] of places) {
            things.push([x + width / 2 + (a - cols / 2) * thing * pitchX, MIDDLE + (b - rows / 2) * thing * pitchY * TALL, thing]);
        }

        x += width + gap;
    }

    if (rest) {
        x += restGap - gap;
        const across = wide ? Math.min(rest, 3) : rest > 4 ? 3 : Math.min(rest, 2);
        const lines = Math.ceil(rest / across);
        const small = Math.min(thing, (restWidth - 1) / (across * 1.12), 14 / (lines * restPitch));

        for (let k = 0; k < rest; k += 1) {
            const line = Math.floor(k / across);
            const inLine = line === lines - 1 ? rest - across * (lines - 1) : across;
            things.push([
                x + restWidth / 2 + ((k % across) - (inLine - 1) / 2) * small * 1.12,
                MIDDLE + (line - (lines - 1) / 2) * small * restPitch * TALL,
                small,
            ]);
        }

        const label = phrase(words, 'count', { count: rest });
        const [before, more] = phrase(words, 'left', { count: rest }).split(label);
        boxes.push({ x, y: TOP, width: restWidth, height: HEIGHT, label, before, more, rest: true });
    }

    return { things, boxes };
}
