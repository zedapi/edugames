import { shown } from '../notation.js';
import { NARROW, WIDE, accept, calculationsOf, choicesOf, ignore, lengthOf, numeral, phrase, range, refuse, sum } from '../support.js';

const TONES = ['blue', 'sun', 'sky'];
const SUM = 62;
const NUMBER = 50;
const SMALL = 36;
const CHIP = 74;

const less = (a, b) => `${numeral(Math.max(a, b))} − ${numeral(Math.min(a, b))}`;
const plus = (values) => values.map(numeral).join(' + ');

function without([first, second, third]) {
    const [kept, gone] = first + second >= third ? [[first, second], third] : [[first, third], second];

    return [`${plus(kept)} − ${numeral(gone)}`, sum(kept) - gone];
}

function parts({ known, whole, ask, names }) {
    const all = ask === 'whole' ? sum(known) : whole;
    const values = ask === 'whole' ? known : [...known, whole - sum(known)];
    const last = known.at(-1);
    const head = known.slice(0, -1);

    return {
        rows: [
            ...values.map((value, index) => ({ name: names[index], fact: index >= known.length ? '?' : numeral(value), from: sum(values.slice(0, index)), pieces: [{ value, tone: TONES[index], asked: index >= known.length }] })),
            { word: 'bar.whole', from: 0, late: true, pieces: [{ value: all, tone: 'sky', asked: ask === 'whole' }] },
        ],
        size: all,
        right: ask === 'whole' ? plus(known) : [numeral(whole), ...known.map(numeral)].join(' − '),
        answer: ask === 'whole' ? all : whole - sum(known),
        others: ask === 'whole'
            ? [head.length > 1 ? without(known) : [less(head[0], last), Math.abs(head[0] - last)]]
            : [[plus([whole, ...known]), whole + sum(known)]],
        reason: ask === 'whole' ? 'bar.add_whole' : 'bar.take_part',
    };
}

function more({ a, b, by, ask, names }) {
    const second = b ?? a + by;
    const common = Math.min(a, second);
    const gap = Math.abs(second - a);
    const row = (value, index) => ({
        name: names[index],
        fact: index === 1 && by !== undefined ? `+${numeral(by)}` : numeral(value),
        from: 0,
        pieces: value === common
            ? [{ value, tone: 'blue', asked: false }]
            : [{ value: common, tone: 'sky', asked: false, plain: true }, { value: gap, tone: 'sun', asked: ask === 'by', sign: ask === 'by' ? '' : '+' }],
        chip: ask === 'by' && value !== common ? { value, asked: false } : ask === 'second' && index === 1 ? { value, asked: true } : null,
    });
    const both = ask === 'both';

    return {
        rows: [row(a, 0), row(second, 1), ...(both ? [{ word: 'bar.whole', from: 0, late: true, pieces: [{ value: a + second, tone: 'sky', asked: true }] }] : [])],
        size: both ? a + second : Math.max(a, second),
        right: both ? plus([a, a, by]) : ask === 'by' ? less(a, second) : plus([a, by]),
        answer: both ? a + second : ask === 'by' ? gap : second,
        others: both ? [[plus([a, by]), a + by], [`${plus([a, a])} − ${numeral(by)}`, a + a - by]] : ask === 'by' ? [[plus([a, second]), a + second]] : [[less(a, by), gap === a ? 0 : Math.abs(a - by)]],
        reason: both ? 'bar.both' : ask === 'by' ? 'bar.take_more' : 'bar.add_more',
    };
}

function times({ one, times: many, ask, names }) {
    const second = one * many;
    const both = ask === 'both';
    const product = `${numeral(one)} · ${many}`;

    return {
        rows: [
            { name: names[0], fact: numeral(one), from: 0, pieces: [{ value: one, tone: 'blue', asked: false }] },
            { name: names[1], word: ['bar.as_many', { count: many }], from: 0, pieces: [{ value: second, tone: 'sun', asked: false, cuts: many, each: one }], chip: both ? null : { value: second, asked: true } },
            ...(both ? [{ word: 'bar.whole', from: 0, late: true, pieces: [{ value: one + second, tone: 'sky', asked: true }] }] : []),
        ],
        size: both ? one + second : second,
        right: both ? `${product} + ${numeral(one)}` : product,
        answer: both ? one + second : second,
        others: both ? [[product, second], [`${product} − ${numeral(one)}`, second - one]] : [[plus([one, many]), one + many], [less(one, many), Math.abs(one - many)]],
        reason: both ? 'bar.both' : 'bar.times',
    };
}

const modelOf = (scene) => ({ parts, more, times })[scene.model](scene);
const laid = (scene) => modelOf(scene).rows.map((row, index) => [row, index]).filter(([row]) => !row.late).map(([, index]) => index);

export const start = () => ({ laid: [], calc: false, answer: false });

export const done = (scene, state) => state.answer;

export function next(scene, state) {
    const row = laid(scene).find((index) => !state.laid.includes(index));

    if (done(scene, state)) {
        return null;
    }

    if (row !== undefined) {
        return { type: 'lay', row };
    }

    return state.calc ? { type: 'answer', value: modelOf(scene).answer } : { type: 'calc', text: modelOf(scene).right };
}

export function act(scene, state, action) {
    const model = modelOf(scene);
    const ready = laid(scene).every((index) => state.laid.includes(index));

    if (action.type === 'lay' && laid(scene).includes(action.row) && !state.laid.includes(action.row)) {
        return accept({ ...state, laid: [...state.laid, action.row] });
    }

    if (action.type === 'calc' && ready && !state.calc) {
        return action.text === model.right ? accept({ ...state, calc: true }) : refuse(state, model.reason);
    }

    if (action.type === 'answer' && state.calc && !state.answer) {
        const [other] = model.others.find(([, value]) => value === action.value) ?? [];

        return action.value === model.answer
            ? accept({ ...state, answer: true })
            : refuse(state, other === undefined ? 'bar.count' : 'bar.other', { calc: model.right, other });
    }

    return ignore(state);
}

function numbersFor({ answer, others, right }) {
    const near = answer >= 20 ? 10 : 1;

    return choicesOf(answer, [...others.map(([, value]) => value), answer + near, answer - near], right);
}

function plan(scene, narrow) {
    const model = modelOf(scene);
    const width = narrow ? NARROW : WIDE;
    const size = narrow ? 42 : 44;
    const column = narrow ? 0 : Math.max(210, ...scene.names.map((name) => lengthOf(name, size))) + 40;
    const from = narrow ? 12 : column;
    const chipped = model.rows.find((row) => row.chip);
    const chip = chipped ? lengthOf(numeral(model.size), NUMBER) + 76 : 0;
    const last = chipped?.pieces.at(-1);
    const beside = chipped && last.cuts === undefined && (last.value / model.size) * (width - from - 12 - chip) < lengthOf(`+${numeral(last.value)}`, NUMBER) + 24 ? lengthOf(`+${numeral(last.value)}`, NUMBER) + 20 : 0;
    const long = width - from - 12 - chip - beside;
    const high = narrow ? 76 : model.rows.length > 3 ? 78 : 92;
    const step = narrow ? high + 58 : high + 20;

    return { model, width, size, column, beside, from, unit: long / model.size, high, step, rowTop: narrow ? 52 : 0, foot: 12 + model.rows.length * step, height: 12 + model.rows.length * step + SUM + 34 };
}

export function view(scene, state, narrow, words) {
    const { model, width, size, column, beside, from, unit, high, step, rowTop, foot, height } = plan(scene, narrow);
    const ready = laid(scene).every((index) => state.laid.includes(index));
    const out = [];

    model.rows.forEach((row, index) => {
        const top = 12 + index * step;
        const y = top + rowTop + high / 2;
        const lies = row.late ? ready : state.laid.includes(index);
        const name = { key: `name-${index}`, shape: 'text', size, align: 'start', weight: 600, ...(row.late ? { word: row.word, tone: 'dim' } : { text: row.name, tone: 'ink' }), ...(narrow ? { x: width / 2, y: top + 26, w: width - 24, h: size } : { x: column / 2, y, w: column - 24, h: size }) };

        if (lies || !row.late) {
            out.push(name);
        }

        if (!lies && !row.late) {
            const room = row.fact ? lengthOf(row.fact, NUMBER) : 300;
            out.push({ key: `lane-${index}`, shape: 'ground', tone: 'lane', x: (from + width - 12) / 2, y, w: width - 12 - from, h: high });
            out.push({ key: `fact-${index}`, shape: 'text', ...(row.fact ? { text: row.fact } : { word: row.word }), size: row.fact ? NUMBER : size, tone: 'main', align: 'start', x: from + 30 + room / 2, y, w: room, h: NUMBER });
            out.push({ key: `row-${index}`, shape: 'pad', x: width / 2, y: narrow ? top + step / 2 - 4 : y, w: width - 12, h: step - 8, press: { type: 'lay', row: index }, name: ['bar.row', { name: row.name }] });
        }

        if (!lies) {
            return;
        }

        let value = row.from;
        row.pieces.forEach((piece, order) => {
            const w = Math.max(5, piece.value * unit - (order > 0 ? 4 : 0));
            const x = from + value * unit + (order > 0 ? 4 : 0) + w / 2;
            const open = piece.asked && !state.answer;
            const text = open ? '?' : piece.cuts ? numeral(piece.each) : piece.plain ? '' : `${piece.sign ?? ''}${numeral(piece.value)}`;
            const each = w / (piece.cuts ?? 1);
            const fitted = Math.min(NUMBER, (each - 20) / lengthOf(text || '?', 1));
            const inside = text !== '' && fitted >= SMALL;
            value += piece.value;
            out.push({ key: `bar-${index}-${order}`, shape: 'bar', x, y, w, h: high, tone: open ? 'asked' : piece.tone, text: inside ? text : '', size: inside ? fitted : NUMBER, cuts: piece.cuts ?? 1, enter: 'grow' });

            if (text !== '' && !inside && piece.cuts === undefined) {
                const outside = lengthOf(text, NUMBER);
                const room = row.chip || x + w / 2 + outside + 24 <= width;
                out.push({ key: `side-${index}-${order}`, shape: 'text', text, size: NUMBER, tone: open ? 'main' : 'ink', x: room ? x + w / 2 + 14 + outside / 2 : x - w / 2 - 14 - outside / 2, y, w: outside, h: NUMBER, enter: 'after' });
            }
        });

        if (row.chip) {
            const open = row.chip.asked && !state.answer;
            const text = open ? '?' : numeral(row.chip.value);
            const w = Math.max(CHIP + 14, lengthOf(text, NUMBER) + 44);
            out.push({ key: `chip-${index}`, shape: 'pill', x: from + value * unit + beside + 16 + w / 2, y, w, h: CHIP, text, size: NUMBER, tone: open ? 'asked' : 'blue', enter: 'after' });
        }
    });

    if (state.calc) {
        const text = shown(`${model.right} = ${state.answer ? numeral(model.answer) : '?'}`, words);
        const fitted = Math.min(SUM, (SUM * (width - 24)) / lengthOf(text, SUM));
        out.push({ key: 'sum', shape: 'text', text, size: fitted, tone: 'main', x: width / 2, y: foot + 12 + SUM / 2, w: lengthOf(text, fitted), h: fitted });
    }

    const choices = !ready || state.answer
        ? []
        : state.calc
            ? numbersFor(model).map((value) => ({ text: numeral(value), action: { type: 'answer', value } }))
            : calculationsOf([model.right, model.answer], model.others, model.right + model.answer).map((text) => ({ text: shown(text, words), action: { type: 'calc', text } }));

    return { width, height, parts: out, choices, buttons: [] };
}

export function told(scene, state, words) {
    const model = modelOf(scene);
    const row = laid(scene).find((index) => !state.laid.includes(index));

    if (state.answer) {
        return phrase(words, 'bar.done', { number: numeral(model.answer) });
    }

    if (row !== undefined) {
        return phrase(words, 'bar.lay', { name: model.rows[row].name });
    }

    return state.calc ? phrase(words, 'bar.answer', { calc: model.right }) : phrase(words, 'bar.calc');
}
